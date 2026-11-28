<tr>
    <td><a href="{{ route('incidents.show', $r) }}{{ ($mine ?? false) ? '?mio=1' : '' }}" class="mono">{{ $r->code() }}</a></td>
    <td><b>{{ $r->title }}</b>@if (! ($mine ?? false))<div class="muted small">{{ $r->employee?->fullName() ?? $r->user?->label() }}</div>@endif</td>
    <td><span @class(['badge', 'bad' => $r->type === 'accidente', 'warn' => $r->type === 'personal'])>{{ $r->typeLabel() }}</span></td>
    <td>{{ $r->occurred_at->format('d/m/Y H:i') }}</td>
    <td>{{ $r->files_count ?: '—' }}</td>
    <td><span class="badge {{ $r->badge() }}">{{ $r->statusLabel() }}</span></td>
</tr>
