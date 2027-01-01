<?php

use App\Http\Controllers\Api\EmployeeApiController;
use App\Http\Controllers\Api\PingController;
use Illuminate\Support\Facades\Route;

// API de integración con el SICF-RD (prefijo /api por defecto de Laravel → /portal/api/v1/...)
// Contrato: INTEGRACION_SICF.md
Route::prefix('v1')->middleware('signed.integration')->group(function () {
    Route::get('/ping', PingController::class)->name('api.ping');
    Route::get('/employees', [EmployeeApiController::class, 'index'])->name('api.employees.index');
    Route::get('/employees/by-document/{document}', [EmployeeApiController::class, 'byDocument'])->name('api.employees.by-document');
    Route::put('/employees/{employee}/sicf-link', [EmployeeApiController::class, 'linkSicf'])->whereNumber('employee')->name('api.employees.sicf-link');
    // 2.6 · permisos y vacaciones aprobados, para la nómina del SICF
    Route::get('/leave-requests', \App\Http\Controllers\Api\LeaveApiController::class)->name('api.leave-requests');
    // 2.9 · gastos de flotilla aprobados, para contabilizarlos en el SICF
    // 2.14 · cierres diarios de caja para el SICF (control y conciliación)
    Route::get('/daily-closings', [\App\Http\Controllers\Api\DailyClosingApiController::class, 'index'])->name('api.daily-closings');
    Route::put('/daily-closings/{date}/sicf', [\App\Http\Controllers\Api\DailyClosingApiController::class, 'markSynced'])
        ->where('date', '\d{4}-\d{2}-\d{2}')->name('api.daily-closings.sicf');
    Route::get('/fleet-expenses', [\App\Http\Controllers\Api\FleetExpenseApiController::class, 'index'])->name('api.fleet-expenses');
    Route::put('/fleet-expenses/{type}/{id}/sicf', [\App\Http\Controllers\Api\FleetExpenseApiController::class, 'markSynced'])
        ->whereIn('type', ['combustible', 'mantenimiento'])->whereNumber('id')->name('api.fleet-expenses.sicf');
});

// Fase 4 · App Android de técnicos: /portal/api/mobile/v1/... (token «Bearer kn_…»)
Route::prefix('mobile/v1')->name('mobile.')->middleware(\App\Http\Middleware\ForceJson::class)->group(function () {
    Route::post('/login', [\App\Http\Controllers\Mobile\MobileApiController::class, 'login'])->middleware('throttle:20,1')->name('login');
    // 2.49 · entrar con el rostro (desafío de 3 poses)
    Route::post('/face/challenge', [\App\Http\Controllers\Mobile\MobileApiController::class, 'faceChallenge'])->middleware('throttle:10,1,face-challenge')->name('face.challenge');
    Route::post('/face/login', [\App\Http\Controllers\Mobile\MobileApiController::class, 'faceLogin'])->middleware('throttle:10,1,face-login')->name('face.login');
    Route::middleware(['device', 'throttle:240,1'])->group(function () {
        $c = \App\Http\Controllers\Mobile\MobileApiController::class;
        Route::post('/logout', [$c, 'logout'])->name('logout');
        Route::post('/fleet/mdm', [\App\Http\Controllers\Fleet\FleetPhoneController::class, 'report'])->middleware('throttle:20,1,fleet-mdm')->name('fleet.mdm');   // 2.55
        Route::get('/me', [$c, 'me'])->name('me');
        // 2.25 · enlace de un solo uso para abrir el registro de la red (o la documentación) dentro de la app
        Route::post('/web-session', [\App\Http\Controllers\Mobile\MobileWebLoginController::class, 'link'])->middleware('throttle:20,1,app-web-session')->name('web-session');
        Route::put('/push-token', [$c, 'pushToken'])->name('push-token');
        Route::get('/orders', [$c, 'orders'])->name('orders');
        Route::get('/orders/{order}', [$c, 'order'])->whereNumber('order')->name('order');
        Route::post('/orders/{order}/steps', [$c, 'step'])->whereNumber('order')->name('step');
        Route::post('/orders/{order}/evidence', [$c, 'evidence'])->whereNumber('order')->name('evidence');
        Route::post('/orders/{order}/signature', [$c, 'signature'])->whereNumber('order')->name('signature');
        Route::get('/orders/{order}/document', [$c, 'document'])->whereNumber('order')->name('document');   // 2.52
        Route::put('/orders/{order}/document', [$c, 'saveDocument'])->whereNumber('order')->name('document.save');
        Route::get('/orders/{order}/document.pdf', [$c, 'documentPdf'])->whereNumber('order')->name('document.pdf');
        Route::get('/orders/{order}/nap-check', [$c, 'napCheck'])->whereNumber('order')->name('nap-check');
        Route::post('/orders/{order}/nap-check', [$c, 'saveNapCheck'])->whereNumber('order')->name('nap-check.save');
        Route::get('/orders/{order}/evidence/{evidence}', [$c, 'evidenceFile'])->whereNumber('order')->whereNumber('evidence')->name('evidence.file');
        Route::get('/orders/{order}/service', [$c, 'service'])->whereNumber('order')->name('service');
        Route::post('/locations', [$c, 'locations'])->name('locations');

        // 2.8 · Gestión de órdenes desde la app (solo superusuarios)
        Route::get('/technicians', [$c, 'technicians'])->name('technicians');
        Route::post('/orders/{order}/manage', [$c, 'manage'])->whereNumber('order')->name('orders.manage');

        // 2.10 · Red FTTH
        Route::get('/orders/{order}/ftth', [$c, 'orderFtth'])->whereNumber('order')->name('orders.ftth');
        Route::post('/orders/{order}/ftth', [$c, 'connectFtth'])->whereNumber('order')->middleware('throttle:30,1,app-ftth')->name('orders.ftth.connect');
        Route::get('/ftth/feasibility', [$c, 'feasibility'])->middleware('throttle:60,1,app-feasibility')->name('ftth.feasibility');
        // 2.38 · reporte FTTH del técnico
        $fr = \App\Http\Controllers\Mobile\MobileFtthReportController::class;
        Route::get('/ftth/naps/{element}/ports', [$fr, 'ports'])->whereNumber('element')->name('ftth.nap-ports');
        Route::post('/ftth/reports', [$fr, 'store'])->middleware('throttle:30,1,app-ftth-report')->name('ftth.reports.store');
        Route::get('/ftth/reports', [$fr, 'mine'])->name('ftth.reports.mine');

        // 2.42 · KN Chat
        $kc = \App\Http\Controllers\Mobile\MobileChatController::class;
        Route::get('/chat', [$kc, 'inbox'])->name('chat.inbox');
        Route::get('/chat/users', [$kc, 'users'])->name('chat.users');
        Route::post('/chat/direct', [$kc, 'direct'])->middleware('throttle:30,1,app-chat-direct')->name('chat.direct');
        Route::post('/chat/delivered', [$kc, 'delivered'])->name('chat.delivered');
        Route::get('/chat/order/{order}', [$kc, 'order'])->whereNumber('order')->name('chat.order');
        Route::get('/chat/{conversation}/messages', [$kc, 'messages'])->whereNumber('conversation')->name('chat.messages');
        Route::post('/chat/{conversation}/messages', [$kc, 'send'])->whereNumber('conversation')->middleware('throttle:120,1,app-chat-send')->name('chat.send');
        Route::post('/chat/{conversation}/read', [$kc, 'read'])->whereNumber('conversation')->name('chat.read');
        Route::put('/chat/{conversation}/mute', [$kc, 'mute'])->whereNumber('conversation')->name('chat.mute');
        Route::post('/chat/messages/{message}/retract', [$kc, 'retract'])->whereNumber('message')->name('chat.retract');
        Route::get('/chat/files/{message}', [$kc, 'file'])->whereNumber('message')->name('chat.file');

        // 2.6 · Mi cuenta
        $s = \App\Http\Controllers\Mobile\MobileSelfServiceController::class;
        Route::get('/profile', [$s, 'profile'])->name('profile');
        Route::post('/password', [$s, 'password'])->middleware('throttle:10,1,app-password')->name('password');
        Route::get('/payslips', [$s, 'payslips'])->name('payslips');
        Route::get('/payslips/{payslip}', [$s, 'payslip'])->whereNumber('payslip')->name('payslip');
        // 2.23 · volantes del portal anterior (los mismos que se ven en la web), en PDF
        Route::get('/payslips/legacy/{entry}/pdf', [$s, 'legacyPayslip'])->whereNumber('entry')->name('payslip.legacy');
        Route::get('/leave', [$s, 'leave'])->name('leave');
        Route::post('/leave', [$s, 'storeLeave'])->middleware('throttle:20,1,app-leave')->name('leave.store');
        Route::post('/leave/{leave}/cancel', [$s, 'cancelLeave'])->whereNumber('leave')->name('leave.cancel');
        Route::get('/incidents', [$s, 'incidents'])->name('incidents');
        Route::post('/incidents', [$s, 'storeIncident'])->middleware('throttle:20,1,app-incident')->name('incidents.store');
        Route::get('/incidents/{incident}', [$s, 'incident'])->whereNumber('incident')->name('incident');
        Route::post('/incidents/{incident}/comments', [$s, 'commentIncident'])->whereNumber('incident')->middleware('throttle:30,1,app-incident-comment')->name('incidents.comment');
        // 2.9 · Mi vehículo
        Route::get('/vehicle', [$s, 'vehicle'])->name('vehicle');
        Route::post('/vehicle/fuel', [$s, 'vehicleFuel'])->middleware('throttle:20,1,app-fuel')->name('vehicle.fuel');
        Route::post('/vehicle/fuel/read', [$s, 'vehicleFuelRead'])->middleware('throttle:10,1,app-fuel-read')->name('vehicle.fuel.read');
        Route::post('/vehicle/inspection', [$s, 'vehicleInspection'])->middleware('throttle:20,1,app-inspection')->name('vehicle.inspection');
        // 2.11 · Biblioteca
        Route::get('/library', [$s, 'library'])->name('library');
        Route::post('/library/{document}/ack', [$s, 'libraryAck'])->whereNumber('document')->middleware('throttle:30,1,app-library-ack')->name('library.ack');
        // 2.7 · Asistencia
        Route::get('/attendance', [$s, 'attendance'])->name('attendance');
        Route::post('/attendance', [$s, 'mark'])->middleware('throttle:10,1,app-attendance')->name('attendance.mark');
        // 2.33 · ponche del compañero (PIN + foto) y PIN propio
        Route::get('/attendance/partners', [$s, 'partners'])->name('attendance.partners');
        Route::post('/attendance/partner', [$s, 'markPartner'])->middleware('throttle:10,1,app-attendance-partner')->name('attendance.partner');
        Route::put('/attendance/pin', [$s, 'setPin'])->middleware('throttle:6,1,app-attendance-pin')->name('attendance.pin');
        // 2.22 · avisos de ponche tarde (bandera roja)
        Route::get('/late-punches', [$s, 'latePunches'])->name('late-punches');
        Route::post('/late-punches/{warning}/ack', [$s, 'latePunchAck'])->whereNumber('warning')->name('late-punches.ack');
        Route::get('/incidents/{incident}/files/{file}', [$s, 'incidentFile'])->whereNumber('incident')->whereNumber('file')->name('incidents.file');
        Route::get('/library/{document}/file', [$s, 'libraryFile'])->whereNumber('document')->name('library.file');
        // 2.24 · KB: imágenes y video de las guías
        Route::get('/library/{document}/asset/{asset}', [$s, 'libraryAsset'])->whereNumber(['document', 'asset'])->name('library.asset');
        Route::get('/library/{document}/video', [$s, 'libraryVideo'])->whereNumber('document')->name('library.video');
    });
});
