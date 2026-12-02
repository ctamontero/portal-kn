@php($sec = $d->sectionInfo())
<a class="kb-item" href="{{ $d->isGuide() ? route('kb.guide', $d) : route('library.show', $d) }}">
    <div class="ic">{{ $d->isGuide() ? ($sec[2] ?? '📄') : '📄' }}</div>
    <div style="min-width:0"><b>{{ $d->title }}</b>
        @if ($d->description)<div class="small muted" style="margin-top:2px">{{ \Illuminate\Support\Str::limit($d->description, 110) }}</div>@endif
        <div class="kb-chips">
            <span class="kb-chip">{{ $d->isGuide() ? 'Guía · '.count($d->steps()).' pasos' : strtoupper(pathinfo((string) $d->file_name, PATHINFO_EXTENSION) ?: 'Documento') }}</span>
            @if ($d->hasVideo())<span class="kb-chip v">🎬 Video</span>@endif
            @if (! empty($d->body['duration']))<span class="kb-chip">⏱ {{ $d->body['duration'] }}</span>@endif
            @if ($d->requires_ack)<span class="kb-chip a">Leer y aceptar</span>@endif
            @if ($d->status !== 'active')<span class="kb-chip">{{ $d->statusLabel() }}</span>@endif
        </div>
    </div>
</a>
