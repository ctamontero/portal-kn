{{-- 2.50 · Perfil de reclutamiento del puesto. Las notas internas solo las ve quien contrata (Recursos humanos, Gerente). --}}
@php($ad = $rec['ad'] ?? [])
<div class="card pp" id="reclutamiento">
    <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:start">
        <div><h2 style="margin:0">Reclutamiento{{ ! empty($rec['title']) ? ' · '.$rec['title'] : '' }}</h2>
            <div class="muted small">Descripción y perfil para solicitar y contratar personal en este puesto.</div></div>
        <div class="noprint" style="display:flex;gap:6px;flex-wrap:wrap">
            <a class="btn" href="{{ route('people.positions.ad', $position) }}">📣 Anuncio de la vacante</a>
            @can('positions.manage')<a class="btn ghost" href="{{ route('people.positions.recruitment.download', $position) }}">⬇ Descargar JSON</a>@endcan
        </div>
    </div>

    @if ($pending)
        <div class="alert warn small noprint" style="margin-top:10px">Antes de publicar el anuncio, complete: <b>{{ implode(' · ', $pending) }}</b>.</div>
    @endif

    @if (! empty($rec['summary']))
        <h3>Descripción del puesto</h3>
        <table class="small">@foreach ($rec['summary'] as $r)<tr><th style="width:26%">{{ $r['label'] }}</th><td>{{ $r['value'] }}</td></tr>@endforeach</table>
    @endif

    @if (! empty($rec['candidate']))
        <h3>Perfil del candidato</h3>
        <table class="small"><tr><th style="width:20%">Aspecto</th><th>Requisito</th><th>Deseable</th></tr>
            @foreach ($rec['candidate'] as $r)<tr><td><b>{{ $r['aspect'] }}</b></td><td>{{ $r['required'] ?: '—' }}</td><td>{{ $r['desirable'] ?: '—' }}</td></tr>@endforeach
        </table>
    @endif

    @if (! empty($rec['benefits']))
        <h3>Lo que ofrecemos</h3>
        <table class="small"><tr><th style="width:30%">Beneficio</th><th>Qué incluye</th></tr>
            @foreach ($rec['benefits'] as $r)<tr><td><b>{{ $r['name'] }}</b></td><td>{{ $r['detail'] }}</td></tr>@endforeach
        </table>
    @endif

    @if (! empty($rec['conditions']))
        <h3>Condiciones</h3>
        <table class="small"><tr><th style="width:24%">Condición</th><th>Detalle</th></tr>
            @foreach ($rec['conditions'] as $r)<tr><td><b>{{ $r['name'] }}</b></td><td>{{ $r['detail'] }}</td></tr>@endforeach
        </table>
    @endif

    @if (! empty($rec['process']))
        <h3>Proceso de selección</h3>
        <table class="small"><tr><th style="width:20%">Paso</th><th>Qué se hace</th><th style="width:18%">Quién</th><th style="width:20%">Qué se busca</th></tr>
            @foreach ($rec['process'] as $r)<tr><td><b>{{ $r['step'] }}</b></td><td>{{ $r['what'] }}</td><td>{{ $r['who'] }}</td><td>{{ $r['looks_for'] }}</td></tr>@endforeach
        </table>
    @endif

    @if (! empty($rec['course']['rules']))
        <h3>Reglas del curso práctico inicial</h3>
        @if (! empty($rec['course']['intro']))<p class="small" style="margin:0 0 4px">{{ $rec['course']['intro'] }}</p>@endif
        <ol class="small" style="margin:0;padding-left:20px">@foreach ($rec['course']['rules'] as $r)<li><b>{{ $r['title'] }}</b>{{ $r['detail'] !== '' ? ' '.$r['detail'] : '' }}</li>@endforeach</ol>
    @endif

    @if (! empty($rec['path']))
        <h3>Del ingreso a fijo</h3>
        <table class="small"><tr><th style="width:24%">Etapa</th><th style="width:18%">Relación</th><th>Qué aprende y hace</th></tr>
            @foreach ($rec['path'] as $r)<tr><td><b>{{ $r['stage'] }}</b></td><td>{{ $r['relation'] }}</td><td>{{ $r['does'] }}</td></tr>@endforeach
        </table>
    @endif

    @if (! empty($rec['interview_questions']))
        <h3>Preguntas sugeridas para la entrevista</h3>
        <ol class="small" style="margin:0;padding-left:20px">@foreach ($rec['interview_questions'] as $q)<li>{{ $q }}</li>@endforeach</ol>
    @endif

    @if ($internal && ! empty($rec['internal_notes']))
        <div style="margin-top:14px;border:1px solid #f3e2b3;background:#fff9ea;border-radius:10px;padding:10px 12px">
            <h3 style="margin-top:0;color:#8a5a00">Notas internas para quien contrata · no publicar</h3>
            <ul class="small">@foreach ($rec['internal_notes'] as $n)<li><b>{{ $n['title'] }}</b>{{ $n['detail'] !== '' ? ': '.$n['detail'] : '' }}</li>@endforeach</ul>
        </div>
    @endif
    @if (! empty($rec['source']))<p class="muted small" style="margin:8px 0 0">Fuente: {{ $rec['source'] }}</p>@endif
</div>
