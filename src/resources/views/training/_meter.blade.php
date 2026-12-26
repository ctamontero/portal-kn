{{-- 2.48 · automarcador: nivel de 0 a 100 con las marcas de nivel del curso --}}
@php($levels = array_reverse($course->definition['levels'] ?? \App\Domain\Training\Progress::DEFAULT_LEVELS))
<div class="ind-meter" title="{{ $score }} de 100"><span style="width:{{ max(2, $score) }}%"></span></div>
<div class="ind-levels">@foreach ($levels as $lv)<span>{{ $lv['label'] }} {{ $lv['min'] }}</span>@endforeach</div>
