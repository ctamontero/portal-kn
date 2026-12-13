@extends('layouts.app')
@section('title', 'Comprobantes de pago')
@section('content')
@php($d = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d/m/Y') : '—')
<div class="head"><div><h1>Comprobantes de pago</h1>
    <p class="muted">Volantes de todos los empleados: los nuevos vienen en vivo de la nómina (SICF) y los anteriores, del portal anterior. Cada consulta queda en la auditoría.</p></div>
    <a class="btn ghost" href="{{ route('people.employees.index') }}">Empleados</a>
</div>
@if ($sicfMessage)<div class="alert warn">{{ $sicfMessage }}</div>@endif

<form class="card" method="get" action="{{ route('people.payslips.batch') }}" target="_blank" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap">
    <div style="flex:1;min-width:260px"><label>Imprimir los comprobantes de todos de un período</label>
        <select name="periodo" required>
            @forelse ($periods as $pr)
                <option value="{{ $pr['key'] }}">{{ $pr['label'] }} · {{ $pr['source'] }} · {{ $pr['count'] }} empleado(s)</option>
            @empty
                <option value="">No hay comprobantes publicados</option>
            @endforelse
        </select></div>
    <input type="hidden" name="estado" value="{{ $status }}">
    <button class="btn" type="submit" @disabled(! $periods)>🖨 Ver e imprimir todos</button>
</form>

{{-- 2.39 · envío masivo por correo --}}
<form class="card" method="post" action="{{ route('people.payslips.send-batch') }}" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap"
      onsubmit="return confirm('¿Enviar por correo el comprobante de este período a cada empleado que lo tenga?')">
    @csrf
    <div style="flex:1;min-width:260px"><label>Enviar por correo los comprobantes de todos de un período</label>
        <select name="periodo" required>
            @forelse ($periods as $pr)
                <option value="{{ $pr['key'] }}">{{ $pr['label'] }} · {{ $pr['source'] }} · {{ $pr['count'] }} empleado(s)</option>
            @empty
                <option value="">No hay comprobantes publicados</option>
            @endforelse
        </select>
        @unless ($mailReady)<div class="muted small">Configure primero el servidor en <a href="{{ route('integrations.mail') }}">Configuraciones → Correo electrónico</a>.</div>@endunless</div>
    <input type="hidden" name="estado" value="{{ $status }}">
    <button class="btn" type="submit" @disabled(! $periods || ! $mailReady)>✉ Enviar a todos por correo</button>
</form>

@if ($batches->isNotEmpty())
    <div class="card">
        <h2 style="margin-top:0">Envíos por correo</h2>
        <table class="small">
            <tr><th>Concepto</th><th>Fecha</th><th style="text-align:right">Enviados</th><th style="text-align:right">En cola</th><th style="text-align:right">Fallidos</th><th style="text-align:right">Sin correo</th></tr>
            @foreach ($batches as $b)
                <tr><td>{{ $b->concept }}</td><td>{{ \Illuminate\Support\Carbon::parse($b->created_at)->format('d/m/Y h:i A') }}</td>
                    <td style="text-align:right">{{ (int) $b->sent }} / {{ (int) $b->total }}</td><td style="text-align:right">{{ (int) $b->pending }}</td>
                    <td style="text-align:right">{{ (int) $b->failed }}</td><td style="text-align:right">{{ (int) $b->skipped }}</td></tr>
            @endforeach
        </table>
        @if ($batches->sum(fn ($b) => (int) $b->pending) > 0)<p class="muted small">Se están enviando; recargue la página para ver el avance.</p>@endif
        @if ($failed->isNotEmpty())
            <details style="margin-top:8px"><summary class="small"><b>{{ $failed->count() }} sin enviar</b> (vea el motivo y reenvíelos desde el empleado)</summary>
                <ul class="small" style="margin:6px 0 0;padding-left:18px">
                    @foreach ($failed as $f)
                        <li><a href="{{ route('people.payslips.employee', $f->employee_id) }}">{{ $f->employee?->fullName() }}</a> · {{ $f->concept }} — {{ $f->error }}</li>
                    @endforeach
                </ul></details>
        @endif
    </div>
@endif

<form method="get" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:12px 0">
    <input type="search" name="q" value="{{ $q }}" placeholder="Buscar empleado por nombre o código" style="flex:1;min-width:200px" maxlength="80">
    <select name="estado"><option value="active" @selected($status === 'active')>Activos</option><option value="todos" @selected($status === 'todos')>Todos (incluye desvinculados)</option></select>
    <button class="btn sm" type="submit">Filtrar</button>
</form>

<div class="card" style="padding:0"><table>
    <tr><th>Empleado</th><th>Puesto</th><th>Correo</th><th>Nómina</th><th style="text-align:right">Comprobantes</th><th>Último</th><th style="text-align:right">Neto</th><th></th></tr>
    @forelse ($rows as $r)
        @php($e = $r['employee'])
        <tr>
            <td><b>{{ $e->fullName() }}</b><div class="muted small mono">{{ $e->code }}</div></td>
            <td>{{ $e->position_title ?: '—' }}</td>
            <td class="small">{!! $r['email'] ? e(\App\Domain\SelfService\PayslipMailer::shownEmail($r['email'])) : '<span class="muted">sin correo</span>' !!}</td>
            <td>@if ($r['linked'])<span class="badge ok">Enlazado</span>@else<span class="badge off">{{ $r['message'] ?? 'Sin enlazar' }}</span>@endif</td>
            <td style="text-align:right">{{ $r['count'] }}</td>
            <td>{{ $r['last'] ? (\App\Http\Controllers\People\EmployeePayslipController::periodLabel($r['last']) ?: $d($r['last']['pay_date'] ?? null)) : '—' }}</td>
            <td class="mono" style="text-align:right">{{ $r['last'] && $r['last']['net'] !== null ? number_format((float) $r['last']['net'], 2) : '—' }}</td>
            <td><a class="btn ghost sm" href="{{ route('people.payslips.employee', $e) }}">Ver</a></td>
        </tr>
    @empty
        <tr><td colspan="8" class="muted">No hay empleados.</td></tr>
    @endforelse
</table></div>
@endsection
