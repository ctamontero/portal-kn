{{-- 2.46 · Ficha → selección y perfil de estilo de trabajo (modelo DISC). Solo quien tiene employees.work_profile. --}}
@php
    $profiles = $employee->workProfiles()->with(['assessment.version.test', 'verifier', 'notes.user', 'recorder'])->get();
    $L = \App\Domain\Recruitment\Profile::DEFAULT_LABELS;
    $ideal = $employee->jobPosition?->idealStyle();   // 2.47
@endphp
<div class="card">
    <h2>Selección y estilo de trabajo</h2>
    @forelse ($profiles as $p)
        @php($labels = ($p->detail['labels'] ?? []) + $L)
        @php($desc = $p->detail['descriptions'][$p->verified_style ?? $p->primary_style] ?? null)
        <div style="border-top:1px solid var(--line);padding:10px 0" id="perfil{{ $p->id }}">
            <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap">
                <div><b>{{ $p->label }}</b>
                    <span class="badge {{ $p->verification === 'pending' ? 'warn' : 'ok' }}">{{ \App\Models\WorkProfile::VERIFICATION[$p->verification] }}</span>
                    @if ($p->verification === 'adjusted')<span class="small"> · en el trabajo se observa: <b>{{ $labels[$p->verified_style] ?? $p->verified_style }}</b></span>@endif
                </div>
                @if ($ideal)@include('people.positions._fit', ['fit' => \App\Domain\People\JobPositions::fit($ideal, $p->scores)])@endif
                <span class="muted small">{{ $p->source === 'seleccion' ? 'Selección' : 'Seguimiento' }} · {{ $p->created_at->format('d/m/Y') }}{{ $p->recorder ? ' · '.$p->recorder->name : '' }}</span>
            </div>
            @foreach (\App\Domain\Recruitment\Profile::STYLES as $k)
                <div class="small" style="display:grid;grid-template-columns:190px 1fr 40px;gap:8px;align-items:center;margin:3px 0">
                    <span>{{ $labels[$k] }}</span><div style="height:9px;background:var(--soft);border-radius:6px;overflow:hidden"><span style="display:block;height:100%;width:{{ $p->scores[$k] ?? 0 }}%;background:var(--blue)"></span></div><span>{{ $p->scores[$k] ?? 0 }}%</span></div>
            @endforeach
            @if ($desc)
                <ul class="small" style="margin:6px 0 0;padding-left:18px">
                    <li>{{ $desc['summary'] }}</li><li><b>Fortalezas:</b> {{ $desc['strengths'] }}</li><li><b>A vigilar:</b> {{ $desc['watch'] }}</li><li><b>Cómo acompañarlo:</b> {{ $desc['manage'] }}</li>
                </ul>
            @endif
            <p class="small muted" style="margin:6px 0">
                @if (! empty($p->detail['evaluation']['total']))Evaluación {{ $p->detail['evaluation']['total'] }} pts ({{ $p->detail['evaluation']['version'] ?? '' }})@endif
                @if (! empty($p->detail['interview']['score'])) · entrevista {{ $p->detail['interview']['score'] }}/100 · {{ $p->detail['interview']['decision_label'] ?? '' }}@endif
                @if ($p->assessment && auth()->user()->hasPermission('recruitment.manage')) · <a href="{{ route('recruitment.show', $p->assessment) }}">ver evaluación</a> · <a href="{{ route('recruitment.interview', $p->assessment) }}">ver entrevista</a>@endif
                · Orientación de estilo, no es un diagnóstico.</p>
            @if ($p->verified_at)
                <p class="small" style="margin:4px 0">Verificado el {{ $p->verified_at->format('d/m/Y') }}{{ $p->verifier ? ' por '.$p->verifier->name : '' }}: {{ $p->verification_notes }}</p>
            @else
                <details class="small"><summary>Verificar el perfil (recomendado a los 90 días)</summary>
                    <form method="post" action="{{ route('people.employees.profile.verify', [$employee, $p]) }}" style="margin-top:6px">@csrf
                        <label class="check"><input type="radio" name="verification" value="confirmed" checked> Se confirma en el trabajo</label>
                        <label class="check"><input type="radio" name="verification" value="adjusted"> Se ajusta: en el trabajo se observa</label>
                        <select name="verified_style"><option value="">—</option>@foreach (\App\Domain\Recruitment\Profile::STYLES as $k)<option value="{{ $k }}">{{ $labels[$k] }}</option>@endforeach</select>
                        <textarea name="verification_notes" rows="2" maxlength="3000" required placeholder="Hechos del trabajo en que se basa" style="width:100%;margin-top:6px"></textarea>
                        <button class="btn sm" type="submit">Guardar verificación</button></form>
                </details>
            @endif
            <details class="small" style="margin-top:6px"><summary>Seguimiento ({{ $p->notes->count() }})</summary>
                @foreach ($p->notes as $n)
                    <div style="border-left:3px solid var(--line);padding:2px 8px;margin:6px 0">{{ $n->created_at->format('d/m/Y') }} · {{ $n->user?->name }}
                        @if ($n->observed_style) · se observa {{ $labels[$n->observed_style] }}@endif<br>{{ $n->body }}</div>
                @endforeach
                <form method="post" action="{{ route('people.employees.profile.note', [$employee, $p]) }}" style="margin-top:6px">@csrf
                    <textarea name="body" rows="2" maxlength="3000" required placeholder="Observación de seguimiento (hechos)" style="width:100%"></textarea>
                    <select name="observed_style"><option value="">Estilo observado (opcional)</option>@foreach (\App\Domain\Recruitment\Profile::STYLES as $k)<option value="{{ $k }}">{{ $labels[$k] }}</option>@endforeach</select>
                    <button class="btn ghost sm" type="submit">Anotar</button></form>
            </details>
        </div>
    @empty
        <p class="muted small" style="margin:0">Sin evaluación de selección enlazada. Se enlaza desde Selección de personal → la evaluación del candidato, después de cerrar su entrevista.</p>
    @endforelse
</div>
