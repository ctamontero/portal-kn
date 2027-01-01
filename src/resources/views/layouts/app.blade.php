@php($me = auth()->user())
@php($tracked = $me->employee_id && $me->hasPermission('orders.own') && ! $me->hasPermission('orders.manage'))
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Inicio') · Portal KN</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('img/icon-192.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('img/apple-touch-icon.png') }}">
    <meta name="theme-color" content="#173d91">
    <link rel="stylesheet" href="{{ asset('css/portal.css') }}?v={{ config('portalkn.version') }}">
</head>
<body @class(['in-app' => session('kamsys_app')])>
<div class="shell">
    <aside class="side" id="menu-lateral">
        {{-- Tocar el logo o el nombre abre o cierra todas las secciones --}}
        <button type="button" class="brand" id="menu-todo" title="Abrir o cerrar todas las secciones">
            <img src="{{ asset('img/logo-mark.png') }}" alt="Soluciones Liven">
            <span>Portal KN<small>Soluciones Liven</small></span>
        </button>
        <nav class="menu">
        <a href="{{ route('dashboard') }}" @class(['on' => request()->routeIs('dashboard')])>Inicio</a>
        @if ($me->hasPermission('chat.use'))
            {{-- 2.42 · KN Chat --}}
            @php($chatUnread = app(\App\Domain\Chat\ChatService::class)->unreadTotal($me))
            <a href="{{ route('chat.index') }}" @class(['chat-link', 'on' => request()->routeIs('chat.*')])>💬 KN Chat <span class="badge ok contador" data-chat-badge @if (! $chatUnread) hidden @endif>{{ $chatUnread ?: '' }}</span></a>
        @endif
        @if ($me->hasPermission('orders.view') || $me->hasPermission('orders.own') || $me->hasPermission('ftth.view') || $me->hasPermission('ftth.register') || $me->hasPermission('site.requests') || $me->hasPermission('fleet.view') || $me->hasPermission('closing.manage') || $me->hasPermission('shift.open') || $me->hasPermission('closing.reports') || \App\Models\IncidentReport::typesFor($me))
            <details class="menu-grupo" data-grupo="operacion">
            <summary class="menu-seccion">Operación</summary>
            @if ($me->hasPermission('orders.view'))
                <a href="{{ route('orders.index') }}" @class(['on' => request()->routeIs('orders.index', 'orders.show')])>Órdenes de trabajo</a>
            @endif
            @if ($me->hasPermission('orders.view'))
                <a href="{{ route('orders.board') }}" @class(['on' => request()->routeIs('orders.board')])>Tablero en vivo</a>
            @endif
            @if ($me->hasPermission('orders.manage'))
                <a href="{{ route('orders.brigades') }}" @class(['on' => request()->routeIs('orders.brigades*')])>Brigadas del día</a>
            @endif
            @if ($me->hasPermission('orders.own'))
                <a href="{{ route('orders.mine') }}" @class(['on' => request()->routeIs('orders.mine')])>Mis órdenes</a>
            @endif
            @if ($me->isSuperuser())   {{-- 2.53 · Dashboard de Documentación de la Red: solo superusuarios --}}
                {{-- 2.27 · «Documentación de la red» y «Registrar en la red» se unieron en el Dashboard FTTH (2.28: solo gerencia) --}}
                <a href="{{ route('ftth.dashboard') }}" @class(['on' => request()->routeIs('ftth.dashboard*', 'ftth.docs*', 'ftth.register*')])>Dashboard FTTH</a>
            @endif
            @if ($me->hasPermission('ftth.view'))
                <a href="{{ route('ftth.map') }}" @class(['on' => request()->routeIs('ftth.*') && ! request()->routeIs('ftth.dashboard*', 'ftth.docs*', 'ftth.register*', 'ftth.surveys*', 'ftth.nap-checks*', 'ftth.reports*')])>Mapa FTTH</a>
            @endif
            {{-- 2.38 · una sola bandeja: reportes FTTH de técnicos (factibilidad) y revisiones al cerrar órdenes --}}
            @if ($me->hasPermission('ftth.reports') || $me->hasPermission('ftth.manage'))
                @php($ftthInbox = ($me->hasPermission('ftth.reports') ? \App\Models\FtthReport::where('status', 'pending')->count() : 0) + ($me->hasPermission('ftth.manage') ? \App\Models\FtthNapCheck::whereNotNull('discrepancies')->whereNull('resolved_at')->count() : 0))
                <a href="{{ $me->hasPermission('ftth.reports') ? route('ftth.reports') : route('ftth.nap-checks') }}" @class(['on' => request()->routeIs('ftth.reports*', 'ftth.nap-checks*')]) style="padding-left:22px">📡 Reportes FTTH de técnicos @if ($ftthInbox)<span class="badge warn contador">{{ $ftthInbox }}</span>@endif</a>
            @endif
            @if ($me->hasPermission('ftth.view') || $me->hasPermission('ftth.survey'))
                <a href="{{ route('ftth.surveys.index') }}" @class(['on' => request()->routeIs('ftth.surveys*')]) style="padding-left:22px">📁 Elementos y Recorridos FTTH</a>
            @endif
            {{-- 2.20 · oculto por ahora (PORTALKN_SITE_REQUESTS_MENU=true para mostrarlo); la pantalla sigue en /sitio/solicitudes --}}
            @if ($me->hasPermission('site.requests') && config('portalkn.site_requests_menu'))
                @php($newRequests = \App\Models\SiteRequest::where('status', 'new')->count())
                <a href="{{ route('site.requests.index') }}" @class(['on' => request()->routeIs('site.requests.*')])>Solicitudes del sitio @if ($newRequests)<span class="badge warn contador">{{ $newRequests }}</span>@endif</a>
            @endif
            @if ($me->hasPermission('shift.open'))
                <a href="{{ route('cash.shift') }}" @class(['on' => request()->routeIs('cash.shift*')])>Abrir turno</a>
            @endif
            @if ($me->hasPermission('closing.manage'))
                <a href="{{ route('cash.closing') }}" @class(['on' => request()->routeIs('cash.closing', 'cash.closing.save', 'cash.closing.reopen')])>Cierre diario</a>
            @endif
            @if ($me->hasPermission('closing.reports'))
                <a href="{{ route('cash.closing.report') }}" @class(['on' => request()->routeIs('cash.closing.report')])>Reportes de cierres</a>
            @endif
            @if ($me->hasPermission('fleet.view'))
                @php($fleetPending = \App\Models\FuelLoad::where('status', 'pending')->count() + \App\Models\MaintenanceRecord::where('status', 'pending')->count())
                <a href="{{ route('fleet.index') }}" @class(['on' => request()->routeIs('fleet.*') && ! request()->routeIs('fleet.phones*')])>Flotilla @if ($fleetPending && \App\Domain\Fleet\FleetService::canApproveFuel($me))<span class="badge warn contador">{{ $fleetPending }}</span>@endif</a>
            @endif
            @if ($me->isSuperuser())
                <a href="{{ route('fleet.phones') }}" @class(['on' => request()->routeIs('fleet.phones*')])>Códigos de los teléfonos</a>
            @endif
            @if (\App\Models\IncidentReport::typesFor($me))
                @php($openIncidents = \App\Models\IncidentReport::visibleTo($me)->where('status', '!=', 'closed')->count())
                <a href="{{ route('incidents.index') }}" @class(['on' => request()->routeIs('incidents.index') || (request()->routeIs('incidents.show') && ! request()->query('mio'))])>Incidentes @if ($openIncidents)<span class="badge bad contador">{{ $openIncidents }}</span>@endif</a>
            @endif
            </details>
        @endif
        @if ($me->hasPermission('employees.view') || $me->hasPermission('leave.approve') || $me->hasPermission('attendance.view') || $me->hasPermission('performance.view') || $me->hasPermission('payroll.payslips') || $me->hasPermission('recruitment.manage') || $me->hasPermission('recruitment.bank') || $me->hasPermission('positions.view') || $me->hasPermission('training.manage') || $me->hasPermission('training.evaluate'))
            <details class="menu-grupo" data-grupo="personal">
            <summary class="menu-seccion">Personal</summary>
            @if ($me->hasPermission('employees.view'))
                <a href="{{ route('people.employees.index') }}" @class(['on' => request()->routeIs('people.employees.*')])>Empleados</a>
            @endif
            @if ($me->hasPermission('payroll.payslips'))
                <a href="{{ route('people.payslips.index') }}" @class(['on' => request()->routeIs('people.payslips.*')]) style="padding-left:22px">Comprobantes de pago</a>
            @endif
            @if ($me->hasPermission('leave.approve'))
                @php($pendingLeave = \App\Models\LeaveRequest::where('status', 'pending')->count())
                <a href="{{ route('people.leave.index') }}" @class(['on' => request()->routeIs('people.leave.*')])>Permisos y vacaciones @if ($pendingLeave)<span class="badge warn contador">{{ $pendingLeave }}</span>@endif</a>
            @endif
            @if ($me->hasPermission('attendance.view'))
                <a href="{{ route('attendance.today') }}" @class(['on' => request()->routeIs('attendance.*')])>Asistencia</a>
            @endif
            @if ($me->hasPermission('performance.view'))
                <a href="{{ route('performance') }}" @class(['on' => request()->routeIs('performance')])>Desempeño</a>
            @endif
            @if ($me->hasPermission('training.manage') || $me->hasPermission('training.evaluate'))
                <a href="{{ route('training.admin') }}" @class(['on' => request()->routeIs('training.admin', 'training.preview', 'training.field.*')])>Inducción</a>
            @endif
            @if ($me->hasPermission('positions.view'))
                <a href="{{ route('people.positions.index') }}" @class(['on' => request()->routeIs('people.positions.*')])>Perfiles de puesto</a>
            @endif
            {{-- 2.45 · Selección de personal --}}
            @if ($me->hasPermission('recruitment.manage'))
                <a href="{{ route('recruitment.index') }}" @class(['on' => request()->routeIs('recruitment.index', 'recruitment.show')])>Selección de personal</a>
            @endif
            @if ($me->hasPermission('recruitment.bank'))
                <a href="{{ route('recruitment.bank') }}" @class(['on' => request()->routeIs('recruitment.bank*')]) style="padding-left:22px">Banco de preguntas</a>
            @endif
            </details>
        @endif
        @if ($me->hasPermission('users.view') || $me->hasPermission('roles.view') || $me->hasPermission('audit.view') || $me->hasPermission('integrations.manage') || $me->hasPermission('site.manage') || $me->hasPermission('migration.run') || $me->hasPermission('attendance.manage'))
            <details class="menu-grupo" data-grupo="administracion">
            <summary class="menu-seccion">Administración</summary>
            {{-- 2.30 · Usuarios, roles, DomISP, WhatsApp, ponchador, apertura de turno, sitio público y migración: en Configuraciones --}}
            @if (\App\Http\Controllers\Admin\SettingsController::visibleFor($me))
                <a href="{{ route('admin.settings') }}" @class(['on' => request()->routeIs('admin.settings*', ...collect(\App\Http\Controllers\Admin\SettingsController::sections())->pluck(4)->flatten()->all())])>Configuraciones</a>
            @endif
            @if ($me->hasPermission('audit.view'))
                <a href="{{ route('admin.audit.index') }}" @class(['on' => request()->routeIs('admin.audit.index')])>Auditoría</a>
                <a href="{{ route('admin.audit.access') }}" @class(['on' => request()->routeIs('admin.audit.access')])>Accesos</a>
            @endif
            </details>
        @endif
        <details class="menu-grupo" data-grupo="mi-cuenta">
        <summary class="menu-seccion">Mi cuenta</summary>
        <a href="{{ route('my-profile') }}" @class(['on' => request()->routeIs('my-profile')])>Mi ficha</a>
        @if ($me->employee_id && \App\Models\Training\Enrollment::where('employee_id', $me->employee_id)->exists())
            <a href="{{ route('training.index') }}" @class(['on' => request()->routeIs('training.index', 'training.course', 'training.lesson', 'training.attempt')])>Mi inducción</a>
        @endif
        <a href="{{ route('account.attendance') }}" @class(['on' => request()->routeIs('account.attendance*')])>Mi asistencia</a>
        @if ($me->employee_id && \App\Models\Vehicle::where('assigned_employee_id', $me->employee_id)->exists())
            <a href="{{ route('account.vehicle') }}" @class(['on' => request()->routeIs('account.vehicle*')])>Mi vehículo</a>
        @endif
        <a href="{{ route('account.payslips') }}" @class(['on' => request()->routeIs('account.payslip*')])>Volantes de pago</a>
        <a href="{{ route('account.leave') }}" @class(['on' => request()->routeIs('account.leave*')])>Mis permisos y vacaciones</a>
        <a href="{{ route('incidents.mine') }}" @class(['on' => request()->routeIs('incidents.mine', 'incidents.create')])>Reportar incidente</a>
        @php($libraryPending = app(\App\Domain\Library\LibraryService::class)->pendingFor($me->loadMissing('roles')))
        <a href="{{ route('kb.index') }}" @class(['on' => request()->routeIs('kb.*')])>KB · Base de conocimiento</a>
        <a href="{{ route('library.index') }}" @class(['on' => request()->routeIs('library.*')])>Biblioteca @if ($libraryPending)<span class="badge warn contador">{{ $libraryPending }}</span>@endif</a>
        <a href="{{ route('password.change') }}" @class(['on' => request()->routeIs('password.change')])>Cambiar contraseña</a>
        </details>
        </nav>
        <script>
            // Menú lateral: secciones contraídas salvo la de la página actual y las que el usuario
            // abrió en esta sesión; la posición del desplazamiento se conserva al cambiar de página.
            (function () {
                var lateral = document.getElementById('menu-lateral');
                var grupos = Array.prototype.slice.call(lateral.querySelectorAll('.menu-grupo'));
                var leer = function (clave, defecto) { try { var v = JSON.parse(sessionStorage.getItem(clave)); return v === null ? defecto : v; } catch (e) { return defecto; } };
                var guardar = function (clave, valor) { try { sessionStorage.setItem(clave, JSON.stringify(valor)); } catch (e) {} };
                var abiertos = leer('portalkn.menu.abiertos', []);

                function recordarGrupo(grupo, abierto) {
                    abiertos = abiertos.filter(function (x) { return x !== grupo; });
                    if (abierto) { abiertos.push(grupo); }
                    guardar('portalkn.menu.abiertos', abiertos);
                }

                grupos.forEach(function (g) {
                    var total = 0;
                    g.querySelectorAll('a .contador').forEach(function (c) { total += parseInt(c.textContent, 10) || 0; });
                    if (total > 0) {
                        var aviso = document.createElement('span');
                        aviso.className = 'badge warn contador contador-grupo';
                        aviso.textContent = total;
                        g.querySelector('summary').appendChild(aviso);
                    }
                    g.open = abiertos.indexOf(g.dataset.grupo) !== -1 || g.querySelector('a.on') !== null;
                    // Solo se recuerda lo que el usuario abre o cierra con un toque,
                    // no la sección que se abrió sola por ser la de la página actual.
                    g.querySelector('summary').addEventListener('click', function () {
                        setTimeout(function () { recordarGrupo(g.dataset.grupo, g.open); }, 0);
                    });
                });

                document.getElementById('menu-todo').addEventListener('click', function () {
                    var abrir = grupos.some(function (g) { return ! g.open; });
                    grupos.forEach(function (g) { g.open = abrir; recordarGrupo(g.dataset.grupo, abrir); });
                });

                var posicion = leer('portalkn.menu.posicion', 0);
                if (posicion > 0) { lateral.scrollTop = posicion; }
                var recordar = function () { guardar('portalkn.menu.posicion', lateral.scrollTop); };
                lateral.addEventListener('click', function (e) { if (e.target.closest('a')) { recordar(); } });
                window.addEventListener('pagehide', recordar);
            })();
        </script>
    </aside>
    <div class="main">
        <header class="top">
            <span class="muted small">{{ $me->label() }} · {{ $me->roles->pluck('name')->join(', ') ?: 'sin rol' }}</span>
            <form method="post" action="{{ route('logout') }}">@csrf<button class="btn ghost sm" type="submit">Salir</button></form>
        </header>
        <main class="content">
            @include('partials.flash')
            @include('admin.settings._tabs')
            @yield('content')
        </main>
    </div>
</div>
@if ($me->hasPermission('orders.manage') && ! request()->routeIs('orders.alerts'))
    <script src="{{ asset('js/order-alerts.js') }}?v={{ config('portalkn.version') }}" data-url="{{ route('orders.alerts') }}" defer></script>
@endif
@if ($tracked)
    @php($trackingConfig = app(\App\Domain\Tracking\LocationTracker::class)->schedule() + ['url' => route('location.store'), 'now' => now()->getTimestamp(), 'utcOffset' => now()->utcOffset()])
    <script id="tracking-config" type="application/json">{!! json_encode($trackingConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) !!}</script>
    <script src="{{ asset('js/tracking.js') }}?v={{ config('portalkn.version') }}" defer></script>
@endif
</body>
</html>
