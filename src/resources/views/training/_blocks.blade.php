{{-- 2.48 · bloques de una lección: texto, aviso, video, simulación, pasos ilustrados, imagen, tabla --}}
@php($md = fn ($t) => \Illuminate\Support\Str::markdown((string) $t, ['html_input' => 'strip', 'allow_unsafe_links' => false]))
@php($url = fn ($src) => route('training.media', [$c, $src]))
@foreach ($l['blocks'] as $b)
    <div class="blk">
    @switch($b['type'])
        @case('text'){!! $md($b['md']) !!}@break
        @case('callout')<div class="ind-callout {{ $b['tone'] }}">@if ($b['title'])<b>{{ $b['title'] }}</b>@endif{!! $md($b['md']) !!}</div>@break
        @case('video')
            <video controls preload="metadata" playsinline @if ($b['poster']) poster="{{ $url($b['poster']) }}" @endif><source src="{{ $url($b['src']) }}" type="video/{{ str_ends_with($b['src'], '.webm') ? 'webm' : 'mp4' }}"></video>
            @if ($b['caption'])<div class="cap">🎬 {{ $b['caption'] }}</div>@endif
            @if ($b['transcript'])<details class="cap"><summary>Texto del video</summary>{!! $md($b['transcript']) !!}</details>@endif
            @break
        @case('sim')
            <iframe sandbox="allow-scripts" loading="lazy" src="{{ $url($b['src']) }}" style="height:{{ $b['height'] }}px" title="{{ $b['caption'] ?: 'Simulación' }}"></iframe>
            @if ($b['caption'])<div class="cap">🕹 {{ $b['caption'] }}</div>@endif
            @break
        @case('image')<img class="full" src="{{ $url($b['src']) }}" alt="{{ $b['caption'] }}">@if ($b['caption'])<div class="cap">{{ $b['caption'] }}</div>@endif @break
        @case('steps')
            @if ($b['caption'])<h3 style="margin:0 0 10px">{{ $b['caption'] }}</h3>@endif
            <ol class="ind-steps">@foreach ($b['items'] as $s)<li><div><h4>{{ $s['title'] }}</h4>{!! $md($s['md']) !!}@if ($s['image'])<img src="{{ $url($s['image']) }}" alt="{{ $s['title'] }}" loading="lazy">@endif</div></li>@endforeach</ol>
            @break
        @case('table')
            <table class="small">@if ($b['columns'])<tr>@foreach ($b['columns'] as $h)<th>{{ $h }}</th>@endforeach</tr>@endif
                @foreach ($b['rows'] as $r)<tr>@foreach ($r as $cell)<td>{{ $cell }}</td>@endforeach</tr>@endforeach</table>
            @if ($b['caption'])<div class="cap">{{ $b['caption'] }}</div>@endif
            @break
    @endswitch
    </div>
@endforeach
