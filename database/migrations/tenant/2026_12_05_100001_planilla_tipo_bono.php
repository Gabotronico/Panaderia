<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Planillas de bono: un pago extra (aguinaldo, premio, bono de fin de año)
 * que el administrador le da a uno o varios trabajadores, con su concepto y
 * su monto, fuera del sueldo calculado por asistencia.
 *
 * Van en la misma tabla que las planillas de sueldo para que sigan el mismo
 * camino: se marcan pagadas con su fecha y Finanzas las imputa al mes de esa
 * fecha. Por eso «tipo» deja de ser ENUM: sumar un valor a un ENUM es una
 * migración distinta por motor (SQLite en escritorio, MariaDB en el VPS);
 * como texto, los valores válidos los decide Planilla::TIPOS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('planillas', function (Blueprint $table) {
            $table->string('tipo', 20)->change();
        });
    }

    public function down(): void
    {
        Schema::table('planillas', function (Blueprint $table) {
            $table->enum('tipo', ['mensual', 'semanal'])->change();
        });
    }
};
