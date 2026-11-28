<div class="grid g4" style="margin-bottom:14px">
    <div class="card stat"><b>{{ $s['attendance_pct'] === null ? '—' : $s['attendance_pct'].' %' }}</b><span>Asistencia</span></div>
    <div class="card stat"><b>{{ $s['punctuality_pct'] === null ? '—' : $s['punctuality_pct'].' %' }}</b><span>Puntualidad</span></div>
    <div class="card stat"><b @style(['color:var(--bad)' => $s['absent'] > 0])>{{ $s['absent'] }}</b><span>Ausencias</span></div>
    <div class="card stat"><b>{{ $s['late'] }}</b><span>Tardanzas ({{ $s['late_minutes'] }} min)</span></div>
</div>
