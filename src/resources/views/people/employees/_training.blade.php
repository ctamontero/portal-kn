{{-- 2.48 · inducción y evaluaciones en campo en la ficha --}}
@php($ens = \App\Models\Training\Enrollment::with('course')->where('employee_id', $employee->id)->get())
@php($fes = \App\Models\Training\FieldEvaluation::where('employee_id', $employee->id)->latest('id')->get())
@if ($ens->isNotEmpty() || $fes->isNotEmpty() || auth()->user()->hasPermission('training.manage'))
<div class="card">
    <h2>Inducción</h2>
    @forelse ($ens as $en)
        <p class="small" style="margin:0 0 6px"><a href="{{ route('training.course', $en) }}">{{ $en->course->title }}</a> ·
            <span class="badge {{ $en->status === 'aprobado' ? 'ok' : ($en->status === 'en_curso' ? 'warn' : 'off') }}">{{ \App\Models\Training\Enrollment::STATUS[$en->status] }}</span>
            <b>{{ $en->level }}</b> {{ $en->score }}/100</p>
    @empty<p class="muted small" style="margin:0 0 6px">Sin cursos asignados.</p>@endforelse
    @foreach ($fes as $ev)
        <p class="small" style="margin:0 0 6px">📋 <a href="{{ route('training.field.edit', $ev) }}">{{ $ev->template['title'] }}</a> · {{ $ev->held_on?->format('d/m/Y') }} ·
            @if ($ev->isFinal())<span class="badge {{ $ev->decision === 'apto' ? 'ok' : ($ev->decision === 'observaciones' ? 'warn' : 'bad') }}">{{ \App\Models\Training\FieldEvaluation::DECISIONS[$ev->decision] }} · {{ $ev->score }} %</span>@else<span class="badge off">Borrador</span>@endif</p>
    @endforeach
    @can('training.manage')
        <form method="post" action="{{ route('training.assign') }}" style="margin-top:8px">@csrf<input type="hidden" name="employee_id" value="{{ $employee->id }}">
            <button class="btn ghost sm" type="submit">Asignar la inducción general y la de su puesto</button></form>
    @endcan
</div>
@endif
