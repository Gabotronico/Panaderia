<?php

namespace App\Http\Controllers;

use App\Models\Empleado;
use App\Models\Planilla;
use App\Models\PlanillaEmpleado;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Planilla de bono: un pago extra que el administrador le da a uno o varios
 * trabajadores (aguinaldo, premio, bono de fin de año), con su concepto y el
 * monto de cada uno.
 *
 * No sale de la asistencia ni descuenta adelantos: es plata aparte del sueldo.
 * Se guarda como una planilla de tipo «bono» para que siga el mismo camino que
 * las de sueldo: se marca pagada con su fecha, y esa fecha decide en qué mes
 * pesa en Finanzas.
 */
class BonoController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'admin']);
    }

    public function create()
    {
        $empleados = Empleado::activos()
            ->with('cargo')
            ->orderBy('nombre')
            ->orderBy('apellido')
            ->get();

        return view('rrhh.planillas.bono-create', compact('empleados'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'descripcion' => 'required|string|max:255',
            'fecha'       => 'required|date',
            'empleados'   => 'required|array|min:1',
            'empleados.*' => 'integer|exists:empleados,id',
            'montos'      => 'required|array',
            'montos.*'    => 'nullable|numeric|min:0',
        ], [
            'descripcion.required' => 'Indicá el concepto del bono (por ejemplo: «Aguinaldo 2026»).',
            'empleados.required'   => 'Elegí al menos un trabajador para el bono.',
            'empleados.min'        => 'Elegí al menos un trabajador para el bono.',
        ]);

        $seleccionados = Empleado::activos()
            ->with('cargo')
            ->whereIn('id', $request->empleados)
            ->get();

        if ($seleccionados->count() !== count(array_unique($request->empleados))) {
            return back()->withInput()->with('error',
                'Alguno de los trabajadores elegidos ya no está activo. Revisá la lista.'
            );
        }

        // Cada trabajador elegido tiene que llevar un monto: un bono de cero
        // ensucia la planilla y el PDF con una firma por nada.
        $montos = [];
        foreach ($seleccionados as $empleado) {
            $monto = round((float) ($request->montos[$empleado->id] ?? 0), 2);

            if ($monto <= 0) {
                return back()->withInput()->with('error',
                    "Indicá el monto del bono para {$empleado->nombre_completo}."
                );
            }

            $montos[$empleado->id] = $monto;
        }

        $planilla = DB::transaction(function () use ($request, $seleccionados, $montos) {
            // Un bono no tiene período trabajado: el «período» es el día del
            // bono. Nace cerrado porque no hay nada que calcular ni ajustar;
            // solo falta marcarlo pagado cuando salga la plata.
            $planilla = Planilla::create([
                'tipo'           => 'bono',
                'periodo_inicio' => $request->fecha,
                'periodo_fin'    => $request->fecha,
                'estado'         => 'cerrada',
                'observaciones'  => $request->descripcion,
                'total_general'  => array_sum($montos),
                'user_id'        => Auth::id(),
            ]);

            foreach ($seleccionados as $empleado) {
                PlanillaEmpleado::create([
                    'planilla_id'   => $planilla->id,
                    'empleado_id'   => $empleado->id,
                    'cargo'         => $empleado->cargo?->nombre,
                    'salario_bruto' => $montos[$empleado->id],
                    'total_neto'    => $montos[$empleado->id],
                ]);
            }

            return $planilla;
        });

        return redirect()->route('planillas.show', $planilla)->with('success',
            "Bono «{$request->descripcion}» registrado para {$seleccionados->count()} trabajador(es) por Bs "
            . number_format($planilla->total_general, 2)
            . '. Marcalo como pagado cuando entregues la plata.'
        );
    }
}
