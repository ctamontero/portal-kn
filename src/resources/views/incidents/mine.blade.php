@extends('layouts.app')
@section('title', 'Mis reportes')
@section('content')
<div class="head"><div><h1>Mis reportes de incidentes</h1><p class="muted">Averías, accidentes, situaciones personales o cualquier reporte.</p></div>
<a class="btn" href="{{ route('incidents.create') }}">+ Reportar incidente</a></div>
<div class="card" style="padding:0">
    <table>
        <tr><th>Código</th><th>Título</th><th>Tipo</th><th>Ocurrió</th><th>Archivos</th><th>Estado</th></tr>
        @forelse ($reports as $r)
            @include('incidents._row', ['r' => $r, 'mine' => true])
        @empty
            <tr><td colspan="6" class="muted">No ha hecho reportes.</td></tr>
        @endforelse
    </table>
</div>
{{ $reports->links() }}
@endsection
