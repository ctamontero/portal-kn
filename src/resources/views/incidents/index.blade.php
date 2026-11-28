@extends('layouts.app')
@section('title', 'Incidentes')
@section('content')
<div class="head"><div><h1>Incidentes</h1><p class="muted">Reportes del personal. Solo ve los tipos que le corresponden.</p></div></div>
<div class="tabs">
    @foreach (['abiertos' => 'Abiertos', 'open' => 'Nuevos', 'in_review' => 'En revisión', 'closed' => 'Cerrados', 'todos' => 'Todos'] as $k => $v)
        <a href="{{ route('incidents.index', array_filter(['estado' => $k, 'tipo' => $type])) }}" @class(['on' => $status === $k])>{{ $v }}</a>
    @endforeach
</div>
<p class="small">Tipo:
    <a href="{{ route('incidents.index', ['estado' => $status]) }}" @class(['badge', 'off' => $type])>Todos</a>
    @foreach ($types as $t)
        <a href="{{ route('incidents.index', ['estado' => $status, 'tipo' => $t]) }}" @class(['badge', 'off' => $type !== $t])>{{ \App\Models\IncidentReport::TYPES[$t] }}</a>
    @endforeach
</p>
<div class="card" style="padding:0">
    <table>
        <tr><th>Código</th><th>Título / quién</th><th>Tipo</th><th>Ocurrió</th><th>Archivos</th><th>Estado</th></tr>
        @forelse ($reports as $r)
            @include('incidents._row', ['r' => $r])
        @empty
            <tr><td colspan="6" class="muted">No hay reportes en esta lista.</td></tr>
        @endforelse
    </table>
</div>
{{ $reports->links() }}
@endsection
