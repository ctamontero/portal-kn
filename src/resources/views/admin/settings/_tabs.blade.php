{{-- 2.30 · Pestañas de Administración → Configuraciones en cada página de configuración --}}
@php($cfgAll = \App\Http\Controllers\Admin\SettingsController::sections())
@php($cfgHere = collect($cfgAll)->first(fn ($c) => request()->routeIs(...$c[4])))
@if ($cfgHere || request()->routeIs('admin.settings'))
    @php($cfgMine = \App\Http\Controllers\Admin\SettingsController::visibleFor(auth()->user()))
    <nav class="cfg-tabs no-print" aria-label="Configuraciones">
        <a href="{{ route('admin.settings') }}" @class(['on' => request()->routeIs('admin.settings')])>⚙ Configuraciones</a>
        @foreach ($cfgMine as $c)
            <a href="{{ route($c[0]) }}" @class(['on' => request()->routeIs(...$c[4])])>{{ $c[1] }}</a>
        @endforeach
    </nav>
    <style>
        .cfg-tabs { display: flex; gap: 4px; flex-wrap: wrap; margin: 0 0 14px; padding-bottom: 8px; border-bottom: 1px solid #e1e6ef; }
        .cfg-tabs a { padding: 6px 11px; border-radius: 8px; text-decoration: none; color: #34405a; font-size: 13px; font-weight: 600; background: #f1f4f9; }
        .cfg-tabs a.on { background: #173d91; color: #fff; }
    </style>
@endif
