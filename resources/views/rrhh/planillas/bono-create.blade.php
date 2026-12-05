@extends('layouts.app')
@section('page-title', 'Nuevo Bono')
@section('content')
<div class="row mb-3">
    <div class="col-12 d-flex justify-content-between align-items-center">
        <h4><i class="fas fa-gift me-2"></i>Nuevo Bono</h4>
        <a href="{{ route('planillas.index') }}" class="btn btn-secondary">
            <i class="fas fa-arrow-left me-2"></i>Volver
        </a>
    </div>
</div>

<div class="card" style="max-width:760px;">
    <div class="card-header"><i class="fas fa-gift me-2"></i>Datos del bono</div>
    <div class="card-body">

        <div class="alert alert-info py-2" style="font-size:.85rem;">
            <i class="fas fa-info-circle me-1"></i>
            El bono es un pago <strong>aparte del sueldo</strong>: no depende de la asistencia ni descuenta adelantos.
            Cuenta como gasto en Finanzas el día que lo marques como <strong>pagado</strong>.
        </div>

        @if(session('error'))
            <div class="alert alert-danger">{{ session('error') }}</div>
        @endif
        @if($errors->any())
            <div class="alert alert-danger">
                @foreach($errors->all() as $error)
                    <div>{{ $error }}</div>
                @endforeach
            </div>
        @endif

        <form action="{{ route('planillas.bono.store') }}" method="POST">
            @csrf
            <div class="row g-3 mb-3">
                <div class="col-md-8">
                    <label class="form-label fw-bold">Concepto <span class="text-danger">*</span></label>
                    <input type="text" name="descripcion" class="form-control" maxlength="255" required
                           value="{{ old('descripcion') }}" placeholder="Ej.: Aguinaldo 2026, premio por producción">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">Fecha <span class="text-danger">*</span></label>
                    <input type="date" name="fecha" class="form-control" required
                           value="{{ old('fecha', now()->format('Y-m-d')) }}">
                </div>
            </div>

            <div class="d-flex align-items-end gap-2 mb-2 flex-wrap">
                <div>
                    <label class="form-label fw-bold mb-1">Monto para los elegidos (Bs)</label>
                    <input type="number" id="montoGeneral" class="form-control" min="0" step="0.01"
                           style="max-width:11rem;" placeholder="0.00">
                </div>
                <button type="button" id="aplicarMonto" class="btn btn-outline-primary">
                    <i class="fas fa-arrow-down me-1"></i>Aplicar a los marcados
                </button>
                <div class="form-text ms-auto">Podés cambiar el monto de cada trabajador.</div>
            </div>

            @php
                $elegidos = collect(old('empleados', []))->map(fn ($id) => (int) $id);
                $montosOld = old('montos', []);
            @endphp

            <div class="table-responsive border rounded">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th style="width:2.5rem;">
                                <input type="checkbox" class="form-check-input" id="marcarTodos" title="Marcar todos">
                            </th>
                            <th>Trabajador</th>
                            <th>Cargo</th>
                            <th class="text-end" style="width:11rem;">Monto (Bs)</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($empleados as $empleado)
                        <tr>
                            <td>
                                <input type="checkbox" name="empleados[]" value="{{ $empleado->id }}"
                                       class="form-check-input marca-empleado" id="emp{{ $empleado->id }}"
                                       @checked($elegidos->contains($empleado->id))>
                            </td>
                            <td><label for="emp{{ $empleado->id }}" class="mb-0">{{ $empleado->nombre_completo }}</label></td>
                            <td class="text-muted small">{{ $empleado->cargo->nombre ?? '—' }}</td>
                            <td>
                                <input type="number" name="montos[{{ $empleado->id }}]"
                                       class="form-control form-control-sm text-end monto-empleado"
                                       data-empleado="{{ $empleado->id }}"
                                       min="0" step="0.01" value="{{ $montosOld[$empleado->id] ?? '' }}">
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="4" class="text-center text-muted py-3">No hay trabajadores activos.</td></tr>
                        @endforelse
                    </tbody>
                    <tfoot class="table-light">
                        <tr>
                            <td colspan="3" class="text-end fw-bold">Total del bono:</td>
                            <td class="text-end fw-bold text-success" id="totalBono">Bs 0.00</td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <div class="mt-3 d-flex justify-content-end">
                <button type="submit" class="btn btn-warning">
                    <i class="fas fa-save me-2"></i>Registrar Bono
                </button>
            </div>
        </form>
    </div>
</div>

@push('scripts')
<script>
(function () {
    const marcas = document.querySelectorAll('.marca-empleado');
    const montos = document.querySelectorAll('.monto-empleado');
    const total  = document.getElementById('totalBono');

    function montoDe(check) {
        return document.querySelector('.monto-empleado[data-empleado="' + check.value + '"]');
    }

    // Solo suman los trabajadores marcados: un monto escrito en una fila sin
    // marcar no se guarda, así que tampoco debe aparecer en el total.
    function recalcular() {
        let suma = 0;
        marcas.forEach(function (c) {
            if (c.checked) suma += parseFloat(montoDe(c).value) || 0;
        });
        total.textContent = 'Bs ' + suma.toFixed(2);
    }

    document.getElementById('aplicarMonto').addEventListener('click', function () {
        const valor = document.getElementById('montoGeneral').value;
        marcas.forEach(function (c) { if (c.checked) montoDe(c).value = valor; });
        recalcular();
    });

    document.getElementById('marcarTodos').addEventListener('change', function () {
        const marcar = this.checked;
        marcas.forEach(function (c) { c.checked = marcar; });
        recalcular();
    });

    // Escribir un monto en una fila la marca: es lo que el usuario quiso.
    montos.forEach(function (m) {
        m.addEventListener('input', function () {
            const check = document.getElementById('emp' + m.dataset.empleado);
            if ((parseFloat(m.value) || 0) > 0) check.checked = true;
            recalcular();
        });
    });

    marcas.forEach(function (c) { c.addEventListener('change', recalcular); });
    recalcular();
})();
</script>
@endpush
@endsection
