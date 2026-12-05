@extends('layouts.app')
@section('page-title', 'Asistencias')
@section('content')
<div class="row mb-3">
    <div class="col-12 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h4><i class="fas fa-calendar-check me-2"></i>Control de Asistencia</h4>
        <a href="{{ route('asistencias.registrar') }}" class="btn btn-primary">
            <i class="fas fa-plus me-2"></i>Registrar Asistencia
        </a>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif
@if($errors->any())
    <div class="alert alert-danger">{{ $errors->first() }}</div>
@endif

<div class="card">
    <div class="card-header"><i class="fas fa-filter me-2"></i>Filtros</div>
    <div class="card-body">
        <form method="GET" action="{{ route('asistencias.index') }}" class="row g-2 align-items-end">
            <div class="col-sm-3">
                <label class="form-label fw-bold">Desde</label>
                <input type="date" name="desde" class="form-control" value="{{ $desde }}">
            </div>
            <div class="col-sm-3">
                <label class="form-label fw-bold">Hasta</label>
                <input type="date" name="hasta" class="form-control" value="{{ $hasta }}">
            </div>
            <div class="col-sm-3">
                <label class="form-label fw-bold">Empleado</label>
                <select name="empleado_id" class="form-select">
                    <option value="">— Todos —</option>
                    @foreach($empleados as $emp)
                        <option value="{{ $emp->id }}" @selected($empleado_id == $emp->id)>{{ $emp->nombre_completo }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-primary">Buscar</button>
                <a href="{{ route('asistencias.index', array_filter(['empleado_id' => $empleado_id])) }}" class="btn btn-outline-secondary">Hoy</a>
                <a href="{{ route('asistencias.index', array_filter($semana + ['empleado_id' => $empleado_id])) }}"
                   class="btn btn-outline-secondary" title="Lunes a sábado de la semana actual">Esta semana</a>
            </div>
        </form>
    </div>
</div>

{{-- Resumen del rango: cuánto se lleva ganado cada uno. Sirve para
     controlar la semana antes de generar la planilla. --}}
@if($resumen->isNotEmpty())
<div class="card mt-3">
    <div class="card-header d-flex justify-content-between flex-wrap gap-2">
        <span>
            <i class="fas fa-coins me-2"></i>Resumen del
            {{ \Carbon\Carbon::parse($desde)->format('d/m/Y') }}
            @if($desde !== $hasta) al {{ \Carbon\Carbon::parse($hasta)->format('d/m/Y') }} @endif
        </span>
        <small class="text-muted">Referencial: la planilla de una semana completa paga el salario exacto.</small>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Empleado</th>
                        <th>Horario</th>
                        <th class="text-end">Días pagados</th>
                        <th class="text-center">Ausencias</th>
                        <th class="text-end">Horas</th>
                        <th class="text-end">Ganado en el rango</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($resumen as $r)
                    <tr>
                        <td class="fw-semibold">{{ $r['empleado']->nombre_completo }}</td>
                        <td class="small text-muted">
                            {{ $r['empleado']->tiene_horario ? $r['empleado']->horario_texto . ' (' . rtrim(rtrim(number_format($r['empleado']->jornada_horas, 2), '0'), '.') . ' h)' : 'Sin horario' }}
                        </td>
                        <td class="text-end">{{ rtrim(rtrim(number_format($r['dias'], 2), '0'), '.') ?: '0' }}</td>
                        <td class="text-center">
                            @if($r['ausentes'] > 0)
                                <span class="badge bg-danger">{{ $r['ausentes'] }}</span>
                            @else — @endif
                        </td>
                        <td class="text-end">{{ rtrim(rtrim(number_format($r['horas'], 2), '0'), '.') ?: '0' }} h</td>
                        <td class="text-end fw-bold text-success">Bs {{ number_format($r['total'], 2) }}</td>
                    </tr>
                    @endforeach
                </tbody>
                @if($resumen->count() > 1)
                <tfoot class="table-light fw-bold">
                    <tr>
                        <td colspan="5" class="text-end">TOTAL:</td>
                        <td class="text-end text-success">Bs {{ number_format($resumen->sum('total'), 2) }}</td>
                    </tr>
                </tfoot>
                @endif
            </table>
        </div>
    </div>
</div>
@endif

<div class="card mt-3">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Fecha</th>
                        <th>Empleado</th>
                        <th>Cargo</th>
                        <th>Horario</th>
                        <th>Estado</th>
                        <th>Entrada</th>
                        <th>Salida</th>
                        <th class="text-center">Atraso</th>
                        <th class="text-end">Horas</th>
                        <th class="text-end" title="Lo que gana por este día según las horas trabajadas">Paga del día</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($asistencias as $asis)
                    @php
                        $badges = ['presente'=>'success','ausente'=>'danger','tardanza'=>'warning text-dark','medio_dia'=>'info','feriado'=>'secondary','licencia'=>'primary'];
                        $labels = ['presente'=>'Presente','ausente'=>'Ausente','tardanza'=>'Tardanza','medio_dia'=>'Medio día','feriado'=>'Feriado','licencia'=>'Licencia'];
                    @endphp
                    <tr>
                        <td>{{ $asis->fecha->format('d/m/Y') }}</td>
                        <td><strong>{{ $asis->empleado->nombre_completo }}</strong></td>
                        <td><span class="badge bg-info">{{ $asis->empleado->cargo->nombre }}</span></td>
                        <td>
                            @if($asis->empleado->tiene_horario)
                                <small class="text-nowrap">{{ $asis->empleado->horario_texto }}</small>
                            @else
                                <small class="text-muted">—</small>
                            @endif
                        </td>
                        <td><span class="badge bg-{{ $badges[$asis->estado] ?? 'secondary' }}">{{ $labels[$asis->estado] ?? $asis->estado }}</span></td>
                        <td>{{ $asis->hora_entrada ? \Carbon\Carbon::parse($asis->hora_entrada)->format('H:i') : '—' }}</td>
                        <td>{{ $asis->hora_salida ? \Carbon\Carbon::parse($asis->hora_salida)->format('H:i') : '—' }}</td>
                        <td class="text-center">
                            @if($asis->minutos_tardanza > 0)
                                <span class="badge bg-warning text-dark">{{ $asis->minutos_tardanza }} min</span>
                            @elseif($asis->calculado_desde_horario && $asis->hora_entrada)
                                <span class="badge bg-success">A tiempo</span>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td class="text-end">
                            {{ $asis->horas_trabajadas !== null ? rtrim(rtrim(number_format($asis->horas_trabajadas, 2), '0'), '.') . ' h' : '—' }}
                        </td>
                        <td class="text-end fw-semibold {{ $asis->pago_dia > 0 ? 'text-success' : 'text-muted' }}">
                            @if($asis->es_domingo)
                                <span class="text-muted" title="El domingo no entra a la planilla">—</span>
                            @else
                                Bs {{ number_format($asis->pago_dia, 2) }}
                            @endif
                        </td>
                        <td>
                            <a href="{{ route('asistencias.edit', $asis) }}" class="btn btn-warning btn-sm">
                                <i class="fas fa-edit"></i>
                            </a>
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="11" class="text-center text-muted py-4">
                        No hay registros en estas fechas.
                        <a href="{{ route('asistencias.registrar', ['fecha' => $desde]) }}">Registrar ahora</a>
                    </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="p-3">{{ $asistencias->links() }}</div>
    </div>
</div>
@endsection
