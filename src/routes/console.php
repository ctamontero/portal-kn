<?php

use Illuminate\Support\Facades\Schedule;

// Limpieza: peticiones de integración de más de 90 días (la auditoría nunca se borra).
Schedule::call(fn () => \Illuminate\Support\Facades\DB::table('integration_requests')
    ->where('received_at', '<', now()->subDays(90))->delete())->daily()->name('portalkn:prune-integration-requests');

// Fase 3: tickets de DomISP cada 5 minutos (si la integración está activa) y reintento de cierres.
Schedule::command('portalkn:domisp-sync')->everyFiveMinutes()->withoutOverlapping(10)
    ->when(fn () => \App\Models\IntegrationSetting::for('domisp')->is_enabled);

// Historial de sincronizaciones: se conservan 30 días.
Schedule::call(fn () => \App\Models\DomispSyncRun::where('started_at', '<', now()->subDays(30))->delete())
    ->daily()->name('portalkn:prune-domisp-runs');

// Ubicaciones de técnicos: se conservan los días configurados (90 por defecto).
Schedule::call(fn () => \App\Models\EmployeeLocation::where('recorded_at', '<', now()->subDays((int) config('portalkn.locations.retention_days', 90)))->delete())
    ->daily()->name('portalkn:prune-employee-locations');

// 2.11 · Enlace de fichas con el SICF por cédula (volantes de pago)
Schedule::command('portalkn:sicf-link')->dailyAt('06:10')->withoutOverlapping(10);

// 2.20 · Mantenimiento programado próximo o vencido: aviso a gerentes y superusuarios (app, WhatsApp, correo).
Schedule::command('portalkn:fleet-alerts')->dailyAt('07:35')->withoutOverlapping(10);
// 2.32 · Órdenes vencidas y asignadas sin salir: aviso al técnico cada N minutos (en horario laboral).
Schedule::command('portalkn:order-alerts')->everyMinute()->withoutOverlapping(5);

// 2.39 · Comprobantes de pago por correo que quedaron en cola (los envíos masivos salen al momento; esto es el respaldo)
Schedule::command('portalkn:payslip-mail')->everyMinute()->withoutOverlapping(30)
    ->when(fn () => \App\Models\PayslipMail::where('status', 'pending')->exists());

// 2.44 · Volantes de vacaciones: se envían por correo en cuanto la nómina aprueba el pago (sin esperar la quincena).
Schedule::command('portalkn:payslip-vacaciones')->everyFiveMinutes()->withoutOverlapping(10)
    ->when(fn () => \App\Integration\Mail\MailSettings::enabled());

// 2.45 · Evaluaciones de candidatos con el tiempo vencido: se cierran y se califican con lo respondido
Schedule::call(fn () => app(\App\Domain\Recruitment\Assessments::class)->expireOverdue())->everyMinute()->name('recruitment-expire')->withoutOverlapping(10)
    ->when(fn () => \App\Models\Recruitment\Assessment::where('status', 'started')->where('deadline_at', '<', now())->exists());

// 2.45 · Página pública de evaluación: enviar evaluaciones nuevas y recoger respuestas (sale del portal; no abre puertos)
Schedule::command('portalkn:recruitment-relay')->everyMinute()->withoutOverlapping(10)->when(fn () => \App\Domain\Recruitment\Relay::enabled()
    && \App\Models\Recruitment\Assessment::whereIn('relay_state', ['pending', 'pushed'])->exists());

// 2.51 · salida automática de los técnicos (L–V 6:10 p. m., sábado 1:10 p. m.; actúa solo después de la hora de corte)
Schedule::command('portalkn:auto-checkout')->everyMinute()->withoutOverlapping(5);
