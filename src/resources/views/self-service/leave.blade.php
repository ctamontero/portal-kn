@extends('layouts.app')
@section('title', 'Mis permisos y vacaciones')
@section('content')
<div class="head"><div><h1>Mis permisos y vacaciones</h1><p class="muted">Las aprueba un encargado o la gerencia. Le llega un aviso cuando se decide.</p></div></div>
@if (! $employee)
    <div class="alert warn">Su usuario no está enlazado con una ficha de empleado; pídale a la oficina que lo enlace.</div>
@else
    @if (($answer ?? null) && $answer->letterKind())
        @php($kindA = $answer->letterKind())
        <div class="card" id="respuesta" style="border-left:4px solid {{ $kindA === 'denegacion' ? 'var(--bad, #c0392b)' : 'var(--ok, #1e8e3e)' }}">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap">
                <div>
                    <h2 style="margin-bottom:4px">{{ \App\Domain\SelfService\LeaveLetters::TITLES[$kindA] }}</h2>
                    <p class="muted small" style="margin:0">Respuesta de la gerencia a su solicitud núm. {{ $answer->id }} · {{ $answer->decided_at->format('d/m/Y H:i') }}</p>
                </div>
                <a class="btn" href="{{ route('account.leave.letter', [$answer, 'respuesta']) }}" target="_blank">Abrir carta en PDF</a>
            </div>
            <div class="letter-text" style="margin-top:12px;line-height:1.55">{!! app(\App\Domain\SelfService\LeaveLetters::class)->html($answer, $kindA) !!}</div>
            <p class="muted small" style="margin-bottom:0">Atentamente, <b>Gerencia de Recursos Humanos</b> · Soluciones Liven. Las cartas anteriores están en la tabla de abajo.</p>
        </div>
    @endif
    <div class="grid g2">
        <div class="card">
            <h2>Vacaciones</h2>
            @if ($balance['eligible'])
                <div class="grid g4" style="grid-template-columns:repeat(3,1fr)">
                    <div class="stat"><b>{{ $balance['entitled'] }}</b><span>días ganados</span></div>
                    <div class="stat"><b>{{ $balance['used'] }}</b><span>usados</span></div>
                    <div class="stat"><b style="color:var(--ok)">{{ $balance['available'] }}</b><span>disponibles</span></div>
                </div>
                <p class="muted small" style="margin-bottom:0">Por el {{ $balance['years'] }}.º año trabajado (del {{ \Illuminate\Support\Carbon::parse($balance['earned_from'])->format('d/m/Y') }} al {{ \Illuminate\Support\Carbon::parse($balance['earned_to'])->format('d/m/Y') }}); se disfrutan del {{ \Illuminate\Support\Carbon::parse($balance['period_start'])->format('d/m/Y') }} al {{ \Illuminate\Support\Carbon::parse($balance['period_end'])->format('d/m/Y') }}.@if ($balance['pending']) Pendientes de aprobar: {{ $balance['pending'] }} día(s).@endif</p>
            @else
                <p class="muted" style="margin:0">{{ $balance['message'] }}</p>
            @endif
        </div>
        <div class="card">
            <h2>Nueva solicitud</h2>
            <form method="post" action="{{ route('account.leave.store') }}">
                @csrf
                <div class="field"><label for="type">Tipo</label>
                    <select id="type" name="type" required>@foreach (\App\Models\LeaveRequest::TYPES as $k => $v)<option value="{{ $k }}" @selected(old('type') === $k)>{{ $v }}</option>@endforeach</select></div>
                <div class="grid" style="grid-template-columns:1fr 1fr;gap:10px">
                    <div class="field"><label for="start_date">Desde</label><input type="date" id="start_date" name="start_date" value="{{ old('start_date') }}" required></div>
                    <div class="field" id="end-field"><label for="end_date">Hasta</label><input type="date" id="end_date" name="end_date" value="{{ old('end_date') }}"></div>
                </div>
                <div class="field"><label for="reason">Motivo</label><textarea id="reason" name="reason" rows="3" required minlength="5" maxlength="1000">{{ old('reason') }}</textarea></div>
                <p class="muted small" id="vac-help">En <b>vacaciones</b> solo elija la fecha de inicio: los días se calculan solos según su tiempo en la empresa @if ($balance['eligible'] ?? false) ({{ max(0, $balance['available'] - $balance['pending']) }} días laborables disponibles)@endif.</p>
                <p class="muted small" id="other-help">Se cuentan sus días laborables (sin feriados). Si deja «Hasta» vacío, es un solo día.</p>
                <script>
                (function () {
                  var t = document.getElementById('type'), e = document.getElementById('end-field'), v = document.getElementById('vac-help'), o = document.getElementById('other-help');
                  function sync() { var vac = t.value === 'vacaciones'; e.style.display = vac ? 'none' : ''; v.style.display = vac ? '' : 'none'; o.style.display = vac ? 'none' : ''; if (vac) document.getElementById('end_date').value = ''; }
                  t.addEventListener('change', sync); sync();
                })();
                </script>
                <button class="btn" type="submit">Enviar solicitud</button>
            </form>
        </div>
    </div>
    <div class="card" style="padding:0">
        <table>
            <tr><th>Tipo</th><th>Fechas</th><th>Días</th><th>Estado</th><th>Respuesta</th><th></th></tr>
            @forelse ($requests as $r)
                <tr>
                    <td>{{ $r->typeLabel() }}<div class="muted small">{{ \Illuminate\Support\Str::limit($r->reason, 60) }}</div></td>
                    <td>{{ $r->start_date->format('d/m/Y') }}@if (! $r->start_date->eq($r->end_date)) – {{ $r->end_date->format('d/m/Y') }}@endif</td>
                    <td>{{ $r->days }}</td>
                    <td><span class="badge {{ $r->badge() }}">{{ $r->statusLabel() }}</span></td>
                    <td class="small">@if ($r->decided_at){{ $r->decider?->label() }} · {{ $r->decided_at->format('d/m H:i') }}@if ($r->decision_note)<div class="muted">{{ $r->decision_note }}</div>@endif @else <span class="muted">—</span>@endif</td>
                    <td style="white-space:nowrap">@if ($r->type === 'vacaciones')<a class="btn ghost sm" href="{{ route('account.leave.letter', [$r, 'solicitud']) }}" target="_blank">Solicitud PDF</a>
                        @if ($r->letterKind()) <a class="btn ghost sm" href="{{ route('account.leave.letter', [$r, 'respuesta']) }}" target="_blank">{{ \App\Domain\SelfService\LeaveLetters::TITLES[$r->letterKind()] }}</a>@endif @endif
                        @if ($r->isPending())<form method="post" action="{{ route('account.leave.cancel', $r) }}" onsubmit="return confirm('¿Cancelar esta solicitud?')" style="display:inline">@csrf @method('put')<button class="btn ghost sm" type="submit">Cancelar</button></form>@endif</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">Aún no ha hecho solicitudes.</td></tr>
            @endforelse
        </table>
    </div>
@endif
@endsection
