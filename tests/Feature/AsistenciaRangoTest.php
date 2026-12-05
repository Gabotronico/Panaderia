<?php

namespace Tests\Feature;

use App\Models\Asistencia;
use App\Models\Cargo;
use App\Models\Empleado;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Asistencia por rango de fechas, con la paga de cada día y el resumen por
 * empleado del rango.
 */
class AsistenciaRangoTest extends TestCase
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

    /** Bs 720 semanales, turno de 12 h: Bs 120 el día, Bs 10 la hora. */
    private function empleado(): Empleado
    {
        $cargo = Cargo::query()->firstOrCreate(['nombre' => 'Panadero'], ['descripcion' => 'Produccion']);

        return Empleado::query()->create([
            'nombre' => 'Elias', 'apellido' => 'Prueba', 'ci' => 'RANGO-1', 'cargo_id' => $cargo->id,
            'salario_base' => 720, 'tipo_pago' => 'semanal', 'fecha_ingreso' => '2026-01-01',
            'hora_entrada' => '08:00', 'hora_salida' => '20:00', 'activo' => true,
        ]);
    }

    private function marcar(Empleado $e, string $fecha, string $estado, ?string $entrada = null, ?string $salida = null): void
    {
        Asistencia::query()->create([
            'empleado_id' => $e->id, 'fecha' => $fecha, 'estado' => $estado,
            'hora_entrada' => $entrada, 'hora_salida' => $salida, 'user_id' => $this->admin->id,
        ]);
    }

    public function test_el_rango_muestra_la_paga_de_cada_dia_y_el_total(): void
    {
        Carbon::setTestNow('2026-12-05');
        $e = $this->empleado();

        $this->marcar($e, '2026-11-30', 'presente', '08:00', '20:00');   // día completo: 120
        $this->marcar($e, '2026-12-01', 'presente', '08:00', '14:00');   // 6 de 12 h: 60
        $this->marcar($e, '2026-12-02', 'ausente');                      // 0
        $this->marcar($e, '2026-11-20', 'presente', '08:00', '20:00');   // fuera del rango

        $respuesta = $this->actingAs($this->admin)
            ->get(route('asistencias.index', ['desde' => '2026-11-30', 'hasta' => '2026-12-05']))
            ->assertOk()
            ->assertSee('Paga del día')
            ->assertSee('Bs 120.00')
            ->assertSee('Bs 60.00');

        $this->assertSame(3, $respuesta->viewData('asistencias')->total(), 'Solo los días del rango.');

        $resumen = $respuesta->viewData('resumen')->first();
        $this->assertSame(180.0, $resumen['total']);
        $this->assertSame(1.5, $resumen['dias']);
        $this->assertSame(1, $resumen['ausentes']);
        $this->assertSame(18.0, $resumen['horas']);
    }

    public function test_sin_filtros_muestra_hoy_y_el_parametro_fecha_sigue_sirviendo(): void
    {
        Carbon::setTestNow('2026-12-05');
        $e = $this->empleado();
        $this->marcar($e, '2026-12-05', 'presente', '08:00', '20:00');
        $this->marcar($e, '2026-12-04', 'presente', '08:00', '20:00');

        $this->actingAs($this->admin)->get(route('asistencias.index'))
            ->assertOk()
            ->assertViewHas('desde', '2026-12-05')
            ->assertViewHas('hasta', '2026-12-05');

        $this->assertSame(1, $this->actingAs($this->admin)
            ->get(route('asistencias.index', ['fecha' => '2026-12-04']))
            ->viewData('asistencias')->total());
    }

    public function test_el_domingo_no_suma_a_la_paga(): void
    {
        Carbon::setTestNow('2026-12-07');
        $e = $this->empleado();
        $this->marcar($e, '2026-12-06', 'presente', '08:00', '20:00'); // domingo

        $resumen = $this->actingAs($this->admin)
            ->get(route('asistencias.index', ['desde' => '2026-12-06', 'hasta' => '2026-12-06']))
            ->assertOk()
            ->viewData('resumen')->first();

        $this->assertSame(0.0, $resumen['total']);
    }

    /** Un día ya liquidado se paga con el sueldo de su planilla, no con el actual. */
    public function test_un_dia_ya_liquidado_usa_el_sueldo_de_su_planilla(): void
    {
        Carbon::setTestNow('2026-12-05');
        $e = $this->empleado();
        foreach (['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05'] as $f) {
            $this->marcar($e, $f, 'presente', '08:00', '20:00');
        }

        $this->actingAs($this->admin)->post(route('planillas.store'), [
            'tipo' => 'semanal', 'periodo_inicio' => '2026-11-30', 'periodo_fin' => '2026-12-05',
        ]);

        $e->update(['salario_base' => 900]);

        $resumen = $this->actingAs($this->admin)
            ->get(route('asistencias.index', ['desde' => '2026-11-30', 'hasta' => '2026-12-05']))
            ->viewData('resumen')->first();

        $this->assertSame(720.0, $resumen['total'], 'La semana ya liquidada sigue en 720, no en 900.');
    }
}
