<?php

namespace Tests\Feature;

use App\Models\Asistencia;
use App\Models\Cargo;
use App\Models\Empleado;
use App\Models\Planilla;
use App\Models\PlanillaEmpleado;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * - La tarifa por hora usa la jornada del empleado (12 h en Luna), no 8 fijas.
 * - La planilla conserva el sueldo con el que se calculó aunque después se le
 *   cambie el sueldo al empleado.
 */
class PlanillaFotoEmpleadoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Administrador');
    }

    private function empleado(float $salario, ?string $entrada = '08:00', ?string $salida = '20:00'): Empleado
    {
        $cargo = Cargo::query()->firstOrCreate(['nombre' => 'Panadero'], ['descripcion' => 'Produccion']);

        return Empleado::query()->create([
            'nombre'        => 'Ana',
            'apellido'      => 'Prueba',
            'ci'            => 'FOTO-' . uniqid(),
            'cargo_id'      => $cargo->id,
            'salario_base'  => $salario,
            'tipo_pago'     => 'semanal',
            'fecha_ingreso' => '2026-01-01',
            'hora_entrada'  => $entrada,
            'hora_salida'   => $salida,
            'activo'        => true,
        ]);
    }

    private function semana(Empleado $empleado, string $lunes): Planilla
    {
        $inicio = Carbon::parse($lunes);
        for ($i = 0; $i < 6; $i++) {
            Asistencia::query()->create([
                'empleado_id' => $empleado->id,
                'fecha'       => $inicio->copy()->addDays($i)->toDateString(),
                'estado'      => 'presente',
                'user_id'     => $this->admin->id,
            ]);
        }

        $this->actingAs($this->admin)->post(route('planillas.store'), [
            'tipo'           => 'semanal',
            'periodo_inicio' => $inicio->toDateString(),
            'periodo_fin'    => $inicio->copy()->addDays(5)->toDateString(),
        ]);

        return Planilla::query()->where('periodo_inicio', $inicio->toDateString())->firstOrFail();
    }

    public function test_la_hora_de_un_turno_de_12_horas_divide_entre_12(): void
    {
        // Bs 720 semanales = Bs 120 por día. Con jornada de 12 h, Bs 10 la hora.
        $doce = $this->empleado(720, '08:00', '20:00');
        $this->assertSame(12.0, $doce->jornada_horas);
        $this->assertSame(10.0, $doce->tarifa_hora);

        // Sin horario cargado sigue valiendo la jornada estándar de 8 h.
        $sinHorario = $this->empleado(720, null, null);
        $this->assertSame(15.0, $sinHorario->tarifa_hora);
    }

    /** La ficha y la edición muestran la jornada propia, no «8 h» fijo. */
    public function test_las_pantallas_del_empleado_muestran_su_jornada(): void
    {
        $doce = $this->empleado(800, '08:00', '20:00');

        $this->actingAs($this->admin)->get(route('empleados.show', $doce))
            ->assertOk()
            ->assertSee('Por hora (12 h/día)')
            ->assertSee('Bs 11.11')
            ->assertDontSee('8 h/día');

        $this->actingAs($this->admin)->get(route('empleados.edit', $doce))
            ->assertOk()
            ->assertSee('horasJornada()', false)
            ->assertDontSee('diario / 8', false);

        $cuatro = $this->empleado(300, '16:00', '20:00');
        $this->actingAs($this->admin)->get(route('empleados.show', $cuatro))
            ->assertOk()
            ->assertSee('Por hora (4 h/día)')
            ->assertSee('Bs 12.50');
    }

    public function test_cambiar_el_sueldo_no_altera_las_planillas_anteriores(): void
    {
        Carbon::setTestNow('2026-11-28');

        $empleado = $this->empleado(756);
        $vieja    = $this->semana($empleado, '2026-11-23');

        // Se le sube el sueldo después de generar la planilla.
        $empleado->update(['salario_base' => 800]);

        $detalle = $vieja->detalles()->firstOrFail();
        $this->assertSame('756.00', (string) $detalle->salario_base);
        $this->assertSame('126.00', (string) $detalle->valor_dia);
        $this->assertSame('10.50', (string) $detalle->tarifa_hora, '756 / 6 días / 12 h');
        $this->assertSame('Panadero', $detalle->cargo);

        $this->actingAs($this->admin)->get(route('planillas.show', $vieja))
            ->assertOk()
            ->assertSee('Bs 756.00')
            ->assertDontSee('Bs 800.00');

        $this->actingAs($this->admin)->get(route('planillas.pdf', $vieja))->assertOk();

        // La planilla siguiente sí usa el sueldo nuevo.
        Carbon::setTestNow('2026-12-05');
        $nueva = $this->semana($empleado, '2026-11-30');
        $this->assertSame('800.00', (string) $nueva->detalles()->firstOrFail()->salario_base);
        $this->assertSame('800.00', (string) $nueva->total_general);
    }

    /**
     * Las planillas viejas no guardaban el sueldo: la migración lo reconstruye
     * desde lo pagado. Caso real de Luna: semana de 5,83 días pagada con Bs 735
     * cuando el sueldo era 756 (y hoy es 800).
     */
    public function test_la_migracion_reconstruye_el_sueldo_de_las_planillas_viejas(): void
    {
        $empleado = $this->empleado(800);

        $crear = function (string $inicio, float $bruto, ?float $dias) use ($empleado) {
            $p = Planilla::query()->create([
                'tipo' => 'semanal', 'periodo_inicio' => $inicio, 'periodo_fin' => $inicio,
                'estado' => 'pagada', 'total_general' => $bruto, 'user_id' => $this->admin->id,
            ]);

            return PlanillaEmpleado::query()->create([
                'planilla_id' => $p->id, 'empleado_id' => $empleado->id,
                'dias_trabajados' => 6, 'dias_pagados' => $dias,
                'salario_bruto' => $bruto, 'total_neto' => $bruto,
            ]);
        };

        $completa = $crear('2026-11-09', 756, 6);
        $parcial  = $crear('2026-11-16', 735, 5.83);
        $actual   = $crear('2026-11-30', 733.33, 5.5);

        DB::table('planilla_empleado')->update([
            'salario_base' => null, 'valor_dia' => null, 'tarifa_hora' => null, 'cargo' => null,
        ]);

        $migracion = require database_path('migrations/tenant/2026_12_05_100002_foto_del_empleado_en_planilla.php');
        (new \ReflectionMethod($migracion, 'completarPlanillasExistentes'))->invoke($migracion);

        $this->assertSame('756.00', (string) $completa->refresh()->salario_base);
        $this->assertSame('756.00', (string) $parcial->refresh()->salario_base,
            'La estimación 756,43 se ajusta al sueldo exacto de la semana completa.');
        $this->assertSame('800.00', (string) $actual->refresh()->salario_base,
            '733,33 en 5,5 días es el sueldo de 800.');
        $this->assertSame('10.50', (string) $completa->tarifa_hora);
        $this->assertSame('Panadero', $completa->cargo);
    }

    /** Una semana completa pagada 499,98 por el viejo redondeo no se impone sobre 500. */
    public function test_el_sueldo_real_gana_al_que_salio_del_viejo_redondeo(): void
    {
        $empleado = $this->empleado(500);
        $migracion = require database_path('migrations/tenant/2026_12_05_100002_foto_del_empleado_en_planilla.php');

        $ids = [];
        foreach ([['2026-07-27', 499.98, 6], ['2026-08-10', 83.33, 1]] as [$inicio, $bruto, $dias]) {
            $p = Planilla::query()->create([
                'tipo' => 'semanal', 'periodo_inicio' => $inicio, 'periodo_fin' => $inicio,
                'estado' => 'pagada', 'total_general' => $bruto, 'user_id' => $this->admin->id,
            ]);
            $ids[] = PlanillaEmpleado::query()->create([
                'planilla_id' => $p->id, 'empleado_id' => $empleado->id,
                'dias_trabajados' => $dias, 'salario_bruto' => $bruto, 'total_neto' => $bruto,
            ])->id;
        }

        (new \ReflectionMethod($migracion, 'completarPlanillasExistentes'))->invoke($migracion);

        foreach ($ids as $id) {
            $this->assertSame('500.00', (string) PlanillaEmpleado::find($id)->salario_base);
        }
    }
}
