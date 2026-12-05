@extends('layouts.app')
@section('page-title', 'Bono #' . $planilla->id)
@section('content')
<div class="row mb-3">
    <div class="col-12 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h4>
            <i class="fas fa-gift me-2"></i>
            Bono #{{ $planilla->id }} — {{ $planilla->observaciones }}
        </h4>
        <div class="d-flex gap-2 flex-wrap">
            @if($planilla->estado === 'cerrada')
            {{-- La fecha de pago decide en qué mes pesa el bono en Finanzas. --}}
            <form action="{{ route('planillas.pagar', $planilla) }}" method="POST"
                  onsubmit="return confirm('¿Marcar el bono como PAGADO?')">
                @csrf
                <div class="input-group">
                    <span class="input-group-text" title="Día en que salió la plata">
                        <i class="fas fa-calendar-day"></i>
                    </span>
                    <input type="date" name="fecha_pago"
                           class="form-control @error('fecha_pago') is-invalid @enderror"
                           style="max-width:10.5rem;"
                           value="{{ old('fecha_pago', $planilla->fecha_pago_sugerida->format('Y-m-d')) }}"
                           max="{{ now()->format('Y-m-d') }}" required>
                    <button class="btn btn-success">
                        <i class="fas fa-money-bill-wave me-1"></i>Marcar Pagado
                    </button>
                    @error('fecha_pago')
                        <div class="invalid-feedback d-block">{{ $message }}</div>
                    @enderror
                </div>
            </form>
            @endif
            <a href="{{ route('planillas.pdf', $planilla) }}" class="btn btn-danger" target="_blank">
                <i class="fas fa-file-pdf me-1"></i>Descargar PDF
            </a>

            @php
                // Comillas simples a propósito: el \n queda literal y confirm()
                // lo interpreta como salto de línea.
                $avisoBorrado = ($planilla->estado === 'pagada'
                        ? 'ATENCIÓN: este bono figura como PAGADO.\n\n' : '')
                    . 'Vas a eliminar el bono #' . $planilla->id
                    . ' de ' . $planilla->detalles->count() . ' trabajador(es).\n\n'
                    . 'Esta acción no se puede deshacer. ¿Continuar?';
            @endphp

            <form action="{{ route('planillas.destroy', $planilla) }}" method="POST"
                  onsubmit="return confirm('{{ $avisoBorrado }}')">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-outline-danger">
                    <i class="fas fa-trash me-1"></i>Eliminar Bono
                </button>
            </form>

            <a href="{{ route('planillas.index') }}" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left me-1"></i>Volver
            </a>
        </div>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif
@if(session('error'))
    <div class="alert alert-danger">{{ session('error') }}</div>
@endif

<div class="row g-3 mb-3">
    <div class="col-sm-3">
        <div class="card text-center border-warning">
            <div class="card-body py-2">
                <div class="text-muted small">Tipo</div>
                <div class="fw-bold"><i class="fas fa-gift me-1 text-warning"></i>Bono</div>
                <div class="text-muted" style="font-size:.7rem;">Pago aparte del sueldo</div>
            </div>
        </div>
    </div>
    <div class="col-sm-3">
        <div class="card text-center">
            <div class="card-body py-2">
                <div class="text-muted small">Fecha del bono</div>
                <div class="fw-bold fs-5">{{ $planilla->periodo_inicio->format('d/m/Y') }}</div>
            </div>
        </div>
    </div>
    <div class="col-sm-3">
        <div class="card text-center">
            <div class="card-body py-2">
                <div class="text-muted small">Estado</div>
                @if($planilla->estado === 'pagada')
                    <span class="badge bg-success fs-6">Pagado</span>
                    @if($planilla->fecha_pago)
                        <div class="text-muted mt-1" style="font-size:.72rem;">
                            Pagado el {{ $planilla->fecha_pago->format('d/m/Y') }}
                            &middot; cuenta en {{ ucfirst($planilla->fecha_pago->translatedFormat('F')) }}
                        </div>
                    @endif
                @else
                    <span class="badge bg-secondary fs-6">Por pagar</span>
                @endif
            </div>
        </div>
    </div>
    <div class="col-sm-3">
        <div class="card text-center border-success">
            <div class="card-body py-2">
                <div class="text-muted small">Total del bono</div>
                <div class="fw-bold fs-5 text-success">Bs {{ number_format($planilla->total_general, 2) }}</div>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header"><i class="fas fa-users me-2"></i>Trabajadores</div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Trabajador</th>
                        <th>Cargo</th>
                        <th class="text-end">Monto</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($planilla->detalles as $det)
                    <tr>
                        <td>
                            <a href="{{ route('empleados.show', $det->empleado_id) }}" class="text-decoration-none fw-bold">
                                {{ $det->empleado->nombre_completo }}
                            </a>
                        </td>
                        <td><span class="badge bg-info">{{ $det->empleado->cargo->nombre ?? '—' }}</span></td>
                        <td class="text-end fw-bold text-success">Bs {{ number_format($det->total_neto, 2) }}</td>
                    </tr>
                    @endforeach
                </tbody>
                <tfoot class="table-light fw-bold">
                    <tr>
                        <td colspan="2" class="text-end">TOTAL ({{ $planilla->detalles->count() }} trabajador(es)):</td>
                        <td class="text-end text-success fs-5">Bs {{ number_format($planilla->total_general, 2) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</div>
@endsection
