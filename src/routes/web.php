<?php

use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Orders\DomispSettingsController;
use App\Http\Controllers\Orders\WorkOrderController;
use App\Http\Controllers\People\EmployeeController;
use App\Http\Controllers\People\MyProfileController;
use App\Http\Controllers\Tracking\LocationController;
use Illuminate\Support\Facades\Route;

// 2.55 · mosaicos del mapa por el portal (teléfonos sin salida directa a Internet)
Route::get('/mapa/mosaico/{layer}/{z}/{x}/{y}', \App\Http\Controllers\MapTileController::class)
    ->whereIn('layer', ['calles', 'satelite'])->whereNumber(['z', 'x', 'y'])->middleware('throttle:900,1,map-tiles')->name('map.tile');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->name('login.attempt');
    // 2.49 · entrar con el rostro
    Route::get('/login/rostro', [\App\Http\Controllers\Auth\FaceLoginController::class, 'show'])->name('login.face');
    Route::post('/login/rostro/desafio', [\App\Http\Controllers\Auth\FaceLoginController::class, 'challenge'])->middleware('throttle:10,1,face-challenge-web')->name('login.face.challenge');
    Route::post('/login/rostro', [\App\Http\Controllers\Auth\FaceLoginController::class, 'login'])->middleware('throttle:10,1,face-login-web')->name('login.face.attempt');
});

// 2.25 · La app Kamsys Agents abre páginas del portal (registro de la red) con un enlace firmado de un solo uso
Route::get('/m/entrar', [\App\Http\Controllers\Mobile\MobileWebLoginController::class, 'enter'])
    ->middleware(['signed', 'throttle:20,1,app-web-login'])->name('mobile.web-login');

// 2.11 · Fase 10: sitio público (sin iniciar sesión)
Route::prefix('sitio')->name('site.')->group(function () {
    $p = \App\Http\Controllers\Site\PublicSiteController::class;
    Route::get('/', [$p, 'home'])->name('home');
    Route::post('/cobertura', [$p, 'coverage'])->middleware('throttle:30,1,site-coverage')->name('coverage');
    Route::post('/solicitud', [$p, 'submit'])->middleware(['throttle:5,1,site-request', 'throttle:20,1440,site-request-day'])->name('submit');
});

// 2.45 · Página del candidato (sin iniciar sesión: el enlace único es la llave)
Route::prefix('evaluacion')->name('recruitment.take')->middleware('throttle:240,1,recruitment-take')->group(function () {
    $t = \App\Http\Controllers\Recruitment\TakeController::class;
    Route::get('/{token}', [$t, 'show'])->where('token', '[A-Za-z0-9]{20,48}')->name('');
    Route::post('/{token}/iniciar', [$t, 'start'])->where('token', '[A-Za-z0-9]{20,48}')->name('.start');
    Route::post('/{token}/respuesta', [$t, 'answer'])->where('token', '[A-Za-z0-9]{20,48}')->name('.answer');
    Route::post('/{token}/evento', [$t, 'event'])->where('token', '[A-Za-z0-9]{20,48}')->name('.event');
    Route::post('/{token}/entregar', [$t, 'submit'])->where('token', '[A-Za-z0-9]{20,48}')->name('.submit');
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
    Route::get('/cuenta/contrasena', [PasswordController::class, 'edit'])->name('password.change');
    Route::put('/cuenta/contrasena', [PasswordController::class, 'update'])->name('password.update');

    Route::get('/', DashboardController::class)->middleware('permission:dashboard.view')->name('dashboard');
    Route::get('/cuenta/mi-ficha', MyProfileController::class)->name('my-profile');
    // 2.48 · Inducción: el empleado recorre sus cursos (sin permiso especial: solo los suyos)
    Route::prefix('induccion')->name('training.')->group(function () {
        $t = \App\Http\Controllers\Training\TrainingController::class;
        $ta = \App\Http\Controllers\Training\TrainingAdminController::class;
        $fe = \App\Http\Controllers\Training\FieldEvaluationController::class;
        Route::get('/', [$t, 'index'])->name('index');
        Route::get('/curso/{enrollment}', [$t, 'course'])->whereNumber('enrollment')->name('course');
        Route::get('/curso/{enrollment}/leccion/{lesson}', [$t, 'lesson'])->whereNumber('enrollment')->name('lesson');
        Route::post('/curso/{enrollment}/leccion/{lesson}/terminada', [$t, 'viewed'])->whereNumber('enrollment')->name('viewed');
        Route::post('/curso/{enrollment}/quiz/{scope}', [$t, 'startQuiz'])->whereNumber('enrollment')->name('quiz');
        Route::get('/intento/{attempt}', [$t, 'attempt'])->whereNumber('attempt')->name('attempt');
        Route::post('/intento/{attempt}', [$t, 'submit'])->whereNumber('attempt')->middleware('throttle:30,1,training-submit')->name('submit');
        Route::get('/medios/{course}/{path}', [$t, 'media'])->whereNumber('course')->where('path', 'media/.+')->name('media');
        Route::middleware('permission:training.manage|training.evaluate')->group(function () use ($t, $ta, $fe) {
            Route::get('/gestion', [$ta, 'index'])->name('admin');
            Route::get('/vista-previa/{course}/{lesson?}', [$t, 'preview'])->whereNumber('course')->name('preview');
            Route::get('/campo/plantilla/{course}', [$fe, 'blank'])->whereNumber('course')->name('field.blank');
        });
        Route::middleware('permission:training.manage')->group(function () use ($ta) {
            Route::post('/gestion/importar', [$ta, 'import'])->name('import');
            Route::post('/gestion/curso/{course}/activo', [$ta, 'toggle'])->whereNumber('course')->name('toggle');
            Route::post('/gestion/asignar', [$ta, 'assign'])->name('assign');
        });
        Route::middleware('permission:training.evaluate')->group(function () use ($fe) {
            Route::post('/campo', [$fe, 'create'])->name('field.create');
            Route::get('/campo/{evaluation}', [$fe, 'edit'])->whereNumber('evaluation')->name('field.edit');
            Route::post('/campo/{evaluation}', [$fe, 'save'])->whereNumber('evaluation')->name('field.save');
        });
    });
    Route::get('/cuenta/mi-puesto', [\App\Http\Controllers\People\JobPositionController::class, 'mine'])->name('my-position');   // 2.47
    // 2.6 · Mi cuenta: volantes, permisos/vacaciones e incidentes propios (todo usuario activo)
    // 2.45 · Selección de personal
    Route::prefix('seleccion')->name('recruitment.')->group(function () {
        $r = \App\Http\Controllers\Recruitment\RecruitmentController::class;
        $b = \App\Http\Controllers\Recruitment\BankController::class;
        Route::middleware('permission:recruitment.manage')->group(function () use ($r) {
            Route::get('/', [$r, 'index'])->name('index');
            Route::post('/evaluaciones', [$r, 'store'])->middleware('throttle:30,1,recruitment-create')->name('store');
            Route::get('/evaluaciones/{assessment}', [$r, 'show'])->whereNumber('assessment')->name('show');
            Route::post('/evaluaciones/{assessment}/anular', [$r, 'cancel'])->whereNumber('assessment')->name('cancel');
            // 2.46 · entrevista y vínculo con la ficha
            Route::get('/evaluaciones/{assessment}/entrevista', [\App\Http\Controllers\Recruitment\InterviewController::class, 'edit'])->whereNumber('assessment')->name('interview');
            Route::post('/evaluaciones/{assessment}/entrevista', [\App\Http\Controllers\Recruitment\InterviewController::class, 'save'])->whereNumber('assessment')->name('interview.save');
            Route::post('/evaluaciones/{assessment}/empleado', [\App\Http\Controllers\Recruitment\InterviewController::class, 'link'])->whereNumber('assessment')->name('link');
        });
        Route::prefix('evaluacion-publica')->name('relay')->middleware('permission:integrations.manage')->group(function () {
            $p = \App\Http\Controllers\Recruitment\RelaySettingsController::class;
            Route::get('/', [$p, 'edit'])->name('');
            Route::put('/', [$p, 'update'])->name('.update');
            Route::post('/clave', [$p, 'rotate'])->name('.rotate');
            Route::get('/paquete', [$p, 'package'])->name('.package');
            Route::post('/probar', [$p, 'test'])->middleware('throttle:10,1,relay-test')->name('.test');
            Route::post('/sincronizar', [$p, 'sync'])->middleware('throttle:10,1,relay-sync')->name('.sync');
        });
        Route::prefix('banco')->name('bank')->middleware('permission:recruitment.bank')->group(function () use ($b) {
            Route::get('/', [$b, 'index'])->name('');
            Route::post('/pruebas', [$b, 'storeTest'])->name('.test');
            Route::post('/importar', [$b, 'importTest'])->name('.import-test');
            Route::post('/pruebas/{test}/activa', [$b, 'toggle'])->whereNumber('test')->name('.toggle');
            Route::put('/pruebas/{test}/puesto', [\App\Http\Controllers\People\JobPositionController::class, 'linkTest'])->whereNumber('test')->name('.position');   // 2.47
            Route::post('/pruebas/{test}/borrador', [$b, 'draft'])->whereNumber('test')->name('.draft');
            Route::get('/versiones/{version}', [$b, 'version'])->whereNumber('version')->name('.version');
            Route::put('/versiones/{version}/configuracion', [$b, 'settings'])->whereNumber('version')->name('.settings');
            Route::post('/versiones/{version}/preguntas', [$b, 'saveItem'])->whereNumber('version')->name('.item');
            Route::delete('/versiones/{version}/preguntas/{item}', [$b, 'deleteItem'])->whereNumber(['version', 'item'])->name('.item.delete');
            Route::post('/versiones/{version}/publicar', [$b, 'publish'])->whereNumber('version')->name('.publish');
            Route::delete('/versiones/{version}', [$b, 'destroy'])->whereNumber('version')->name('.destroy');
            Route::get('/versiones/{version}/json', [$b, 'export'])->whereNumber('version')->name('.export');
            Route::post('/versiones/{version}/json', [$b, 'import'])->whereNumber('version')->name('.import');
        });
    });

    // 2.42 · KN Chat
    Route::prefix('chat')->name('chat.')->middleware('permission:chat.use')->group(function () {
        $ch = \App\Http\Controllers\Chat\ChatController::class;
        Route::get('/', [$ch, 'index'])->name('index');
        Route::get('/api/bandeja', [$ch, 'inbox'])->name('inbox');
        Route::get('/api/no-leidos', [$ch, 'unread'])->name('unread');
        Route::get('/api/usuarios', [$ch, 'users'])->name('users');
        Route::post('/api/directa', [$ch, 'direct'])->middleware('throttle:30,1,chat-direct')->name('direct');
        Route::post('/api/grupos', [$ch, 'group'])->middleware('throttle:20,1,chat-group')->name('group');
        Route::get('/api/{conversation}/mensajes', [$ch, 'messages'])->whereNumber('conversation')->name('messages');
        Route::post('/api/{conversation}/mensajes', [$ch, 'send'])->whereNumber('conversation')->middleware('throttle:120,1,chat-send')->name('send');
        Route::post('/api/{conversation}/leido', [$ch, 'read'])->whereNumber('conversation')->name('read');
        Route::post('/api/{conversation}/participantes', [$ch, 'addParticipant'])->whereNumber('conversation')->name('participants.add');
        Route::delete('/api/{conversation}/participantes/{user}', [$ch, 'removeParticipant'])->whereNumber(['conversation', 'user'])->name('participants.remove');
        Route::put('/api/{conversation}/participantes/{user}', [$ch, 'role'])->whereNumber(['conversation', 'user'])->name('participants.role');
        Route::put('/api/{conversation}/nombre', [$ch, 'rename'])->whereNumber('conversation')->name('rename');
        Route::put('/api/{conversation}/silencio', [$ch, 'mute'])->whereNumber('conversation')->name('mute');
        Route::post('/api/{conversation}/salir', [$ch, 'leave'])->whereNumber('conversation')->name('leave');
        Route::post('/api/mensajes/{message}/retirar', [$ch, 'retract'])->whereNumber('message')->name('retract');
        Route::get('/archivo/{message}', [$ch, 'file'])->whereNumber('message')->name('file');
        Route::get('/orden/{order}', [$ch, 'order'])->whereNumber('order')->name('order');
    });

    Route::prefix('cuenta')->name('account.')->group(function () {
        $a = \App\Http\Controllers\SelfService\AccountController::class;
        Route::get('/volantes', [$a, 'payslips'])->name('payslips');
        Route::get('/volantes/{payslip}', [$a, 'payslip'])->whereNumber('payslip')->name('payslip');
        Route::get('/volantes/anterior/{entry}', [$a, 'legacyPayslip'])->whereNumber('entry')->name('payslip.legacy');
        Route::get('/permisos', [$a, 'leave'])->name('leave');
        Route::post('/permisos', [$a, 'storeLeave'])->middleware('throttle:20,1,web-leave')->name('leave.store');
        Route::put('/permisos/{leave}/cancelar', [$a, 'cancelLeave'])->whereNumber('leave')->name('leave.cancel');
        // 2.16 · cartas de vacaciones en PDF (solo las propias)
        Route::get('/permisos/{leave}/carta/{kind}', [\App\Http\Controllers\SelfService\LeaveLetterController::class, 'own'])
            ->whereNumber('leave')->whereIn('kind', ['solicitud', 'respuesta'])->name('leave.letter');
    });
    // 2.9 · Flotilla
    Route::get('/cuenta/vehiculo', [\App\Http\Controllers\Fleet\MyVehicleController::class, 'show'])->name('account.vehicle');
    Route::post('/cuenta/vehiculo/combustible', [\App\Http\Controllers\Fleet\MyVehicleController::class, 'fuel'])->middleware('throttle:20,1,web-fuel')->name('account.vehicle.fuel');
    Route::post('/flotilla/combustible/leer', [\App\Http\Controllers\Fleet\FleetExpenseController::class, 'read'])->middleware('throttle:10,1,web-fuel-read')->name('fleet.fuel.read');
    Route::post('/cuenta/vehiculo/inspeccion', [\App\Http\Controllers\Fleet\MyVehicleController::class, 'inspect'])->middleware('throttle:20,1,web-inspection')->name('account.vehicle.inspect');
    Route::get('/flotilla/archivo/{kind}/{id}/{n?}', [\App\Http\Controllers\Fleet\FleetController::class, 'file'])
        ->whereIn('kind', ['combustible', 'mantenimiento', 'documento', 'inspeccion'])->whereNumber('id')->whereNumber('n')->name('fleet.file');
    Route::prefix('flotilla')->name('fleet.')->group(function () {
        // 2.55 · teléfonos de la flota (Kamsys MDM) y sus códigos de desbloqueo: solo superusuarios
        Route::middleware('superuser')->group(function () {
            Route::get('/telefonos', [\App\Http\Controllers\Fleet\FleetPhoneController::class, 'index'])->name('phones');
            Route::delete('/telefonos/{phone}', [\App\Http\Controllers\Fleet\FleetPhoneController::class, 'destroy'])->whereNumber('phone')->name('phones.destroy');
        });
        $f = \App\Http\Controllers\Fleet\FleetController::class;
        $x = \App\Http\Controllers\Fleet\FleetExpenseController::class;
        Route::middleware('permission:fleet.view')->group(function () use ($f, $x) {
            Route::get('/', [$f, 'index'])->name('index');
            Route::get('/vehiculos/{vehicle}', [$f, 'show'])->whereNumber('vehicle')->name('show');
            Route::get('/gastos', [$x, 'index'])->name('expenses');
        });
        Route::middleware('permission:fleet.manage')->group(function () use ($f) {
            Route::get('/vehiculos/nuevo', [$f, 'create'])->name('create');
            Route::post('/vehiculos', [$f, 'store'])->name('store');
            Route::get('/vehiculos/{vehicle}/editar', [$f, 'edit'])->whereNumber('vehicle')->name('edit');
            Route::put('/vehiculos/{vehicle}', [$f, 'update'])->whereNumber('vehicle')->name('update');
            Route::put('/vehiculos/{vehicle}/asignar', [$f, 'assign'])->whereNumber('vehicle')->name('assign');
            Route::post('/vehiculos/{vehicle}/planes', [$f, 'plan'])->whereNumber('vehicle')->name('plans.store');
            Route::put('/vehiculos/{vehicle}/planes/{plan}', [$f, 'plan'])->whereNumber('vehicle')->whereNumber('plan')->name('plans.update');
            Route::post('/vehiculos/{vehicle}/mantenimiento', [$f, 'maintenance'])->whereNumber('vehicle')->name('maintenance');
            Route::post('/vehiculos/{vehicle}/combustible', [$f, 'fuel'])->whereNumber('vehicle')->name('fuel');
            Route::post('/documentos', [$f, 'document'])->name('documents.store');
        });
        Route::put('/gastos/{kind}/{id}', [$x, 'review'])->whereIn('kind', ['combustible', 'mantenimiento'])->whereNumber('id')
            ->middleware('permission:fleet.approve|fleet.approve_fuel')->name('expenses.review');   // 2.23 · el servicio exige fleet.approve para mantenimiento
        Route::put('/gastos/combustible/{load}/comprobante', [$x, 'receipt'])->whereNumber('load')
            ->middleware('permission:fleet.approve|fleet.approve_fuel')->name('expenses.receipt');
        // 2.13 · eliminar gasto erróneo (el servicio exige superusuario)
        Route::delete('/gastos/{kind}/{id}', [$x, 'destroy'])->whereIn('kind', ['combustible', 'mantenimiento'])->whereNumber('id')
            ->middleware('permission:fleet.view')->name('expenses.destroy');
    });

    // 2.22 · Apertura de turno: ponches del ponchador y pase de lista
    Route::prefix('abrir-turno')->name('cash.shift')->middleware('permission:shift.open')->group(function () {
        $t = \App\Http\Controllers\Cash\ShiftOpeningController::class;
        Route::get('/', [$t, 'index'])->name('');
        Route::post('/', [$t, 'open'])->name('.open');
        Route::post('/ponchador', [$t, 'pull'])->middleware('throttle:6,1,shift-clock')->name('.pull');
        Route::post('/archivo', [$t, 'import'])->name('.import');
        // 2.30 · ponche propio, confirmar (guarda todo y lo deja fijo), cancelar y salir, reabrir (superusuario, mes en curso)
        Route::post('/ponchar', [$t, 'punch'])->middleware('throttle:10,1,shift-punch')->name('.punch');
        Route::post('/{shift}/confirmar', [$t, 'confirm'])->whereNumber('shift')->name('.confirm');
        Route::post('/{shift}/cancelar', [$t, 'cancel'])->whereNumber('shift')->name('.cancel');
        Route::post('/{shift}/reabrir', [$t, 'reopen'])->whereNumber('shift')->name('.reopen');
    });

    // 2.14 · Cierre diario de caja (el SICF lo trae para conciliar)
    Route::prefix('cierre-diario')->name('cash.')->group(function () {
        $c = \App\Http\Controllers\Cash\DailyClosingController::class;
        Route::get('/', [$c, 'index'])->middleware('permission:closing.manage')->name('closing');
        Route::post('/', [$c, 'save'])->middleware('permission:closing.manage')->name('closing.save');
        Route::put('/reabrir', [$c, 'reopen'])->middleware('permission:closing.manage')->name('closing.reopen');
        Route::put('/aprobar', [$c, 'approve'])->middleware('permission:closing.approve')->name('closing.approve');
        Route::put('/devolver', [$c, 'giveBack'])->middleware('permission:closing.approve')->name('closing.return');
        Route::put('/reenviar', [$c, 'resend'])->middleware('permission:closing.manage')->name('closing.resend');
        Route::get('/devueltos', [$c, 'returned'])->middleware('permission:closing.manage')->name('closing.returned');
        Route::get('/imprimir', [$c, 'print'])->middleware('permission:closing.manage')->name('closing.print');
        Route::post('/correo', [$c, 'email'])->middleware('permission:closing.manage')->name('closing.email');
        Route::get('/pdf', [$c, 'pdf'])->middleware('permission:closing.manage')->name('closing.pdf');
        Route::post('/whatsapp', [$c, 'whatsapp'])->middleware('permission:closing.manage')->name('closing.whatsapp');
        Route::get('/reportes', [$c, 'report'])->middleware('permission:closing.reports')->name('closing.report');
    });

    // 2.24 · KB: base de conocimiento (guías, videos, manuales y políticas), según el puesto
    Route::prefix('kb')->name('kb.')->group(function () {
        $k = \App\Http\Controllers\Library\KbController::class;
        Route::get('/', [$k, 'index'])->name('index');
        Route::get('/seccion/{section}', [$k, 'section'])->whereIn('section', array_keys(\App\Models\LibraryDocument::SECTIONS))->name('section');
        Route::get('/guia/{document}', [$k, 'guide'])->whereNumber('document')->name('guide');
        Route::get('/guia/{document}/video', [$k, 'video'])->whereNumber('document')->name('video');
        Route::get('/guia/{document}/imagen/{asset}', [$k, 'asset'])->whereNumber(['document', 'asset'])->name('asset');
        Route::middleware('permission:library.manage')->group(function () use ($k) {
            Route::get('/guia/nueva', [$k, 'create'])->name('create');
            Route::post('/guia', [$k, 'store'])->name('store');
            Route::get('/guia/{document}/editar', [$k, 'edit'])->whereNumber('document')->name('edit');
            Route::put('/guia/{document}', [$k, 'update'])->whereNumber('document')->name('update');
            Route::put('/documento/{document}/seccion', [$k, 'classify'])->whereNumber('document')->name('classify');
            Route::post('/paquete', [$k, 'import'])->middleware('throttle:5,1,kb-import')->name('import');
        });
    });

    // 2.11 · Fase 8: Biblioteca (cada quien ve lo que le toca)
    Route::prefix('biblioteca')->name('library.')->group(function () {
        $l = \App\Http\Controllers\Library\LibraryController::class;
        Route::get('/', [$l, 'index'])->name('index');
        Route::get('/{document}', [$l, 'show'])->whereNumber('document')->name('show');
        Route::get('/{document}/archivo', [$l, 'download'])->whereNumber('document')->name('download');
        Route::post('/{document}/acepto', [$l, 'acknowledge'])->whereNumber('document')->middleware('throttle:30,1,library-ack')->name('ack');
        Route::middleware('permission:library.manage')->group(function () use ($l) {
            Route::get('/{document}/version/{version}', [$l, 'download'])->whereNumber(['document', 'version'])->name('download.version');
            Route::get('/nuevo', [$l, 'create'])->name('create');
            Route::post('/', [$l, 'store'])->name('store');
            Route::get('/{document}/editar', [$l, 'edit'])->whereNumber('document')->name('edit');
            Route::put('/{document}', [$l, 'update'])->whereNumber('document')->name('update');
            Route::put('/{document}/archivar', [$l, 'archive'])->whereNumber('document')->name('archive');
        });
    });

    // 2.11 · Fase 8: WhatsApp
    Route::prefix('integraciones/whatsapp')->name('integrations.whatsapp')->middleware('permission:integrations.manage')->group(function () {
        $w = \App\Http\Controllers\Messaging\WhatsAppController::class;
        Route::get('/', [$w, 'settings'])->name('');
        Route::put('/', [$w, 'update'])->name('.update');
        Route::put('/plantillas', [$w, 'templates'])->name('.templates');
        Route::post('/probar', [$w, 'test'])->middleware('throttle:6,1,whatsapp-test')->name('.test');
    });
    Route::post('/ordenes/{order}/whatsapp', [\App\Http\Controllers\Messaging\WhatsAppController::class, 'order'])
        ->whereNumber('order')->middleware(['permission:orders.view', 'throttle:30,1,whatsapp-order'])->name('orders.whatsapp');

    // 2.11 · Fase 10: administración del sitio y solicitudes
    Route::prefix('sitio-admin')->name('site.')->group(function () {
        $a = \App\Http\Controllers\Site\SiteAdminController::class;
        Route::middleware('permission:site.requests')->group(function () use ($a) {
            Route::get('/solicitudes', [$a, 'requests'])->name('requests.index');
            Route::get('/solicitudes/{siteRequest}', [$a, 'show'])->whereNumber('siteRequest')->name('requests.show');
            Route::put('/solicitudes/{siteRequest}', [$a, 'update'])->whereNumber('siteRequest')->name('requests.update');
            Route::post('/solicitudes/{siteRequest}/whatsapp', [\App\Http\Controllers\Messaging\WhatsAppController::class, 'siteRequest'])
                ->whereNumber('siteRequest')->middleware('throttle:30,1,whatsapp-site')->name('requests.whatsapp');
        });
        Route::middleware('permission:site.manage')->group(function () use ($a) {
            Route::get('/contenido', [$a, 'settings'])->name('admin.settings');
            Route::put('/contenido', [$a, 'saveSettings'])->name('admin.settings.update');
        });
    });

    // 2.11 · Fase 9: migración del portal anterior
    Route::middleware('permission:migration.run')->group(function () {
        Route::get('/migracion', [\App\Http\Controllers\Migration\MigrationController::class, 'index'])->name('migration.index');
        // 2.15 · lista para producción (solo lectura)
        Route::get('/produccion', \App\Http\Controllers\Admin\ReadinessController::class)->name('admin.readiness');
        Route::post('/migracion', [\App\Http\Controllers\Migration\MigrationController::class, 'run'])->middleware('throttle:10,1,migration')->name('migration.run');
        Route::get('/migracion/sicf/{what}', [\App\Http\Controllers\Migration\MigrationController::class, 'export'])->whereIn('what', ['nomina', 'cierres'])->name('migration.export');
    });

    // 2.10 · Mapa FTTH
    Route::prefix('ftth')->name('ftth.')->group(function () {
        $m = \App\Http\Controllers\Ftth\FtthController::class;
        $n = \App\Http\Controllers\Ftth\NetworkController::class;
        // 2.38 · reportes FTTH de los técnicos (desde la factibilidad en la app)
        Route::middleware('permission:ftth.reports')->group(function () {
            $fr = \App\Http\Controllers\Ftth\FtthReportController::class;
            Route::get('/reportes', [$fr, 'index'])->name('reports');
            Route::get('/reportes/{report}', [$fr, 'show'])->whereNumber('report')->name('reports.show');
            Route::get('/reportes/{report}/foto', [$fr, 'photo'])->whereNumber('report')->name('reports.photo');
            Route::put('/reportes/{report}/aprobar', [$fr, 'approve'])->whereNumber('report')->name('reports.approve');
            Route::put('/reportes/{report}/rechazar', [$fr, 'reject'])->whereNumber('report')->name('reports.reject');
        });
        // 2.35 · revisiones de cajas NAP hechas por los técnicos al cerrar órdenes (diferencias con lo registrado)
        Route::middleware('permission:ftth.manage')->group(function () {
            $nc = \App\Http\Controllers\Ftth\NapCheckController::class;
            Route::get('/revisiones-nap', [$nc, 'index'])->name('nap-checks');
            Route::put('/revisiones-nap/{check}/resuelta', [$nc, 'resolve'])->whereNumber('check')->name('nap-checks.resolve');
            Route::put('/puertos/{port}/liberar', [$nc, 'release'])->whereNumber('port')->name('ports.release');
        });
        // 2.27 · Dashboard FTTH (documentación + registro en la red)
        $d = \App\Http\Controllers\Ftth\FtthDashboardController::class;
        // 2.28 · solo superusuarios y gerencia (ftth.dashboard); 2.53 · solo superusuarios
        Route::middleware(['permission:ftth.dashboard', 'superuser'])->group(function () use ($d) {
            Route::get('/dashboard', [$d, 'index'])->name('dashboard');
            Route::get('/dashboard/datos', [$d, 'data'])->middleware('throttle:60,1,ftth-dashboard')->name('dashboard.data');
        });
        // 2.25 · documentación de la red (2.27: la portada es el Dashboard FTTH; 2.28: solo gerencia)
        Route::middleware(['permission:ftth.dashboard', 'superuser'])->group(function () use ($n) {
            Route::get('/documentacion', fn () => redirect()->route('ftth.dashboard'))->name('docs');
            Route::get('/documentacion/despliegues', [$n, 'docs'])->name('docs.manage');
            Route::get('/documentacion/{project}', [$n, 'project'])->where('project', 'red|[0-9]+')->name('docs.project');
            Route::get('/documentacion/{project}/diagrama.svg', [$n, 'diagramSvg'])->where('project', 'red|[0-9]+')->name('docs.diagram');
        });
        Route::get('/fotos/{photo}', [$n, 'photo'])->whereNumber('photo')->middleware('permission:ftth.view|ftth.dashboard')->name('photos.show');
        // registro en campo: también técnicos con ftth.register (solo agregar, sin editar ni borrar)
        Route::middleware('permission:ftth.manage|ftth.register')->group(function () use ($n, $m) {
            Route::get('/registrar', [$n, 'editor'])->name('register');
            Route::get('/registrar/red', [$m, 'data'])->name('register.data');
            Route::post('/registrar', [$n, 'register'])->middleware('throttle:120,1,ftth-register')->name('register.store');
            // 2.26 · editor: popup, mover, quitar (ftth.register solo lo suyo) y modo grabar
            Route::post('/registrar/lote', [$n, 'registerBatch'])->middleware('throttle:30,1,ftth-register-batch')->name('register.batch');
            Route::get('/registrar/elementos/{element}', [$n, 'element'])->whereNumber('element')->name('register.element');
            Route::put('/registrar/elementos/{element}', [$n, 'updateElement'])->whereNumber('element')->name('register.update');
            Route::put('/registrar/elementos/{element}/mover', [$n, 'moveElement'])->whereNumber('element')->name('register.move');
            Route::post('/registrar/conectar', [$n, 'connect'])->middleware('throttle:120,1,ftth-register')->name('register.connect');   // 2.53
            Route::delete('/registrar/elementos/{element}', [$n, 'destroyElement'])->whereNumber('element')->name('register.destroy');
            Route::post('/elementos/{element}/fotos', [$n, 'storePhoto'])->whereNumber('element')->middleware('throttle:60,1,ftth-photo')->name('photos.store');
        });
        Route::middleware('permission:ftth.manage')->group(function () use ($n) {
            Route::delete('/fotos/{photo}', [$n, 'destroyPhoto'])->whereNumber('photo')->name('photos.destroy');
            Route::put('/hilos/{strand}', [$n, 'strand'])->whereNumber('strand')->name('strands.update');
            Route::post('/elementos/{element}/empalmes', [$n, 'storeSplice'])->whereNumber('element')->name('splices.store');
            Route::post('/elementos/{element}/empalmes/derivar', [$n, 'deriveSplices'])->whereNumber('element')->name('splices.derive');
            Route::delete('/empalmes/{splice}', [$n, 'destroySplice'])->whereNumber('splice')->name('splices.destroy');
            Route::post('/despliegues', [$n, 'storeProject'])->name('projects.store');
            Route::put('/despliegues/{project}', [$n, 'updateProject'])->whereNumber('project')->name('projects.update');
            Route::put('/despliegues/{project}/elementos', [$n, 'assign'])->whereNumber('project')->name('projects.assign');
        });
        // 2.28 · «Elementos y Recorridos FTTH» (carpeta de Mapa FTTH) y «Mapeo de elementos FTTH» (app)
        $sv = \App\Http\Controllers\Ftth\FtthSurveyController::class;
        Route::middleware('permission:ftth.view|ftth.survey|ftth.dashboard')->group(function () use ($sv) {
            Route::get('/recorridos', [$sv, 'index'])->name('surveys.index');
            Route::get('/recorridos/{survey}', [$sv, 'show'])->whereNumber('survey')->name('surveys.show');
            Route::get('/recorridos/{survey}/{format}', [$sv, 'download'])->whereNumber('survey')->whereIn('format', ['kmz', 'kml', 'csv', 'pdf'])->name('surveys.download');
            Route::delete('/recorridos/{survey}', [$sv, 'destroy'])->whereNumber('survey')->name('surveys.destroy');
        });
        Route::middleware('permission:ftth.survey')->group(function () use ($sv) {
            Route::get('/mapeo', [$sv, 'mapeo'])->name('surveys.mapeo');
            Route::post('/recorridos', [$sv, 'store'])->middleware('throttle:20,1,ftth-survey')->name('surveys.store');
        });
        Route::post('/recorridos/{survey}/red', [$sv, 'import'])->whereNumber('survey')->middleware('permission:ftth.manage')->name('surveys.import');
        Route::middleware('permission:ftth.view')->group(function () use ($m) {
            Route::get('/', [$m, 'map'])->name('map');
            Route::get('/datos', [$m, 'data'])->name('data');
            Route::get('/factibilidad', [$m, 'feasibility'])->middleware('throttle:60,1,ftth-feasibility')->name('feasibility');
            // 2.32 · NAP cerca de un punto (botón «Ubicación» del lanzador Kamsys MDM → Mapa FTTH de la app)
            Route::get('/cerca', [$m, 'near'])->middleware('throttle:60,1,ftth-near')->name('near');
            Route::get('/elementos', [$m, 'index'])->name('elements.index');
            Route::get('/elementos/{element}', [$m, 'show'])->whereNumber('element')->name('elements.show');
        });
        Route::middleware('permission:ftth.manage')->group(function () use ($m) {
            Route::get('/elementos/nuevo', [$m, 'create'])->name('elements.create');
            Route::post('/elementos', [$m, 'store'])->name('elements.store');
            Route::get('/elementos/{element}/editar', [$m, 'edit'])->whereNumber('element')->name('elements.edit');
            Route::put('/elementos/{element}', [$m, 'update'])->whereNumber('element')->name('elements.update');
            Route::delete('/elementos/{element}', [$m, 'destroy'])->whereNumber('element')->name('elements.destroy');
            Route::post('/elementos/{element}/puertos', [$m, 'connect'])->whereNumber('element')->name('ports.connect');
            Route::put('/puertos/{port}/liberar', [$m, 'release'])->whereNumber('port')->name('ports.release');
        });
        Route::middleware('permission:ftth.import')->group(function () use ($m) {
            Route::get('/ajustes', [$m, 'settings'])->name('settings');
            Route::put('/ajustes', [$m, 'saveSettings'])->name('settings.update');
            Route::put('/ajustes/puertos', [$m, 'bulkPorts'])->name('settings.ports');
            Route::put('/capas/{layer}', [$m, 'layer'])->whereNumber('layer')->name('layers.update');
            Route::delete('/capas/{layer}', [$m, 'destroyLayer'])->whereNumber('layer')->name('layers.destroy');
            Route::post('/importar', [$m, 'upload'])->middleware('throttle:20,1,ftth-import')->name('import.upload');
            Route::get('/importar/{token}', [$m, 'preview'])->whereUuid('token')->name('import.preview');
            Route::post('/importar/{token}', [$m, 'import'])->whereUuid('token')->name('import.confirm');
            // 2.16 · expediente técnico para el INDOTEL
            Route::get('/expediente', [\App\Http\Controllers\Ftth\DossierController::class, 'show'])->name('dossier');
            Route::put('/expediente', [\App\Http\Controllers\Ftth\DossierController::class, 'save'])->name('dossier.save');
            Route::get('/expediente/descargar', [\App\Http\Controllers\Ftth\DossierController::class, 'download'])->middleware('throttle:10,1,ftth-dossier')->name('dossier.download');
        });
    });

    // 2.7 · Mi asistencia (todo usuario con ficha)
    Route::get('/cuenta/asistencia', [\App\Http\Controllers\SelfService\MyAttendanceController::class, 'index'])->name('account.attendance');
    Route::post('/cuenta/asistencia', [\App\Http\Controllers\SelfService\MyAttendanceController::class, 'store'])->middleware('throttle:10,1,web-attendance')->name('account.attendance.mark');
    // 2.22 · aviso de ponche tarde: el técnico lo marca como leído
    Route::put('/cuenta/aviso-ponche/{warning}', [\App\Http\Controllers\SelfService\MyAttendanceController::class, 'acknowledge'])->whereNumber('warning')->name('account.late-punch.ack');

    // 2.15 · recorrido del técnico (mapa por tiempo, paradas, visita guiada KML y video)
    Route::get('/personal/empleados/{employee}/recorrido', \App\Http\Controllers\Tracking\RouteController::class)
        ->whereNumber('employee')->middleware('permission:locations.view')->name('people.employees.route');

    // 2.7 · Personal → Asistencia y Desempeño
    Route::prefix('personal/asistencia')->name('attendance.')->group(function () {
        $c = \App\Http\Controllers\Attendance\AttendanceController::class;
        $s = \App\Http\Controllers\Attendance\AttendanceSettingsController::class;
        Route::middleware('permission:attendance.view')->group(function () use ($c) {
            Route::get('/', [$c, 'today'])->name('today');
            Route::get('/mes', [$c, 'month'])->name('month');
            Route::get('/empleado/{employee}', [$c, 'employee'])->whereNumber('employee')->name('employee');
            Route::get('/marcaje/{mark}/foto', [$c, 'photo'])->whereNumber('mark')->name('photo');
        });
        // 2.15 · la secretaría registra (queda por aprobar); gerencia, encargado/a o superusuario aprueban
        Route::middleware('permission:attendance.manage|attendance.register')->group(function () use ($c) {
            Route::post('/empleado/{employee}/manual', [$c, 'manual'])->whereNumber('employee')->name('manual');
            Route::get('/registrar', [$c, 'registerForm'])->name('register');
            Route::post('/registrar', [$c, 'register'])->name('register.store');
        });
        Route::middleware('permission:attendance.approve')->group(function () use ($c) {
            Route::get('/por-aprobar', [$c, 'pending'])->name('pending');
            Route::put('/marcaje/{mark}/revisar', [$c, 'review'])->whereNumber('mark')->name('review');
            Route::post('/por-aprobar/todo', [$c, 'approveAll'])->name('approve-all');
        });
        Route::middleware('permission:attendance.manage')->group(function () use ($c, $s) {
            Route::put('/marcaje/{mark}/anular', [$c, 'void'])->whereNumber('mark')->name('void');
            Route::get('/configuracion', [$s, 'edit'])->name('settings');
            Route::put('/configuracion', [$s, 'update'])->name('settings.update');
            Route::post('/horarios', [$s, 'schedule'])->name('schedules.store');
            Route::put('/horarios/{schedule}', [$s, 'schedule'])->whereNumber('schedule')->name('schedules.update');
            Route::post('/feriados', [$s, 'holiday'])->name('holidays.store');
            Route::delete('/feriados/{holiday}', [$s, 'deleteHoliday'])->whereNumber('holiday')->name('holidays.destroy');
            Route::put('/empleados', [$s, 'employees'])->name('employees.update');
            Route::post('/importar', [$s, 'import'])->name('import');
            Route::put('/ponchador', [$s, 'clock'])->name('clock.update');
        });
    });
    Route::get('/personal/desempeno', \App\Http\Controllers\Attendance\PerformanceController::class)->middleware('permission:performance.view')->name('performance');
    Route::get('/personal/desempeno/{employee}/encuestas', [\App\Http\Controllers\Attendance\PerformanceController::class, 'surveys'])   // 2.50
        ->whereNumber('employee')->middleware('permission:performance.view')->name('performance.surveys');

    Route::prefix('incidentes')->name('incidents.')->group(function () {
        $i = \App\Http\Controllers\SelfService\IncidentController::class;
        Route::get('/', [$i, 'index'])->middleware('permission:incidents.view|incidents.view_sensitive')->name('index');
        Route::get('/mios', [$i, 'mine'])->name('mine');
        Route::get('/nuevo', [$i, 'create'])->name('create');
        Route::post('/', [$i, 'store'])->middleware('throttle:20,1,web-incident')->name('store');
        Route::where(['incident' => '[0-9]+'])->group(function () use ($i) {
            Route::get('/{incident}', [$i, 'show'])->name('show');
            Route::post('/{incident}/comentarios', [$i, 'comment'])->middleware('throttle:30,1,web-incident-comment')->name('comment');
            Route::put('/{incident}/estado', [$i, 'status'])->middleware('permission:incidents.view|incidents.view_sensitive')->name('status');
            Route::get('/{incident}/archivos/{file}', [$i, 'file'])->whereNumber('file')->name('file');
        });
    });

    Route::post('/ubicacion', [LocationController::class, 'store'])->middleware(['permission:orders.own', 'throttle:30,1'])->name('location.store');

    // Fase 2 · Personal
    Route::prefix('personal')->name('people.')->group(function () {
        // 2.29 · comprobantes de pago de todos los empleados (superusuarios y gerencia con el permiso)
        Route::middleware(['permission:payroll.payslips', 'throttle:60,1,payroll-payslips'])->group(function () {
            $ps = \App\Http\Controllers\People\EmployeePayslipController::class;
            Route::get('/comprobantes', [$ps, 'index'])->name('payslips.index');
            Route::get('/comprobantes/imprimir', [$ps, 'batch'])->name('payslips.batch');
            Route::get('/empleados/{employee}/comprobantes', [$ps, 'employee'])->whereNumber('employee')->name('payslips.employee');
            Route::get('/empleados/{employee}/comprobantes/{payslip}', [$ps, 'show'])->whereNumber(['employee', 'payslip'])->name('payslips.show');
            Route::get('/empleados/{employee}/comprobantes/anterior/{entry}', [$ps, 'legacy'])->whereNumber(['employee', 'entry'])->name('payslips.legacy');
            // 2.39 · PDF electrónico (QR) y envío por correo, individual y masivo
            Route::get('/empleados/{employee}/comprobantes/{payslip}/pdf', [$ps, 'pdf'])->whereNumber(['employee', 'payslip'])->name('payslips.pdf');
            Route::post('/empleados/{employee}/comprobantes/{source}/{ref}/correo', [$ps, 'send'])->whereNumber(['employee', 'ref'])->whereIn('source', ['sicf', 'anterior', 'vacaciones'])
                ->middleware('throttle:30,1,payslip-mail')->name('payslips.send');
            Route::post('/comprobantes/correo', [$ps, 'sendBatch'])->middleware('throttle:6,1,payslip-mail-batch')->name('payslips.send-batch');
        });
        // 2.47 · perfiles de puesto (modelo de cada posición)
        Route::middleware('permission:positions.view')->group(function () {
            $jp = \App\Http\Controllers\People\JobPositionController::class;
            Route::get('/puestos', [$jp, 'index'])->name('positions.index');
            Route::get('/puestos/{position}', [$jp, 'show'])->whereNumber('position')->name('positions.show');
            Route::get('/puestos/{position}/anuncio', [$jp, 'ad'])->whereNumber('position')->name('positions.ad');   // 2.50
        });
        Route::middleware('permission:positions.manage')->group(function () {
            $jp = \App\Http\Controllers\People\JobPositionController::class;
            Route::post('/puestos/importar', [$jp, 'import'])->name('positions.import');
            Route::post('/puestos/{position}/activo', [$jp, 'toggle'])->whereNumber('position')->name('positions.toggle');
            Route::post('/puestos/{position}/reclutamiento', [$jp, 'loadRecruitment'])->whereNumber('position')->name('positions.recruitment');   // 2.50
            Route::delete('/puestos/{position}/reclutamiento', [$jp, 'removeRecruitment'])->whereNumber('position')->name('positions.recruitment.remove');
            Route::get('/puestos/{position}/reclutamiento.json', [$jp, 'downloadRecruitment'])->whereNumber('position')->name('positions.recruitment.download');
            Route::put('/empleados/{employee}/puesto', [$jp, 'assign'])->whereNumber('employee')->name('employees.position');
        });
        Route::middleware('permission:employees.view')->group(function () {
            Route::get('/empleados', [EmployeeController::class, 'index'])->name('employees.index');
            Route::get('/empleados/{employee}', [EmployeeController::class, 'show'])->whereNumber('employee')->name('employees.show');
            // 2.46 · perfil de estilo de trabajo: verificación y seguimiento
            Route::post('/empleados/{employee}/perfil/{profile}/verificar', [\App\Http\Controllers\People\WorkProfileController::class, 'verify'])->whereNumber(['employee', 'profile'])
                ->middleware('permission:employees.work_profile')->name('employees.profile.verify');
            Route::post('/empleados/{employee}/perfil/{profile}/seguimiento', [\App\Http\Controllers\People\WorkProfileController::class, 'note'])->whereNumber(['employee', 'profile'])
                ->middleware('permission:employees.work_profile')->name('employees.profile.note');
        });
        // 2.49 · acceso facial: registro del rostro con consentimiento firmado
        Route::middleware('permission:face.manage')->group(function () {
            $fp = \App\Http\Controllers\People\FaceProfileController::class;
            Route::get('/empleados/{employee}/rostro/consentimiento', [$fp, 'consent'])->whereNumber('employee')->name('employees.face.consent');
            Route::post('/empleados/{employee}/rostro', [$fp, 'enroll'])->whereNumber('employee')->middleware('throttle:20,1,face-enroll')->name('employees.face.enroll');
            Route::put('/empleados/{employee}/rostro', [$fp, 'update'])->whereNumber('employee')->name('employees.face.update');
            Route::delete('/empleados/{employee}/rostro', [$fp, 'destroy'])->whereNumber('employee')->name('employees.face.destroy');
            Route::get('/empleados/{employee}/rostro/foto/{n}', [$fp, 'photo'])->whereNumber(['employee', 'n'])->name('employees.face.photo');
        });
        Route::middleware('permission:employees.manage')->group(function () {
            Route::get('/empleados/nuevo', [EmployeeController::class, 'create'])->name('employees.create');
            Route::post('/empleados', [EmployeeController::class, 'store'])->name('employees.store');
            Route::put('/empleados/{employee}', [EmployeeController::class, 'update'])->name('employees.update');
            Route::put('/empleados/{employee}/estado', [EmployeeController::class, 'status'])->name('employees.status');
            Route::post('/empleados/enlazar-sicf', [EmployeeController::class, 'linkSicf'])->name('employees.sicf-link');
            // 2.56 · importar empleados del SICF (y crear sus usuarios)
            Route::get('/empleados/importar-sicf', [\App\Http\Controllers\People\SicfImportController::class, 'index'])->name('employees.sicf-import');
            Route::post('/empleados/importar-sicf', [\App\Http\Controllers\People\SicfImportController::class, 'store'])->name('employees.sicf-import.store');
            Route::post('/empleados/{employee}/enlazar-sicf', [EmployeeController::class, 'linkSicfOne'])->name('employees.sicf-link-one');
            Route::delete('/empleados/{employee}/pin', [EmployeeController::class, 'clearPin'])->name('employees.pin.clear');
            Route::put('/empleados/{employee}/usuario', [EmployeeController::class, 'linkUser'])->middleware('permission:users.manage')->name('employees.user');
        });
    });

    Route::prefix('personal/solicitudes')->name('people.leave.')->middleware('permission:leave.approve')->group(function () {
        Route::get('/', [\App\Http\Controllers\SelfService\LeaveAdminController::class, 'index'])->name('index');
        Route::put('/{leave}', [\App\Http\Controllers\SelfService\LeaveAdminController::class, 'decide'])->whereNumber('leave')->name('decide');
        Route::put('/{leave}/fechas', [\App\Http\Controllers\SelfService\LeaveAdminController::class, 'reschedule'])->whereNumber('leave')->middleware('permission:leave.edit')->name('reschedule');
        Route::get('/{leave}/carta/{kind}', [\App\Http\Controllers\SelfService\LeaveLetterController::class, 'office'])
            ->whereNumber('leave')->whereIn('kind', ['solicitud', 'respuesta'])->name('letter');
    });

    // Fase 3 · Órdenes de trabajo (tickets de DomISP)
    Route::prefix('ordenes')->name('orders.')->group(function () {
        Route::get('/', [WorkOrderController::class, 'index'])->middleware('permission:orders.view')->name('index');
        Route::get('/mias', [WorkOrderController::class, 'mine'])->middleware('permission:orders.own')->name('mine');
        Route::post('/sincronizar', [WorkOrderController::class, 'sync'])->middleware('permission:orders.manage')->name('sync');
        Route::get('/alertas', [WorkOrderController::class, 'alerts'])->middleware('permission:orders.manage')->name('alerts');
        // 2.34 · tablero en vivo de las órdenes en ejecución
        Route::get('/tablero', [\App\Http\Controllers\Orders\OrderBoardController::class, 'index'])->middleware('permission:orders.view')->name('board');
        Route::get('/tablero/datos', [\App\Http\Controllers\Orders\OrderBoardController::class, 'data'])->middleware('permission:orders.view')->name('board.data');
        // 2.33 · brigadas del día
        Route::middleware('permission:orders.manage')->group(function () {
            Route::get('/brigadas', [\App\Http\Controllers\Orders\BrigadeController::class, 'index'])->name('brigades');
            Route::put('/brigadas', [\App\Http\Controllers\Orders\BrigadeController::class, 'save'])->name('brigades.save');
            Route::post('/brigadas/copiar', [\App\Http\Controllers\Orders\BrigadeController::class, 'copy'])->name('brigades.copy');
        });
        Route::get('/clientes/{nic}/documentos', [\App\Http\Controllers\Orders\ServiceDocumentController::class, 'client'])
            ->where('nic', '[A-Za-z0-9._-]{1,60}')->middleware('permission:orders.view')->name('client-documents');   // 2.52
        Route::middleware('permission:orders.view|orders.own')->where(['order' => '[0-9]+'])->group(function () {
            Route::get('/{order}', [WorkOrderController::class, 'show'])->name('show');
            Route::get('/{order}/evidencias/{evidence}', [WorkOrderController::class, 'downloadEvidence'])->whereNumber('evidence')->name('evidence.show');
            Route::put('/{order}/avance', [WorkOrderController::class, 'advance'])->name('advance');
            Route::put('/{order}/completar', [WorkOrderController::class, 'complete'])->name('complete');
            Route::put('/{order}/posponer', [WorkOrderController::class, 'postpone'])->name('postpone');
            Route::post('/{order}/evidencias', [WorkOrderController::class, 'evidence'])->name('evidence');
            Route::put('/{order}/evidencias-listas', [WorkOrderController::class, 'confirmEvidence'])->name('evidence.confirm');
            Route::put('/{order}/que-se-hizo', [WorkOrderController::class, 'saveResolution'])->name('resolution');
            Route::put('/{order}/reanudar', [WorkOrderController::class, 'resume'])->name('resume');
            // 2.32 · firma del cliente
            Route::post('/{order}/firma', [WorkOrderController::class, 'signature'])->name('signature');
            Route::put('/{order}/cliente-ausente', [WorkOrderController::class, 'clientAbsent'])->name('client-absent');
            Route::get('/{order}/firma', [WorkOrderController::class, 'signatureImage'])->name('signature.show');
            Route::get('/{order}/constancia', [WorkOrderController::class, 'receipt'])->name('receipt');
            // 2.52 · contrato (instalación) u hoja de servicio técnico (soporte)
            Route::get('/{order}/documento', [\App\Http\Controllers\Orders\ServiceDocumentController::class, 'edit'])->name('document');
            Route::put('/{order}/documento', [\App\Http\Controllers\Orders\ServiceDocumentController::class, 'update'])->name('document.update');
            Route::get('/{order}/documento.pdf', [\App\Http\Controllers\Orders\ServiceDocumentController::class, 'pdf'])->name('document.pdf');
            Route::post('/{order}/documento/enviar', [\App\Http\Controllers\Orders\ServiceDocumentController::class, 'send'])->name('document.send');
            // 2.10 · NAP y puerto del cliente
            Route::put('/{order}/ftth', [\App\Http\Controllers\Ftth\OrderFtthController::class, 'connect'])->name('ftth.connect');
            Route::put('/{order}/ftth/liberar', [\App\Http\Controllers\Ftth\OrderFtthController::class, 'release'])->name('ftth.release');
            // 2.35 · actualizar la caja NAP al cerrar la orden
            Route::post('/{order}/caja-nap', [\App\Http\Controllers\Ftth\NapCheckController::class, 'store'])->name('nap-check');
        });
        Route::middleware('permission:orders.manage')->where(['order' => '[0-9]+'])->group(function () {
            Route::put('/{order}/asignar', [WorkOrderController::class, 'assign'])->name('assign');
            Route::post('/{order}/notas', [WorkOrderController::class, 'note'])->name('note');
            Route::put('/{order}/cancelar', [WorkOrderController::class, 'cancel'])->name('cancel');
            Route::post('/{order}/cerrar-en-domisp', [WorkOrderController::class, 'retryClose'])->name('retry-close');
            Route::put('/{order}/aprobar-sin-firma', [WorkOrderController::class, 'approveNoSignature'])->name('approve-no-signature');
            Route::post('/{order}/encuesta', [WorkOrderController::class, 'survey'])->name('survey');
            Route::post('/{order}/cerrar', [WorkOrderController::class, 'close'])->middleware('permission:orders.close')->name('close');
        });
    });

    Route::prefix('integraciones/domisp')->middleware('permission:integrations.manage')->group(function () {
        Route::get('/', [DomispSettingsController::class, 'edit'])->name('integrations.domisp');
        Route::put('/', [DomispSettingsController::class, 'update'])->name('integrations.domisp.update');
        Route::post('/probar', [DomispSettingsController::class, 'test'])->name('integrations.domisp.test');
        Route::put('/personal', [DomispSettingsController::class, 'mapStaff'])->name('integrations.domisp.staff');
    });

    // 2.39 · Servidor de correo (SMTP) para comprobantes de pago, cierres y avisos
    Route::prefix('integraciones/correo')->name('integrations.mail')->middleware('permission:integrations.manage')->group(function () {
        $m = \App\Http\Controllers\Messaging\MailSettingsController::class;
        Route::get('/', [$m, 'edit'])->name('');
        Route::put('/', [$m, 'update'])->name('.update');
        Route::post('/probar', [$m, 'test'])->middleware('throttle:6,1,mail-test')->name('.test');
    });

    Route::prefix('admin')->name('admin.')->group(function () {
        // 2.30 · Configuraciones: todo lo configurable en un solo lugar (cada parte con su permiso)
        Route::get('/configuraciones', [\App\Http\Controllers\Admin\SettingsController::class, 'index'])->name('settings');
        Route::middleware('permission:attendance.manage')->group(function () {
            Route::get('/configuraciones/apertura-de-turno', [\App\Http\Controllers\Admin\SettingsController::class, 'shift'])->name('settings.shift');
            Route::put('/configuraciones/apertura-de-turno', [\App\Http\Controllers\Admin\SettingsController::class, 'updateShift'])->name('settings.shift.update');
        });
        // 2.32 · Órdenes y SLA: alerta «sin salir», recordatorios, horario laboral y firma del cliente por tipo
        Route::middleware('permission:integrations.manage')->group(function () {
            Route::get('/configuraciones/ordenes', [\App\Http\Controllers\Admin\SettingsController::class, 'orders'])->name('settings.orders');
            Route::put('/configuraciones/ordenes', [\App\Http\Controllers\Admin\SettingsController::class, 'updateOrders'])->name('settings.orders.update');
            // 2.52 · datos de la empresa para contratos y hojas de servicio, y catálogo de planes
            Route::get('/configuraciones/empresa', [\App\Http\Controllers\Admin\SettingsController::class, 'company'])->name('settings.company');
            Route::put('/configuraciones/empresa', [\App\Http\Controllers\Admin\SettingsController::class, 'updateCompany'])->name('settings.company.update');
        });
        Route::middleware('permission:users.view')->group(function () {
            Route::get('/usuarios', [UserController::class, 'index'])->name('users.index');
            Route::get('/usuarios/{user}', [UserController::class, 'edit'])->whereNumber('user')->name('users.edit');
        });
        Route::middleware('permission:users.manage')->group(function () {
            Route::get('/usuarios/nuevo', [UserController::class, 'create'])->name('users.create');
            Route::post('/usuarios', [UserController::class, 'store'])->name('users.store');
            Route::put('/usuarios/{user}', [UserController::class, 'update'])->name('users.update');
            Route::put('/usuarios/{user}/estado', [UserController::class, 'status'])->name('users.status');
            // 2.14 · solo superusuario (lo exige el servicio)
            Route::put('/usuarios/{user}/cuenta', [UserController::class, 'account'])->name('users.account');
            Route::put('/usuarios/{user}/clave', [UserController::class, 'setPassword'])->name('users.set-password');
            Route::delete('/usuarios/{user}', [UserController::class, 'destroy'])->name('users.destroy');
            // 2.56 · eliminar desde la raíz (solo superusuario, doble confirmación)
            Route::get('/usuarios/{user}/eliminar-raiz', [\App\Http\Controllers\Admin\UserPurgeController::class, 'show'])->middleware('superuser')->name('users.purge');
            Route::delete('/usuarios/{user}/eliminar-raiz', [\App\Http\Controllers\Admin\UserPurgeController::class, 'destroy'])->middleware('superuser')->name('users.purge.destroy');
        });
        Route::put('/usuarios/{user}/contrasena', [UserController::class, 'resetPassword'])->middleware('permission:users.reset_password')->name('users.password');
        Route::middleware('permission:users.access')->group(function () {
            Route::put('/usuarios/{user}/roles', [UserController::class, 'roles'])->name('users.roles');
            Route::put('/usuarios/{user}/excepciones', [UserController::class, 'override'])->name('users.override');
        });
        Route::middleware('permission:roles.view')->group(function () {
            Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
            Route::get('/roles/{role}', [RoleController::class, 'edit'])->name('roles.edit');
        });
        Route::put('/roles/{role}', [RoleController::class, 'update'])->middleware('permission:roles.manage')->name('roles.update');
        Route::get('/dispositivos', [\App\Http\Controllers\Admin\DeviceController::class, 'index'])->middleware('permission:users.view')->name('devices.index');
        Route::put('/dispositivos/{device}', [\App\Http\Controllers\Admin\DeviceController::class, 'revoke'])->middleware('permission:users.manage')->name('devices.revoke');
        Route::get('/auditoria', [AuditController::class, 'index'])->middleware('permission:audit.view')->name('audit.index');
        Route::get('/accesos', [AuditController::class, 'access'])->middleware('permission:audit.view')->name('audit.access');
    });
});
