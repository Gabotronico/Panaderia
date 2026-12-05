<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La planilla guarda una foto del empleado tal como estaba al generarla.
 *
 * Hasta ahora el detalle solo guardaba lo ganado; el salario base, el valor
 * del día, la tarifa por hora y el cargo se leían del empleado al mostrarla.
 * Al subirle el sueldo a alguien, todas sus planillas viejas pasaban a
 * mostrar el sueldo nuevo al lado de un «ganado» calculado con el viejo, y
 * el usuario no entendía de dónde salían los números.
 *
 * Para las planillas que ya existen, el salario de entonces se reconstruye
 * desde lo que efectivamente se pagó: ganado ÷ días pagados × días del ciclo.
 * Como los días pagados se guardaron redondeados a 2 decimales, el resultado
 * puede salir corrido unos centavos; si coincide (±1 %) con el salario de una
 * semana completa del mismo empleado o con su salario actual, se usa ese valor
 * exacto. La jornada y el cargo de entonces no se guardaron: se toman los
 * actuales. El saldo de adelantos adeudado tampoco: queda vacío.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('planilla_empleado', function (Blueprint $table) {
            $table->decimal('salario_base', 10, 2)->nullable()->after('empleado_id')
                ->comment('Sueldo del ciclo del empleado al generar la planilla');
            $table->decimal('valor_dia', 10, 2)->nullable()->after('salario_base');
            $table->decimal('jornada_horas', 5, 2)->nullable()->after('valor_dia');
            $table->decimal('tarifa_hora', 10, 2)->nullable()->after('jornada_horas');
            $table->string('cargo', 100)->nullable()->after('tarifa_hora');
            $table->decimal('saldo_adelantos', 10, 2)->nullable()->after('adelantos_descontados')
                ->comment('Adelantos que quedaron debiendo después de esta planilla');
        });

        $this->completarPlanillasExistentes();
    }

    public function down(): void
    {
        Schema::table('planilla_empleado', function (Blueprint $table) {
            $table->dropColumn(['salario_base', 'valor_dia', 'jornada_horas', 'tarifa_hora', 'cargo', 'saldo_adelantos']);
        });
    }

    private function completarPlanillasExistentes(): void
    {
        $diasMes    = (int) config('nomina.dias_mes', 26);
        $diasSemana = (int) config('nomina.dias_semana', 6);
        $jornadaStd = (float) config('nomina.horas_jornada', 8);

        $filas = DB::table('planilla_empleado as d')
            ->join('planillas as p', 'p.id', '=', 'd.planilla_id')
            ->join('empleados as e', 'e.id', '=', 'd.empleado_id')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->select(
                'd.id', 'd.empleado_id', 'd.salario_bruto', 'd.dias_pagados', 'd.dias_trabajados', 'd.dias_medio',
                'p.tipo', 'e.salario_base as salario_actual', 'e.hora_entrada', 'e.hora_salida', 'c.nombre as cargo'
            )
            ->get();

        // Salarios exactos conocidos por empleado: los de semanas completas,
        // donde lo ganado es justamente el salario del ciclo.
        $exactos = [];
        foreach ($filas as $f) {
            if ($f->tipo === 'bono') {
                continue;
            }
            $divisor = $f->tipo === 'mensual' ? $diasMes : $diasSemana;
            if (abs($this->dias($f) - $divisor) < 0.001) {
                $exactos[$f->empleado_id][] = round((float) $f->salario_bruto, 2);
            }
        }

        foreach ($filas as $f) {
            $jornada = $this->jornada($f->hora_entrada, $f->hora_salida) ?? $jornadaStd;
            $datos   = ['cargo' => $f->cargo, 'jornada_horas' => $jornada];

            if ($f->tipo !== 'bono') {
                $divisor = $f->tipo === 'mensual' ? $diasMes : $diasSemana;
                $dias    = $this->dias($f);

                $base = $dias > 0
                    ? $this->ajustar(
                        (float) $f->salario_bruto / $dias * $divisor,
                        $exactos[$f->empleado_id] ?? [],
                        round((float) $f->salario_actual, 2)
                    )
                    : round((float) $f->salario_actual, 2);

                $datos['salario_base'] = $base;
                $datos['valor_dia']    = round($base / $divisor, 2);
                $datos['tarifa_hora']  = round($base / $divisor / $jornada, 2);
            }

            DB::table('planilla_empleado')->where('id', $f->id)->update($datos);
        }
    }

    private function dias(object $f): float
    {
        return $f->dias_pagados !== null
            ? (float) $f->dias_pagados
            : (float) $f->dias_trabajados + (float) $f->dias_medio * 0.5;
    }

    /**
     * Si la estimación cae a ±1 % de un salario conocido, se usa ese.
     *
     * Entre varios candidatos gana el que más semanas completas se pagó, y a
     * igualdad, el salario actual. Así una semana vieja pagada 499,98 por el
     * antiguo error de redondeo no se impone sobre los 500 reales.
     */
    private function ajustar(float $estimado, array $exactos, float $actual): float
    {
        $votos = [];
        foreach (array_merge($exactos, [$actual]) as $valor) {
            if ($valor > 0 && abs($estimado - $valor) / $valor <= 0.01) {
                $clave = number_format($valor, 2, '.', '');
                $votos[$clave] = ($votos[$clave] ?? 0) + ($valor === $actual ? 1.5 : 1);
            }
        }

        if (! $votos) {
            return round($estimado, 2);
        }

        arsort($votos);

        return (float) array_key_first($votos);
    }

    /** Horas entre entrada y salida, contemplando el cruce de medianoche. */
    private function jornada(?string $entrada, ?string $salida): ?float
    {
        if (! $entrada || ! $salida) {
            return null;
        }

        $min = fn (string $h) => (int) substr($h, 0, 2) * 60 + (int) substr($h, 3, 2);
        $dif = $min($salida) - $min($entrada);

        return round(($dif <= 0 ? $dif + 1440 : $dif) / 60, 2);
    }
};
