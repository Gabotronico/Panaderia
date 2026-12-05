<?php

namespace Tests\Feature;

use App\Models\Adelanto;
use App\Models\Asistencia;
use App\Models\Cargo;
use App\Models\Empleado;
use App\Models\Planilla;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Planillas de bono y adelantos de sueldo en Finanzas.
 *
 * - El bono es un pago aparte del sueldo, con concepto y monto por trabajador,
 *   que pesa en el mes en que se paga.
 * - El adelanto pesa el día en que se entregó: la planilla guarda el neto, así
 *   que sin esa línea la plata adelantada no aparecía en ningún mes.
 */
class BonoYAdelantosTest extends TestCase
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

    private function empleado(string $ci, string $nombre = 'Ana'): Empleado
    {
        $cargo = Cargo::query()->firstOrCreate(
            ['nombre' => 'Panadero'],
            ['descripcion' => 'Produccion']
        );

        return Empleado::query()->create([
            'nombre'        => $nombre,
            'apellido'      => 'Prueba',
            'ci'            => $ci,
            'cargo_id'      => $cargo->id,
            'salario_base'  => 600,
            'tipo_pago'     => 'semanal',
            'fecha_ingreso' => '2026-01-01',
            'activo'        => true,
        ]);
    }

    private function semanaCompleta(Empleado $empleado, array $dias): void
    {
        foreach ($dias as $fecha) {
            Asistencia::query()->create([
                'empleado_id' => $empleado->id,
                'fecha'       => $fecha,
                'estado'      => 'presente',
                'user_id'     => $this->admin->id,
            ]);
        }
    }

    private function adelanto(Empleado $empleado, float $monto, string $fecha): Adelanto
    {
        return Adelanto::query()->create([
            'empleado_id' => $empleado->id,
            'monto'       => $monto,
            'fecha'       => $fecha,
            'user_id'     => $this->admin->id,
        ]);
    }

    private function finanzas(int $year, int $month): array
    {
        return $this->actingAs($this->admin)
            ->get(route('finanzas.index', ['year' => $year, 'month' => $month]))
            ->assertOk()
            ->viewData('actual');
    }

    public function test_el_bono_se_registra_con_concepto_y_monto_por_trabajador(): void
    {
        Carbon::setTestNow('2026-12-05');

        $ana  = $this->empleado('B-1', 'Ana');
        $luis = $this->empleado('B-2', 'Luis');
        $this->empleado('B-3', 'Sin bono');

        $this->actingAs($this->admin)->get(route('planillas.bono.create'))->assertOk();

        $this->actingAs($this->admin)->post(route('planillas.bono.store'), [
            'descripcion' => 'Aguinaldo 2026',
            'fecha'       => '2026-12-05',
            'empleados'   => [$ana->id, $luis->id],
            'montos'      => [$ana->id => 500, $luis->id => 350.5],
        ])->assertSessionHas('success');

        $bono = Planilla::query()->firstOrFail();
        $this->assertSame('bono', $bono->tipo);
        $this->assertSame('cerrada', $bono->estado, 'El bono nace listo para pagar.');
        $this->assertSame('Aguinaldo 2026', $bono->observaciones);
        $this->assertSame('850.50', (string) $bono->total_general);
        $this->assertCount(2, $bono->detalles, 'Solo entran los trabajadores elegidos.');

        $this->actingAs($this->admin)->get(route('planillas.show', $bono))
            ->assertOk()
            ->assertSee('Aguinaldo 2026')
            ->assertSee('Luis Prueba');

        $this->actingAs($this->admin)->get(route('planillas.index'))
            ->assertOk()
            ->assertSee('Aguinaldo 2026');

        $this->actingAs($this->admin)->get(route('planillas.pdf', $bono))->assertOk();
    }

    public function test_el_bono_pide_monto_a_cada_trabajador_elegido(): void
    {
        $ana = $this->empleado('B-1');

        $this->actingAs($this->admin)->post(route('planillas.bono.store'), [
            'descripcion' => 'Premio',
            'fecha'       => '2026-12-05',
            'empleados'   => [$ana->id],
            'montos'      => [$ana->id => 0],
        ])->assertSessionHas('error');

        $this->assertSame(0, Planilla::query()->count());
    }

    public function test_el_bono_pesa_en_finanzas_el_mes_en_que_se_paga_y_en_su_propia_linea(): void
    {
        Carbon::setTestNow('2027-01-04');

        $ana = $this->empleado('B-1');

        // Fechado en diciembre, pero la plata recién salió en enero.
        $this->actingAs($this->admin)->post(route('planillas.bono.store'), [
            'descripcion' => 'Aguinaldo 2026',
            'fecha'       => '2026-12-24',
            'empleados'   => [$ana->id],
            'montos'      => [$ana->id => 600],
        ]);
        $bono = Planilla::query()->firstOrFail();

        $this->assertSame(0.0, $this->finanzas(2026, 12)['bonos'],
            'Mientras no se paga, el bono no es gasto.');

        $this->actingAs($this->admin)->post(route('planillas.pagar', $bono), [
            'fecha_pago' => '2027-01-04',
        ])->assertSessionHas('success');

        $diciembre = $this->finanzas(2026, 12);
        $enero     = $this->finanzas(2027, 1);

        $this->assertSame(0.0, $diciembre['bonos']);
        $this->assertSame(600.0, $enero['bonos']);
        $this->assertSame(0.0, $enero['planillas'], 'El bono no se mezcla con los sueldos.');
        $this->assertSame(600.0, $enero['gastos_operativos']);
    }

    public function test_un_bono_se_puede_pagar_antes_de_su_fecha(): void
    {
        Carbon::setTestNow('2026-12-20');

        $ana = $this->empleado('B-1');
        $this->actingAs($this->admin)->post(route('planillas.bono.store'), [
            'descripcion' => 'Aguinaldo 2026',
            'fecha'       => '2026-12-24',
            'empleados'   => [$ana->id],
            'montos'      => [$ana->id => 600],
        ]);
        $bono = Planilla::query()->firstOrFail();

        $this->actingAs($this->admin)->post(route('planillas.pagar', $bono), [
            'fecha_pago' => '2026-12-20',
        ])->assertSessionHasNoErrors();

        $this->assertSame('pagada', $bono->refresh()->estado);
    }

    public function test_el_adelanto_pesa_en_finanzas_el_dia_que_se_entrego(): void
    {
        Carbon::setTestNow('2026-12-05');

        $ana = $this->empleado('A-1');
        $this->semanaCompleta($ana, ['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05']);

        // Le adelantaron Bs 200 el viernes 27/11, antes de empezar la semana.
        $this->adelanto($ana, 200, '2026-11-27');

        $this->actingAs($this->admin)->post(route('planillas.store'), [
            'tipo'           => 'semanal',
            'periodo_inicio' => '2026-11-30',
            'periodo_fin'    => '2026-12-05',
        ]);
        $planilla = Planilla::query()->firstOrFail();

        $this->assertSame('400.00', (string) $planilla->total_general,
            'El adelanto pendiente de antes del período se descuenta en esta planilla.');

        $this->actingAs($this->admin)->post(route('planillas.cerrar', $planilla));
        $this->actingAs($this->admin)->post(route('planillas.pagar', $planilla), ['fecha_pago' => '2026-12-05']);

        $noviembre = $this->finanzas(2026, 11);
        $diciembre = $this->finanzas(2026, 12);

        // Ganó 600: 200 salieron en noviembre como adelanto y 400 en
        // diciembre como neto de la planilla. Nada se pierde ni se duplica.
        $this->assertSame(200.0, $noviembre['adelantos']);
        $this->assertSame(0.0, $noviembre['planillas']);
        $this->assertSame(400.0, $diciembre['planillas']);
        $this->assertSame(0.0, $diciembre['adelantos']);
        $this->assertSame(600.0, $noviembre['personal'] + $diciembre['personal']);
    }

    public function test_el_adelanto_que_no_entro_se_descuenta_en_la_planilla_siguiente(): void
    {
        Carbon::setTestNow('2026-12-12');

        $ana = $this->empleado('A-1');

        // Primera semana: trabajó un solo día (Bs 100) y pidió Bs 300.
        $this->semanaCompleta($ana, ['2026-11-30']);
        $adelanto = $this->adelanto($ana, 300, '2026-12-01');

        $this->actingAs($this->admin)->post(route('planillas.store'), [
            'tipo' => 'semanal', 'periodo_inicio' => '2026-11-30', 'periodo_fin' => '2026-12-05',
        ]);
        $this->assertNull($adelanto->refresh()->planilla_id, 'No alcanzó el sueldo: queda pendiente.');

        // Segunda semana completa: ahí sí se descuenta.
        $this->semanaCompleta($ana, ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12']);
        $this->actingAs($this->admin)->post(route('planillas.store'), [
            'tipo' => 'semanal', 'periodo_inicio' => '2026-12-07', 'periodo_fin' => '2026-12-12',
        ]);

        $segunda = Planilla::query()->where('periodo_inicio', '2026-12-07')->firstOrFail();
        $this->assertSame($segunda->id, $adelanto->refresh()->planilla_id);
        $this->assertSame('300.00', (string) $segunda->total_general);
    }
}
