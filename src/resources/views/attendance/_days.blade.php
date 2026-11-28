<table>
    <tr><th>Fecha</th><th>Horario</th><th>Entrada</th><th>Salida</th><th>Estado</th><th>Tarde</th><th>Extra</th><th>Trabajado</th></tr>
    @forelse ($days->reverse() as $d)
        <tr>
            <td>{{ ucfirst(\Illuminate\Support\Carbon::parse($d['date'])->translatedFormat('D d/m')) }}</td>
            <td class="muted small">{{ $d['shift'] ?? 'Libre' }}</td>
            <td>{{ $d['in']?->format('h:i A') ?? '—' }}</td>
            <td>{{ $d['out']?->format('h:i A') ?? '—' }}</td>
            <td><span class="badge {{ \App\Domain\Attendance\AttendanceService::statusBadge($d['status']) }}">{{ \App\Domain\Attendance\AttendanceService::statusLabel($d['status']) }}</span>@if ($d['note']) <span class="muted small">{{ $d['note'] }}</span>@endif</td>
            <td>{{ $d['late_minutes'] ? $d['late_minutes'].' min' : '—' }}</td>
            <td>{{ \App\Domain\Attendance\AttendanceService::minutes($d['overtime_minutes']) }}</td>
            <td>{{ \App\Domain\Attendance\AttendanceService::minutes($d['worked_minutes']) }}</td>
        </tr>
    @empty
        <tr><td colspan="8" class="muted">Sin días en este período.</td></tr>
    @endforelse
</table>
