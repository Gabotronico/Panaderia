<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlanillaEmpleado extends Model
{
    protected $table = 'planilla_empleado';

    protected $fillable = [
        'planilla_id', 'empleado_id',
        'salario_base', 'valor_dia', 'jornada_horas', 'tarifa_hora', 'cargo',
        'dias_trabajados', 'dias_ausentes', 'dias_tardanza', 'dias_medio', 'dias_pagados',
        'horas_extra', 'monto_horas_extra', 'detalle_horas_extra',
        'adelantos_descontados', 'saldo_adelantos',
        'salario_bruto', 'total_neto',
    ];

    protected $casts = [
        'salario_base'          => 'decimal:2',
        'valor_dia'             => 'decimal:2',
        'jornada_horas'         => 'decimal:2',
        'tarifa_hora'           => 'decimal:2',
        'saldo_adelantos'       => 'decimal:2',
        'dias_pagados'          => 'decimal:2',
        'horas_extra'           => 'decimal:2',
        'monto_horas_extra'     => 'decimal:2',
        'adelantos_descontados' => 'decimal:2',
        'salario_bruto'         => 'decimal:2',
        'total_neto'            => 'decimal:2',
    ];

    /**
     * Neto a pagar: lo ganado por días trabajados, más lo que el administrador
     * haya decidido pagar por horas extra, menos los adelantos ya entregados.
     *
     * Las horas extra se suman DESPUÉS del descuento de adelantos y no agrandan
     * la bolsa de la que estos se descuentan: cuál adelanto entra en la planilla
     * se resolvió al generarla, y recalcularlo acá cambiaría de forma silenciosa
     * la deuda que el empleado arrastra al período siguiente.
     */
    public function calcularNeto(): float
    {
        return round(
            (float) $this->salario_bruto
            + (float) $this->monto_horas_extra
            - (float) $this->adelantos_descontados,
            2
        );
    }

    /**
     * Días pagados en la planilla. Las generadas antes de pagar por horas no
     * los guardaron: para ellas vale el cálculo por estado de entonces.
     */
    public function getDiasEfectivosAttribute(): float
    {
        return $this->dias_pagados !== null
            ? (float) $this->dias_pagados
            : $this->dias_trabajados + $this->dias_medio * 0.5;
    }

    /**
     * Datos del empleado TAL COMO ESTABAN al generar la planilla. Si se le
     * cambia el sueldo después, la planilla vieja sigue mostrando el sueldo
     * con el que se calculó. Las filas anteriores a guardar esta foto que no
     * se pudieron reconstruir caen al dato actual del empleado.
     */
    public function getSalarioBaseFotoAttribute(): float
    {
        return (float) ($this->salario_base ?? $this->empleado->salario_base);
    }

    public function getValorDiaFotoAttribute(): float
    {
        return (float) ($this->valor_dia ?? $this->empleado->valor_dia);
    }

    public function getTarifaHoraFotoAttribute(): float
    {
        return (float) ($this->tarifa_hora ?? $this->empleado->tarifa_hora);
    }

    public function getCargoFotoAttribute(): string
    {
        return $this->cargo ?? ($this->empleado->cargo->nombre ?? '—');
    }

    public function planilla()
    {
        return $this->belongsTo(Planilla::class);
    }

    public function empleado()
    {
        return $this->belongsTo(Empleado::class);
    }
}
