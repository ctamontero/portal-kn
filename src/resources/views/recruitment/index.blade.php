@extends('layouts.app')
@section('title', 'Selección de personal')
@section('content')
<div class="head"><div><h1>Selección de personal</h1>
    <p class="muted">Evaluaciones de candidatos: cada enlace es único, con preguntas y opciones en orden aleatorio, y el tiempo empieza cuando el candidato pulsa «Estoy listo».</p></div>
    @if (auth()->user()->hasPermission('recruitment.bank'))<a class="btn ghost" href="{{ route('recruitment.bank') }}">📚 Banco de preguntas</a>@endif
</div>

<form class="card" method="post" action="{{ route('recruitment.store') }}">
    @csrf
    <h2 style="margin-top:0">Nuevo enlace de evaluación</h2>
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(220px,1fr))">
        <div class="field"><label>Nombre del candidato</label><input name="name" value="{{ old('name') }}" maxlength="160" required placeholder="Nombre completo"></div>
        <div class="field"><label>Código (opcional)</label><input name="code" value="{{ old('code') }}" maxlength="6" inputmode="numeric" pattern="\d{6}" placeholder="6 dígitos; si no, se asigna"></div>
        <div class="field"><label>Puesto al que aplica</label><input name="position" value="{{ old('position') }}" maxlength="120" placeholder="Técnico instalador"></div>
        <div class="field"><label>Teléfono (opcional)</label><input name="phone" value="{{ old('phone') }}" maxlength="40"></div>
        <div class="field"><label>Correo (opcional)</label><input name="email" type="email" value="{{ old('email') }}" maxlength="190"></div>
        <div class="field"><label>Evaluación</label><select name="test_version_id" required>
            @foreach ($versions as $v)<option value="{{ $v->id }}" @selected(old('test_version_id') == $v->id)>{{ $v->test->name }} · v{{ $v->version }}</option>@endforeach
        </select></div>
    </div>
    <button class="btn" type="submit" @disabled($versions->isEmpty())>Crear enlace</button>
    @if ($versions->isEmpty())<span class="muted small"> No hay evaluaciones publicadas: impórtela en el Banco de preguntas.</span>@endif
</form>

@if (session('created') && ($new = $list->firstWhere('id', session('created')) ?? \App\Models\Recruitment\Assessment::find(session('created'))))
    @php($link = \App\Http\Controllers\Recruitment\RecruitmentController::linkFor($new))
    <div class="card" style="border-left:4px solid var(--ok)">
        <b>Enlace para enviar a {{ $new->candidate->name }}</b> · código {{ $new->candidate->code }}
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">
            <input readonly value="{{ $link }}" style="flex:1;min-width:280px" onclick="this.select()" id="newlink">
            <button class="btn" type="button" onclick="navigator.clipboard.writeText(document.getElementById('newlink').value);this.textContent='✓ Copiado'">Copiar enlace</button>
            <a class="btn ghost" target="_blank" rel="noopener" href="https://wa.me/{{ preg_replace('/\D/', '', (string) $new->candidate->phone) }}?text={{ rawurlencode('Hola '.$new->candidate->name.'. Este es el enlace de su evaluación para Kamsys Network: '.$link.' Tiene '.$new->time_limit_minutes.' minutos desde que pulse «Estoy listo».') }}">WhatsApp</a>
        </div>
        @if ($new->relay_state === null)
            <p class="muted small" style="margin-bottom:0">Este enlace abre la página del portal: funciona en la oficina y en la red interna. Para enviarlo por internet, active la página pública en Configuraciones → Evaluación pública.</p>
        @endif
    </div>
@endif

<form class="card" method="get" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
    <div class="field" style="flex:1;min-width:220px;margin:0"><label>Buscar</label><input name="q" value="{{ $q }}" placeholder="Candidato, código o puesto"></div>
    <div class="field" style="margin:0"><label>Estado</label><select name="estado"><option value="">Todos</option>
        @foreach (\App\Models\Recruitment\Assessment::STATUSES as $k => $label)<option value="{{ $k }}" @selected($status === $k)>{{ $label }}</option>@endforeach
    </select></div>
    <button class="btn ghost" type="submit">Filtrar</button>
</form>

<div class="card" style="padding:0;overflow:auto">
    <table>
        <tr><th>Candidato</th><th>Evaluación</th><th>Estado</th><th>Fecha</th><th style="text-align:right">Puntuación</th><th>Resultado</th><th></th></tr>
        @forelse ($list as $a)
            <tr>
                <td><b>{{ $a->candidate->name }}</b><div class="muted small">{{ $a->candidate->code }}{{ $a->candidate->position ? ' · '.$a->candidate->position : '' }}</div></td>
                <td class="small">{{ $a->version->test->name }}<div class="muted">v{{ $a->version->version }}</div></td>
                <td><span class="badge {{ $a->isFinished() ? 'ok' : ($a->status === 'cancelled' ? 'off' : 'warn') }}">{{ $a->statusLabel() }}</span></td>
                <td class="small">{{ ($a->submitted_at ?? $a->started_at ?? $a->created_at)->format('d/m/Y h:i A') }}</td>
                <td style="text-align:right">{!! $a->total !== null ? '<b>'.e(rtrim(rtrim(number_format($a->total, 2), '0'), '.')).'</b>' : '—' !!}</td>
                <td class="small" style="max-width:280px">{{ $a->result['band'] ?? '' }}</td>
                <td style="white-space:nowrap">
                    @if ($a->isFinished())<a class="btn ghost sm" href="{{ route('recruitment.show', $a) }}">Ver / imprimir</a>@endif
                    @if ($a->isOpen())
                        @php($l = \App\Http\Controllers\Recruitment\RecruitmentController::linkFor($a))
                        <button class="btn ghost sm" type="button" onclick="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from($l) }});this.textContent='✓ Copiado'">Copiar enlace</button>
                        <form method="post" action="{{ route('recruitment.cancel', $a) }}" style="display:inline" onsubmit="return confirm('¿Anular esta evaluación? El enlace dejará de funcionar.')">@csrf
                            <button class="btn ghost sm" type="submit">Anular</button></form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="7" class="muted">Todavía no hay evaluaciones.</td></tr>
        @endforelse
    </table>
</div>
{{ $list->links() }}
@endsection
