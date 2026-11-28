<div class="tabs">
    <a href="{{ route('attendance.today') }}" @class(['on' => request()->routeIs('attendance.today')])>Hoy</a>
    <a href="{{ route('attendance.month') }}" @class(['on' => request()->routeIs('attendance.month', 'attendance.employee')])>Mes</a>
    @if (auth()->user()->hasPermission('attendance.register') || auth()->user()->hasPermission('attendance.manage'))
        <a href="{{ route('attendance.register') }}" @class(['on' => request()->routeIs('attendance.register')])>Registrar</a>
    @endif
    @if (auth()->user()->hasPermission('attendance.approve'))
        @php($porAprobar = \App\Models\AttendanceMark::pendingApproval()->count())
        <a href="{{ route('attendance.pending') }}" @class(['on' => request()->routeIs('attendance.pending')])>Por aprobar @if ($porAprobar)<span class="contador">{{ $porAprobar }}</span>@endif</a>
    @endif
    @if (auth()->user()->hasPermission('attendance.manage'))
        <a href="{{ route('attendance.settings') }}" @class(['on' => request()->routeIs('attendance.settings')])>Configuración y reloj</a>
    @endif
</div>
