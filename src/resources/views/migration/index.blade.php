@extends('layouts.app')
@section('title', 'Migración del portal anterior')
@section('content')
<div class="head"><div><h1>Migración del portal anterior</h1>
    <p class="muted">Trae de la copia del portal de HostGator lo que el portal nuevo aún no tiene. Se puede repetir: lo que ya se trajo no se duplica.</p></div></div>

@if (! $available)
    <div class="alert warn">No hay copia del portal anterior en el servidor. En PuTTY: <span class="mono">sudo bash deploy/install.sh --import-legacy ~/soluc751_portal_sql.gz</span></div>
@endif

<div class="card" style="padding:0">
    <table>
        <tr><th>Qué</th><th>En el portal anterior</th><th>Ya traído</th><th>Última vez</th><th></th></tr>
        <tr><td><b>Usuarios y empleados</b></td><td colspan="3" class="muted small">Se migraron en las Fases 1 y 2 (al instalar con la copia).</td><td></td></tr>
        @foreach ($modules as $key => $m)
            <tr>
                <td><b>{{ $m['label'] }}</b></td>
                <td>{{ $m['legacy'] ?? '—' }}</td>
                <td>{{ $m['imported'] }}</td>
                <td class="small">{{ $m['last']?->created_at?->format('d/m/Y H:i') ?? '—' }} {{ $m['last']?->user?->username }}</td>
                <td style="white-space:nowrap">
                    <form method="post" action="{{ route('migration.run') }}" style="display:inline">@csrf
                        <input type="hidden" name="module" value="{{ $key }}"><input type="hidden" name="dry_run" value="1">
                        <button class="btn ghost sm" type="submit" @disabled(! $available)>Probar</button></form>
                    <form method="post" action="{{ route('migration.run') }}" style="display:inline" onsubmit="return confirm('¿Traer {{ $m['label'] }} del portal anterior?')">@csrf
                        <input type="hidden" name="module" value="{{ $key }}">
                        <button class="btn sm" type="submit" @disabled(! $available)>Traer</button></form>
                </td>
            </tr>
        @endforeach
    </table>
</div>

@if (session('export_notes'))<div class="alert warn">Del último archivo de quincenas se omitieron: <ul>@foreach (session('export_notes') as $n)<li>{{ $n }}</li>@endforeach</ul></div>@endif
<div class="card">
    <h2>Archivos para el SICF</h2>
    <p class="small muted">Lo pagado y cerrado en el portal anterior, con las columnas exactas que pide el SICF. El SICF revisa cada línea antes de cargar nada.</p>
    <div class="grid g2">
        <form method="get" action="{{ route('migration.export', 'nomina') }}">
            <b>Quincenas aprobadas o pagadas</b>
            <p class="small">En el SICF: Nómina → Importar quincenas del portal anterior, desde la quincena siguiente a la fecha de apertura del SICF. Luego, como superusuario, «Enviar, aprobar y contabilizar todas»: al contabilizar se publican los volantes en el portal y la app. Lo anterior ya se ve en Mi cuenta → Volantes (portal anterior).</p>
            @php($resumen = app(\App\Domain\Migration\SicfHistoryExporter::class)->payrollSummary())
            @if ($resumen)
                <table class="small" style="margin-bottom:8px"><tr><th>Estado en el portal anterior</th><th>Corridas</th><th>Desde</th><th>Hasta</th></tr>
                    @foreach ($resumen as $r)<tr><td>{{ $r['status'] }}@if (in_array($r['status'], ['approved', 'paid'], true)) <span class="badge ok">se exporta</span>@endif</td><td>{{ $r['total'] }}</td><td>{{ $r['desde'] }}</td><td>{{ $r['hasta'] }}</td></tr>@endforeach
                </table>
            @endif
            <div style="display:flex;gap:6px"><input type="date" name="desde" value="2026-10-01" required><button class="btn sm" type="submit" @disabled(! $available)>Descargar</button></div>
        </form>
        <form method="get" action="{{ route('migration.export', 'cierres') }}">
            <b>Cierres de caja</b>
            <p class="small">En el SICF: Tesorería → Cierres de caja → Cargar cierres. Desde el 26/11/2026 se hacen aquí y el SICF los trae solo.</p>
            <div style="display:flex;gap:6px"><input type="date" name="desde" value="2026-10-01" required><button class="btn sm" type="submit" @disabled(! $available)>Descargar</button></div>
        </form>
    </div>
</div>

<div class="grid g2" style="align-items:start">
    <div class="card">
        <h2>Lo que no se trae aquí</h2>
        <table>@foreach ($notMigrated as $what => $why)<tr><th style="width:45%">{{ $what }}</th><td class="small">{{ $why }}</td></tr>@endforeach</table>
    </div>
    <div class="card">
        <h2>Ejecuciones</h2>
        <table>
            @forelse ($runs as $r)
                <tr><td class="small">{{ $r->created_at?->format('d/m/Y H:i') }}</td><td>{{ \App\Domain\Migration\LegacyImporter::MODULES[$r->module][0] ?? $r->module }}{{ $r->dry_run ? ' (prueba)' : '' }}</td>
                    <td class="small">{{ collect($r->stats)->map(fn ($v, $k) => "$k: $v")->implode(' · ') }}</td><td class="small">{{ $r->user?->username ?? 'consola' }}</td></tr>
            @empty
                <tr><td class="muted">Aún no se ha ejecutado.</td></tr>
            @endforelse
        </table>
    </div>
</div>
@endsection
