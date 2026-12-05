<?php

namespace App\Http\Controllers;

use App\Models\Adelanto;
use App\Models\CompraInsumo;
use App\Models\GastoPago;
use App\Models\GastoVariable;
use App\Models\MermaInsumo;
use App\Models\Planilla;
use App\Models\Venta;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FinanzaController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'admin']);
    }

    public function index(Request $request)
    {
        $year   = (int) $request->input('year', now()->year);
        $month  = (int) $request->input('month', now()->month);

        $inicio = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $fin    = $inicio->copy()->endOfMonth();

        $actual   = $this->calcularPeriodo($inicio, $fin);
        $previo   = $inicio->copy()->subMonthNoOverflow();
        $anterior = $this->calcularPeriodo($previo->copy()->startOfMonth(), $previo->copy()->endOfMonth());

        // Tendencia de los últimos 12 meses
        $tendencia = [];
        for ($i = 11; $i >= 0; $i--) {
            $m = $inicio->copy()->subMonthsNoOverflow($i);
            $p = $this->calcularPeriodo($m->copy()->startOfMonth(), $m->copy()->endOfMonth());
            $tendencia[] = [
                'etiqueta' => $m->locale('es')->isoFormat('MMM'),
                'anio'     => $m->year,
                'mes'      => $m->month,
                'ingresos' => $p['ingresos'],
                'egresos'  => $p['egresos_total'],
                'utilidad' => $p['utilidad_neta'],
            ];
        }

        $periodo = $inicio->format('Y-m');

        // Desglose de gastos fijos del mes por categoría
        $gastosPorCategoria = GastoPago::query()
            ->join('gastos_fijos', 'gastos_pagos.gasto_fijo_id', '=', 'gastos_fijos.id')
            ->where('gastos_pagos.estado', 'pagado')
            ->where('gastos_pagos.periodo', $periodo)
            ->groupBy('gastos_fijos.categoria')
            ->select('gastos_fijos.categoria', DB::raw('SUM(gastos_pagos.monto_real) as total'))
            ->orderByDesc('total')
            ->get();

        // Desglose de los gastos variables del mes por categoría: en qué se
        // fue la plata de los gastos ocasionales (transporte, limpieza...).
        $variablesPorCategoria = GastoVariable::query()
            ->enPeriodo($inicio, $fin)
            ->groupBy('categoria')
            ->select('categoria', DB::raw('SUM(monto) as total'), DB::raw('COUNT(*) as cantidad'))
            ->orderByDesc('total')
            ->get();

        // Compromisos del período que aún no se han pagado
        $sinPagar = GastoPago::whereIn('estado', ['pendiente', 'vencido'])
            ->where('periodo', $periodo)
            ->get();

        $pendientes = [
            'gastos'     => (float) $sinPagar->sum('monto_estimado'),
            'cantidad'   => $sinPagar->count(),
            'vencidos'   => $sinPagar->where('estado', 'vencido')->count(),
            // Una planilla en borrador todavía no tiene fecha de pago, así que
            // se la anticipa por el cierre del período: es el sábado en que se
            // va a pagar, el mismo día que después definirá su mes contable.
            'borradores' => Planilla::where('estado', 'borrador')
                                ->whereBetween('periodo_fin', [$inicio->toDateString(), $fin->toDateString()])
                                ->count(),
        ];

        return view('finanzas.index', compact(
            'actual', 'anterior', 'tendencia', 'gastosPorCategoria', 'variablesPorCategoria', 'pendientes',
            'year', 'month', 'inicio', 'fin'
        ));
    }

    /**
     * Consolida ingresos y egresos de todos los módulos para un rango de fechas.
     */
    private function calcularPeriodo(Carbon $inicio, Carbon $fin): array
    {
        // ── INGRESOS ────────────────────────────────────────────────
        $ingresos = (float) Venta::where('estado', 'completada')
            ->whereBetween('created_at', [$inicio->copy()->startOfDay(), $fin->copy()->endOfDay()])
            ->sum('total');

        $numVentas = Venta::where('estado', 'completada')
            ->whereBetween('created_at', [$inicio->copy()->startOfDay(), $fin->copy()->endOfDay()])
            ->count();

        // ── COSTOS DIRECTOS ─────────────────────────────────────────
        // Las columnas de fecha guardan el día sin hora, así que los límites
        // van como 'Y-m-d'. Si se pasara el Carbon completo, el motor compara
        // '2026-08-01' contra '2026-08-01 00:00:00' como texto y deja fuera
        // justamente los registros del último día del rango.
        $desde = $inicio->toDateString();
        $hasta = $fin->toDateString();

        $compras = (float) CompraInsumo::whereBetween('fecha', [$desde, $hasta])->sum('total');

        // La merma guarda cantidad, no monto: se valoriza al costo del insumo
        $mermas = (float) MermaInsumo::query()
            ->join('insumos', 'mermas_insumos.insumo_id', '=', 'insumos.id')
            ->whereBetween('mermas_insumos.fecha', [$desde, $hasta])
            ->sum(DB::raw('mermas_insumos.cantidad * insumos.costo_unitario'));

        // Gastos ocasionales de operar: transporte, fletes, una reparación
        // puntual. Van acá arriba, junto a las compras, porque pesan sobre la
        // utilidad bruta: son costo de mover el negocio, no gastos de
        // estructura como el alquiler o la luz.
        $gastosVariables = (float) GastoVariable::whereBetween('fecha', [$desde, $hasta])->sum('monto');

        // La merma NO se suma al costo: el insumo perdido ya se pagó cuando se
        // compró, y las compras se cuentan enteras acá arriba. Sumarla otra vez
        // cobraría dos veces la misma plata e inflaría la pérdida. Se mantiene
        // calculada porque sirve como indicador de cuánto se está perdiendo por
        // vencimiento o mal manejo, pero se muestra aparte del resultado.
        $costosDirectos = $compras + $gastosVariables;

        // ── GASTOS OPERATIVOS ───────────────────────────────────────
        // La planilla se imputa al mes en que SE PAGÓ, no al que arranca ni al
        // que termina el período: criterio de caja, el sueldo pesa el día que
        // la plata sale del cajón. Así una semana de lunes 31/08 a sábado
        // 05/09 es costo de septiembre, que es cuando se cobró.
        // Y solo pesa como gasto cuando ya se pagó: mientras está en borrador
        // o cerrada es un cálculo, no plata que salió de la caja.
        $planillas = (float) Planilla::sueldos()
            ->where('estado', 'pagada')
            ->whereBetween('fecha_pago', [$desde, $hasta])
            ->sum('total_general');

        // Los bonos siguen el mismo criterio que la planilla de sueldo: pesan
        // el día que se pagaron. Van en su propia línea para que un aguinaldo
        // no se confunda con un aumento del costo de sueldos.
        $bonos = (float) Planilla::bonos()
            ->where('estado', 'pagada')
            ->whereBetween('fecha_pago', [$desde, $hasta])
            ->sum('total_general');

        // Los adelantos son sueldo entregado antes de tiempo. La planilla
        // guarda el NETO (lo ganado menos los adelantos), así que si no se
        // suman acá esa plata no aparece como gasto en ningún mes. Se cargan
        // el día en que se entregaron, que es cuando salió del cajón: así
        // ganado = adelantos (en su fecha) + neto (en la fecha de pago), sin
        // contar dos veces. Un adelanto que todavía no se descontó también
        // cuenta, porque la plata ya salió.
        $adelantos = (float) Adelanto::whereBetween('fecha', [$desde, $hasta])->sum('monto');

        // Se imputa al período al que corresponde el gasto, no a la fecha en que
        // se pagó: la luz de enero es costo de enero aunque se pague en marzo.
        $gastosFijos = (float) GastoPago::where('estado', 'pagado')
            ->where('periodo', $inicio->format('Y-m'))
            ->sum('monto_real');

        $personal         = $planillas + $bonos + $adelantos;
        $gastosOperativos = $personal + $gastosFijos;

        // ── RESULTADOS ──────────────────────────────────────────────
        $utilidadBruta = $ingresos - $costosDirectos;
        $utilidadNeta  = $utilidadBruta - $gastosOperativos;
        $egresosTotal  = $costosDirectos + $gastosOperativos;

        return [
            'ingresos'          => round($ingresos, 2),
            'num_ventas'        => $numVentas,
            'ticket_promedio'   => $numVentas > 0 ? round($ingresos / $numVentas, 2) : 0.0,
            'compras'           => round($compras, 2),
            'gastos_variables'  => round($gastosVariables, 2),
            'mermas'            => round($mermas, 2),
            'costos_directos'   => round($costosDirectos, 2),
            'planillas'         => round($planillas, 2),
            'bonos'             => round($bonos, 2),
            'adelantos'         => round($adelantos, 2),
            'personal'          => round($personal, 2),
            'gastos_fijos'      => round($gastosFijos, 2),
            'gastos_operativos' => round($gastosOperativos, 2),
            'egresos_total'     => round($egresosTotal, 2),
            'utilidad_bruta'    => round($utilidadBruta, 2),
            'utilidad_neta'     => round($utilidadNeta, 2),
            'margen_bruto'      => $ingresos > 0 ? round(($utilidadBruta / $ingresos) * 100, 1) : 0.0,
            'margen_neto'       => $ingresos > 0 ? round(($utilidadNeta / $ingresos) * 100, 1) : 0.0,
        ];
    }
}
