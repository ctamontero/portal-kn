@php($tel = \App\Support\Phone::tel($phone ?? null))
@php($wa = \App\Support\Phone::whatsapp($phone ?? null))
@if (! $phone)
    —
@else
    {{ $phone }}
    @if ($tel)<a class="btn ghost sm" href="{{ $tel }}" style="margin-left:6px">📞 Llamar</a>@endif
    @if ($wa)<a class="btn ghost sm" href="{{ $wa }}" target="_blank" rel="noopener">💬 WhatsApp</a>@endif
@endif
