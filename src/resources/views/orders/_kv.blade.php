{{-- Muestra la respuesta de DomISP (estructura variable) como pares clave/valor, sin HTML crudo. --}}
@php($rows = collect(\Illuminate\Support\Arr::dot(is_array($data) ? $data : ['valor' => $data]))->filter(fn ($v) => is_scalar($v) && $v !== '')->take(24))
@if ($rows->isEmpty())
    <p class="muted small">Sin datos.</p>
@else
    <table class="small">
        @foreach ($rows as $k => $v)<tr><th style="width:40%;text-transform:none;letter-spacing:0">{{ str_replace(['_', '.'], [' ', ' › '], $k) }}</th><td>{{ is_bool($v) ? ($v ? 'sí' : 'no') : $v }}</td></tr>@endforeach
    </table>
@endif
