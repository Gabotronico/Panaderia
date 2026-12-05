<?php

namespace App\Http\Controllers;

use App\Models\Asistencia;
use App\Models\Empleado;
use App\Models\PlanillaEmpleado;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AsistenciaController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'admin']);
    }

    /**
     * Listado de asistencia por rango de fechas, con lo que gana cada
     * empleado por cada día y un resumen por empleado del rango.
     *
     * «fecha» sigue aceptándose (enlaces viejos, botón Hoy): equivale a un
     * rango de un solo día.
     */
    public function index(Request $request)
    {
        $request->validate([
            'fecha' => 'nullable|date',
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date',
        ]);

        $hoy   = now()->toDateString();
        $desde = $request->input('desde', $request->input('fecha', $hoy));
        $hasta = $request->input('hasta', $request->input('fecha', $desde));

        // Un rango al revés se da vuelta en lugar de devolver una lista vacía.
        if ($hasta < $desde) {
            [$desde, $hasta] = [$hasta, $desde];
        }

        $empleado_id = $request->input('empleado_id');

        $filtro = Asistencia::with('empleado.cargo')
            ->enPeriodo($desde, $hasta)
            ->when($empleado_id, fn ($q) => $q->where('empleado_id', $empleado_id));

        $asistencias = (clone $filtro)
            ->orderBy('fecha', 'desc')
            ->orderBy('empleado_id')
            ->paginate(30)
            ->withQueryString();

        // El resumen se arma con TODO el rango, no solo con la página visible.
        $todas      = (clone $filtro)->get();
        $valoresDia = $this->valoresDiaDePlanillas($todas, $desde, $hasta);

        $pagoDe = function (Asistencia $a) use ($valoresDia) {
            return $a->pagoDelDia($valoresDia[$a->empleado_id . '|' . $a->fecha->toDateString()] ?? null);
        };

        foreach ($asistencias as $asis) {
            $asis->setAttribute('pago_dia', $pagoDe($asis));
        }

        $resumen = $todas->groupBy('empleado_id')->map(function ($registros) use ($pagoDe) {
            $empleado = $registros->first()->empleado;

            return [
                'empleado' => $empleado,
                'dias'     => round($registros->reject->es_domingo->sum(fn (Asistencia $a) => $a->fraccionDiaPagada($empleado)), 2),
                'ausentes' => $registros->where('estado', 'ausente')->count(),
                'horas'    => round($registros->sum(fn (Asistencia $a) => (float) $a->horas_trabajadas), 2),
                'total'    => round($registros->sum($pagoDe), 2),
            ];
        })->sortBy(fn ($r) => $r['empleado']->apellido)->values();

        $empleados = Empleado::with('cargo')->where('activo', true)->orderBy('apellido')->get();

        // Atajo a la semana de pago actual: lunes a sábado.
        $semana = [
            'desde' => now()->startOfWeek()->toDateString(),
            'hasta' => now()->startOfWeek()->addDays(5)->toDateString(),
        ];

        return view('rrhh.asistencias.index', compact(
            'asistencias', 'empleados', 'desde', 'hasta', 'empleado_id', 'resumen', 'semana'
        ));
    }

    /**
     * Valor del día guardado en las planillas ya generadas que cubren cada
     * fecha, por «empleado|fecha». Así la paga de un día ya liquidado se
     * muestra con el sueldo de esa planilla aunque después se le haya
     * cambiado el sueldo al empleado.
     */
    private function valoresDiaDePlanillas($asistencias, string $desde, string $hasta): array
    {
        if ($asistencias->isEmpty()) {
            return [];
        }

        $detalles = PlanillaEmpleado::query()
            ->join('planillas', 'planillas.id', '=', 'planilla_empleado.planilla_id')
            ->where('planillas.tipo', '!=', 'bono')
            ->whereNotNull('planilla_empleado.valor_dia')
            ->whereIn('planilla_empleado.empleado_id', $asistencias->pluck('empleado_id')->unique())
            ->where('planillas.periodo_inicio', '<=', $hasta)
            ->where('planillas.periodo_fin', '>=', $desde)
            ->orderBy('planillas.id')
            ->get([
                'planilla_empleado.empleado_id', 'planilla_empleado.valor_dia',
                'planilla_empleado.salario_base', 'planillas.tipo',
                'planillas.periodo_inicio', 'planillas.periodo_fin',
            ]);

        $valores = [];
        foreach ($asistencias as $a) {
            $fecha = $a->fecha->toDateString();
            foreach ($detalles as $d) {
                if ($d->empleado_id === $a->empleado_id
                    && $fecha >= substr((string) $d->periodo_inicio, 0, 10)
                    && $fecha <= substr((string) $d->periodo_fin, 0, 10)) {
                    // Valor exacto desde el salario guardado; el valor_dia
                    // guardado viene redondeado a centavos.
                    $divisor = $d->tipo === 'mensual' ? config('nomina.dias_mes') : config('nomina.dias_semana');
                    $valores[$a->empleado_id . '|' . $fecha] = (float) $d->salario_base / $divisor;
                }
            }
        }

        return $valores;
    }

    public function registrar(Request $request)
    {
        $fecha     = $request->input('fecha', now()->toDateString());
        $esDomingo = \Carbon\Carbon::parse($fecha)->dayOfWeek === 0;
        $empleados = Empleado::with('cargo')->where('activo', true)->orderBy('apellido')->get();

        // Pre-cargar TODOS los campos de registros existentes para esa fecha
        // keyBy permite acceder como $registradas[$empleado_id]->hora_entrada etc.
        $registradas = Asistencia::whereDate('fecha', $fecha)
            ->get()
            ->keyBy('empleado_id');

        return view('rrhh.asistencias.registrar', compact('empleados', 'fecha', 'registradas', 'esDomingo'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'fecha'                          => 'required|date',
            'asistencias'                    => 'required|array',
            'asistencias.*.estado'           => 'required|in:presente,ausente,tardanza,medio_dia,feriado,licencia',
            'asistencias.*.hora_entrada'     => 'nullable|date_format:H:i',
            'asistencias.*.hora_salida'      => 'nullable|date_format:H:i',
            'asistencias.*.minutos_tardanza' => 'nullable|integer|min:0|max:480',
            'asistencias.*.observaciones'    => 'nullable|string|max:200',
        ]);

        // Se cargan de una vez para no consultar el horario empleado por
        // empleado dentro del bucle.
        $empleados = Empleado::whereIn('id', array_keys($request->asistencias))->get()->keyBy('id');

        DB::transaction(function () use ($request, $empleados) {
            foreach ($request->asistencias as $empleadoId => $datos) {
                $marcaje = $this->resolverMarcaje($empleados->get($empleadoId), $datos);

                Asistencia::updateOrCreate(
                    ['empleado_id' => $empleadoId, 'fecha' => $request->fecha],
                    [
                        'estado'           => $marcaje['estado'],
                        'hora_entrada'     => $datos['hora_entrada'] ?? null,
                        'hora_salida'      => $datos['hora_salida'] ?? null,
                        'minutos_tardanza' => $marcaje['minutos_tardanza'],
                        'observaciones'    => $datos['observaciones'] ?? null,
                        'user_id'          => Auth::id(),
                    ]
                );
            }
        });

        return redirect()->route('asistencias.index', ['fecha' => $request->fecha])
            ->with('success', 'Asistencias guardadas para ' . $request->fecha . '.');
    }

    public function edit(Asistencia $asistencia)
    {
        return view('rrhh.asistencias.edit', compact('asistencia'));
    }

    public function update(Request $request, Asistencia $asistencia)
    {
        $request->validate([
            'estado'           => 'required|in:presente,ausente,tardanza,medio_dia,feriado,licencia',
            'hora_entrada'     => 'nullable|date_format:H:i',
            'hora_salida'      => 'nullable|date_format:H:i',
            'minutos_tardanza' => 'nullable|integer|min:0|max:480',
            'observaciones'    => 'nullable|string|max:200',
        ]);

        $marcaje = $this->resolverMarcaje($asistencia->empleado, $request->all());

        $asistencia->update([
            'estado'           => $marcaje['estado'],
            'hora_entrada'     => $request->hora_entrada,
            'hora_salida'      => $request->hora_salida,
            'minutos_tardanza' => $marcaje['minutos_tardanza'],
            'observaciones'    => $request->observaciones,
            'user_id'          => Auth::id(),
        ]);

        return redirect()->route('asistencias.index')
            ->with('success', 'Asistencia actualizada.');
    }

    /**
     * Decide el estado y los minutos de atraso de un registro de asistencia.
     *
     * Si el empleado tiene horario, el atraso sale de comparar la hora de
     * entrada contra ese horario y no se acepta a mano: el dato que llega del
     * formulario es solo una vista previa. Sin horario no hay referencia, así
     * que se respeta lo que cargó el encargado.
     *
     * Un atraso detectado sobre un día marcado como "presente" cambia el
     * estado a "tardanza"; de otro modo el estado diría una cosa y los
     * minutos otra. Los demás estados (ausente, feriado, licencia…) se
     * respetan tal cual porque describen situaciones que el horario no ve.
     *
     * @param  array<string, mixed>  $datos
     * @return array{estado: string, minutos_tardanza: int}
     */
    private function resolverMarcaje(?Empleado $empleado, array $datos): array
    {
        $estado = $datos['estado'];

        if (!$empleado?->tiene_horario) {
            return [
                'estado'           => $estado,
                'minutos_tardanza' => $estado === 'tardanza' ? (int) ($datos['minutos_tardanza'] ?? 0) : 0,
            ];
        }

        // Solo los días efectivamente trabajados se comparan contra el horario.
        if (!\in_array($estado, Asistencia::ESTADOS_TRABAJADOS, true)) {
            return ['estado' => $estado, 'minutos_tardanza' => 0];
        }

        $tardanza = $empleado->calcularTardanza($datos['hora_entrada'] ?? null);

        if ($tardanza > 0 && $estado === 'presente') {
            $estado = 'tardanza';
        }

        return ['estado' => $estado, 'minutos_tardanza' => $tardanza];
    }
}
