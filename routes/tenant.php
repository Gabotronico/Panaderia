<?php

declare(strict_types=1);

use App\Http\Controllers\ActualizacionController;
use App\Http\Controllers\AdelantoController;
use App\Http\Controllers\AlmacenController;
use App\Http\Controllers\AsistenciaController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BonoController;
use App\Http\Controllers\CargoController;
use App\Http\Controllers\CategoriaController;
use App\Http\Controllers\CorteCajaController;
use App\Http\Controllers\EmpleadoController;
use App\Http\Controllers\EntradaTokenController;
use App\Http\Controllers\FinanzaController;
use App\Http\Controllers\GastoFijoController;
use App\Http\Controllers\GastoPagoController;
use App\Http\Controllers\GastoVariableController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InsumoController;
use App\Http\Controllers\LocalStorageController;
use App\Http\Controllers\PlanillaController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\ProduccionController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VentaController;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByPath;

/*
| Rutas de cada panadería, bajo su id: obrador.incgroupbo.com/luna/...
| La panadería se identifica por ese primer segmento y desde ahí toda la
| petición trabaja sobre su base de datos. Al iniciarla se fija el id como
| valor por defecto de {tenant} (AislarEstadoPorTenant), así que route()
| arma las URLs sin pasarlo a mano.
|
| Se registran después de las del dominio central (routes/web.php): /panel,
| /interno y /up les ganan, y esos ids están reservados (AltaPanaderia).
*/

Route::middleware([
    'web',
    InitializeTenancyByPath::class,
    'licencia.vigente',
])->prefix('{tenant}')->where(['tenant' => '[a-z0-9]([a-z0-9-]*[a-z0-9])?'])->group(function () {
    Route::middleware('guest')->group(function () {
        Route::get('/setup', [SetupController::class, 'create'])->name('setup.create');
        Route::post('/setup', [SetupController::class, 'store'])->name('setup.store');
    });

    // Pase de un solo uso que emite el login central. Va fuera de "guest" a
    // propósito: si alguien ya estaba con otra cuenta en esta panadería, el
    // pase tiene que poder cambiarla.
    Route::get('entrada/{token}', EntradaTokenController::class)->name('entrada.token');

    // Ruta pública. No es Route::redirect: su destino sería /login, fuera
    // de la panadería.
    Route::get('/', fn () => redirect()->route('login'));

    // Rutas que requieren autenticación
    Route::middleware('auth')->group(function () {
        Route::get('storage/{path}', LocalStorageController::class)
            ->where('path', '.*')
            ->name('local-storage.show');

        // Dashboard/Home
        Route::get('/home', [HomeController::class, 'index'])->name('home');
        Route::get('/dashboard', [HomeController::class, 'index'])->name('dashboard');

        // Rutas de Categorías
        Route::resource('categorias', CategoriaController::class);

        // Rutas de Productos
        Route::post('productos/{producto}/transferir-almacen', [ProductoController::class, 'transferirAlmacen'])->name('productos.transferirAlmacen');
        Route::resource('productos', ProductoController::class);

        // Rutas de Insumos
        Route::post('insumos/{insumo}/comprar', [InsumoController::class, 'comprar'])->name('insumos.comprar');
        Route::post('insumos/{insumo}/merma', [InsumoController::class, 'merma'])->name('insumos.merma');
        Route::post('insumos/{insumo}/mover-a-producto', [InsumoController::class, 'moverAProducto'])->name('insumos.moverAProducto');
        Route::resource('insumos', InsumoController::class);

        // Rutas de Producción. Una corrida no se edita: ya movió stock, así que
        // se anula y se vuelve a cargar.
        Route::resource('produccion', ProduccionController::class)
            ->only(['index', 'create', 'store', 'show', 'destroy'])
            ->parameters(['produccion' => 'produccion']);

        // Rutas de Almacenes
        Route::post('almacenes/{almacen}/asignar-cajero', [AlmacenController::class, 'asignarCajero'])->name('almacenes.asignarCajero');
        Route::delete('almacenes/{almacen}/cajero/{user}', [AlmacenController::class, 'desasignarCajero'])->name('almacenes.desasignarCajero');
        Route::post('almacenes/{almacen}/stock', [AlmacenController::class, 'distribuirStock'])->name('almacenes.distribuirStock');
        Route::post('almacenes/{almacen}/producto/{producto}/retornar', [AlmacenController::class, 'retornarBodega'])->name('almacenes.retornarBodega');
        Route::resource('almacenes', AlmacenController::class)->parameters(['almacenes' => 'almacen']);

        // Rutas de Ventas. La venta directa registra el monto vendido sin
        // detallar productos; va antes del resource para que "directa" no se
        // confunda con el {venta} de la ruta show.
        Route::get('ventas/directa', [VentaController::class, 'crearDirecta'])->name('ventas.directa');
        Route::post('ventas/directa', [VentaController::class, 'guardarDirecta'])->name('ventas.directa.store');
        Route::resource('ventas', VentaController::class);

        // Rutas de Cortes de Caja
        // La corrección de un corte ya cerrado va aparte del cierre normal:
        // distinto permiso, distinto formulario y deja rastro en observaciones.
        Route::get('cortes/{corte}/cierre/editar', [CorteCajaController::class, 'editarCierre'])->name('cortes.cierre.editar');
        Route::put('cortes/{corte}/cierre', [CorteCajaController::class, 'actualizarCierre'])->name('cortes.cierre.actualizar');
        Route::resource('cortes', CorteCajaController::class);

        // Rutas de RR.HH.
        Route::resource('cargos', CargoController::class)->except(['show']);
        Route::post('empleados/{empleado}/adelanto', [EmpleadoController::class, 'adelanto'])->name('empleados.adelanto');
        // Corregir o borrar un adelanto ya registrado. Van aparte del empleado
        // porque operan sobre el adelanto en sí, no sobre su ficha.
        Route::patch('adelantos/{adelanto}', [AdelantoController::class, 'update'])->name('adelantos.update');
        Route::delete('adelantos/{adelanto}', [AdelantoController::class, 'destroy'])->name('adelantos.destroy');
        // Reincorporar a un empleado dado de baja. La baja usa el destroy del
        // resource, que desactiva en vez de borrar.
        Route::patch('empleados/{empleado}/activar', [EmpleadoController::class, 'activar'])->name('empleados.activar');
        Route::resource('empleados', EmpleadoController::class);
        Route::get('asistencias/registrar', [AsistenciaController::class, 'registrar'])->name('asistencias.registrar');
        Route::resource('asistencias', AsistenciaController::class)->only(['index', 'store', 'edit', 'update']);
        // Horas extra cargadas a mano por el administrador sobre un empleado de la
        // planilla: él decide cuántas reconoce y cuánto paga por ellas.
        // Planilla de bono: pago extra con concepto y monto por trabajador.
        // Va antes del resource para que «bono» no se tome como {planilla}.
        Route::get('planillas/bono/create', [BonoController::class, 'create'])->name('planillas.bono.create');
        Route::post('planillas/bono', [BonoController::class, 'store'])->name('planillas.bono.store');
        Route::patch('planillas/{planilla}/detalle/{detalle}/horas-extra', [PlanillaController::class, 'horasExtra'])->name('planillas.horas-extra');
        Route::post('planillas/{planilla}/cerrar', [PlanillaController::class, 'cerrar'])->name('planillas.cerrar');
        Route::post('planillas/{planilla}/pagar', [PlanillaController::class, 'pagar'])->name('planillas.pagar');
        Route::get('planillas/{planilla}/pdf', [PlanillaController::class, 'descargarPdf'])->name('planillas.pdf');
        Route::resource('planillas', PlanillaController::class)->only(['index', 'create', 'store', 'show', 'destroy']);

        // Gestión de usuarios del sistema
        Route::resource('usuarios', UserController::class)
             ->parameters(['usuarios' => 'usuario'])
             ->except(['show']);

        // Resumen financiero consolidado
        Route::get('finanzas', [FinanzaController::class, 'index'])->name('finanzas.index');

        // Rutas de Gastos Fijos
        Route::resource('gastos-fijos', GastoFijoController::class)->except(['show']);

        // Gastos variables: ocasionales, sin frecuencia ni vencimiento
        Route::resource('gastos-variables', GastoVariableController::class)->except(['show']);
        Route::get('gastos-pagos', [GastoPagoController::class, 'index'])->name('gastos-pagos.index');
        Route::get('gastos-pagos/anual', [GastoPagoController::class, 'anual'])->name('gastos-pagos.anual');
        Route::post('gastos-pagos/generar', [GastoPagoController::class, 'generar'])->name('gastos-pagos.generar');
        Route::patch('gastos-pagos/{gastoPago}/pagar', [GastoPagoController::class, 'pagar'])->name('gastos-pagos.pagar');
        Route::patch('gastos-pagos/{gastoPago}/anular', [GastoPagoController::class, 'anularPago'])->name('gastos-pagos.anular');
        Route::patch('gastos-pagos/{gastoPago}/ajustar', [GastoPagoController::class, 'ajustar'])->name('gastos-pagos.ajustar');
        Route::delete('gastos-pagos/{gastoPago}', [GastoPagoController::class, 'destroy'])->name('gastos-pagos.destroy');
        Route::delete('gastos-pagos-mes', [GastoPagoController::class, 'borrarMes'])->name('gastos-pagos.borrar-mes');

        // Rutas de Reportes
        Route::prefix('reportes')->name('reportes.')->group(function () {
            Route::get('/', [ReporteController::class, 'index'])->name('index');
            Route::get('/ventas', [ReporteController::class, 'ventas'])->name('ventas');
            Route::get('/productos-mas-vendidos', [ReporteController::class, 'productosMasVendidos'])->name('productos-mas-vendidos');
            Route::get('/inventario', [ReporteController::class, 'inventario'])->name('inventario');
            Route::get('/cortes-caja', [ReporteController::class, 'cortesCaja'])->name('cortes-caja');
        });

        Route::prefix('sistema')->name('system.')->group(function () {
            // Descarga y actualización de la app de escritorio.
            Route::prefix('actualizaciones')->name('updates.')->group(function () {
                Route::get('/', [ActualizacionController::class, 'estado'])->name('estado');
                Route::post('comprobar', [ActualizacionController::class, 'comprobar'])->name('comprobar');
                Route::post('descargar', [ActualizacionController::class, 'descargar'])->name('descargar');
                Route::get('progreso', [ActualizacionController::class, 'progreso'])->name('progreso');
                Route::post('instalar', [ActualizacionController::class, 'instalar'])->name('instalar');
            });

            Route::view('/acerca-de', 'system.about')->name('about');
            Route::get('/respaldos', [BackupController::class, 'index'])->name('backups.index');
            Route::get('/respaldos/descargar', [BackupController::class, 'download'])->name('backups.download');
            Route::post('/respaldos/restaurar', [BackupController::class, 'restore'])->name('backups.restore');
        });
    });

    // Rutas de autenticación
    require __DIR__.'/auth.php';
});
