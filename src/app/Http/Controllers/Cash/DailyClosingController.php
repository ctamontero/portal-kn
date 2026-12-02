<?php

namespace App\Http\Controllers\Cash;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cash\ClosingPdf;
use App\Domain\Cash\DailyClosingService;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Integration\WhatsApp\WhatsAppClient;
use App\Models\DailyClosing;
use App\Models\DailyClosingEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;

/** 2.14 · Operación → Cierre diario (turno del día) y reportes por mes o rango. */
class DailyClosingController extends Controller
{
    public function index(Request $request, DailyClosingService $service): View
    {
        $date = $this->date($request->query('fecha')) ?? today();
        if ($date->isAfter(today())) {
            $date = today();
        }
        $closing = $service->forDate($date);
        $recent = DailyClosing::orderByDesc('report_date')->limit(10)->get();

        if ($closing->exists && $closing->canBeResentBy($request->user()) && ! $closing->return_seen_at) {
            $closing->forceFill(['return_seen_at' => now()])->save();   // 2.20 · lo vio; el aviso sigue hasta reenviarlo
        }
        $toApprove = $request->user()->hasPermission('closing.approve')
            ? DailyClosing::with('closer')->where('status', 'closed')->whereNull('legacy_id')->orderByDesc('report_date')->limit(15)->get() : collect();

        return view('cash.closing', ['closing' => $closing, 'date' => $date, 'recent' => $recent, 'toApprove' => $toApprove,
            'events' => $closing->exists ? $closing->events()->with('user')->limit(20)->get() : collect()]);
    }

    public function save(Request $request, DailyClosingService $service): RedirectResponse
    {
        // 2.25.1 · «40, 700», «RD$ 1,234.50»… se aceptan como se escriben
        \App\Support\Money::normalizeRequest($request, ['transfer_income', 'cash_income', 'office_expenses', 'petty_cash_expenses']);
        $money = ['nullable', 'numeric', 'min:0', 'max:999999999999.99'];
        $data = $request->validate(['report_date' => ['required', 'date_format:Y-m-d'], 'transfer_income' => $money, 'cash_income' => $money,
            'office_expenses' => $money, 'petty_cash_expenses' => $money, 'notes' => ['nullable', 'string', 'max:8000'],
            'office_expenses_note' => ['nullable', 'string', 'max:1000'], 'petty_cash_note' => ['nullable', 'string', 'max:1000'],
            'action' => ['required', 'in:save,close']], [], ['transfer_income' => 'ingresos por transferencia', 'cash_income' => 'ingresos en efectivo',
            'office_expenses' => 'gastos de caja general', 'petty_cash_expenses' => 'gastos de caja chica', 'notes' => 'novedades',
            'office_expenses_note' => 'justificación de caja general', 'petty_cash_note' => 'justificación de caja chica']);
        $date = Carbon::parse($data['report_date']);
        try {
            $service->save($request->user(), $date, $data, $data['action'] === 'close');
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['closing' => $e->getMessage()]);
        }

        return redirect()->route('cash.closing', ['fecha' => $date->toDateString()])->with('status',
            $data['action'] === 'close' ? 'Turno cerrado. Puede reabrirlo usted hoy hasta las 7:00 p. m.; después, solo un superusuario. El SICF lo tomará para conciliar.' : 'Borrador guardado. Puede continuar luego.');
    }

    public function reopen(Request $request, DailyClosingService $service): RedirectResponse
    {
        $data = $request->validate(['report_date' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'min:5', 'max:500']], [], ['reason' => 'motivo']);
        try {
            $service->reopen($request->user(), Carbon::parse($data['report_date']), $data['reason']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['closing' => $e->getMessage()]);
        }

        return redirect()->route('cash.closing', ['fecha' => $data['report_date']])->with('status', 'Turno reabierto. Al cerrarlo de nuevo, el SICF recibirá la versión corregida.');
    }

    /** 2.19 · Aprobar el cierre (gerente, encargado o superusuario). */
    public function approve(Request $request, DailyClosingService $service): RedirectResponse
    {
        $data = $request->validate(['report_date' => ['required', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:500']], [], ['note' => 'comentario']);
        try {
            $service->approve($request->user(), Carbon::parse($data['report_date']), $data['note'] ?? null);
        } catch (AccessControlException $e) {
            return back()->withErrors(['closing' => $e->getMessage()]);
        }

        return redirect()->route('cash.closing', ['fecha' => $data['report_date']])->with('status', 'Cierre aprobado. Ya está listo para el SICF.');
    }

    /** 2.20 · Devolver a quien hizo el cuadre para que justifique (quien puede aprobar). */
    public function giveBack(Request $request, DailyClosingService $service): RedirectResponse
    {
        $data = $request->validate(['report_date' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'min:10', 'max:2000']], [], ['reason' => 'lo que debe justificar']);
        try {
            $service->returnToCloser($request->user(), Carbon::parse($data['report_date']), $data['reason']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['closing' => $e->getMessage()]);
        }

        return redirect()->route('cash.closing', ['fecha' => $data['report_date']])->with('status', 'Cierre devuelto. Quien hizo el cuadre verá el aviso hasta que lo justifique y lo reenvíe.');
    }

    /** 2.20 · Quien hizo el cuadre justifica y reenvía (sin cambiar montos). */
    public function resend(Request $request, DailyClosingService $service): RedirectResponse
    {
        $data = $request->validate(['report_date' => ['required', 'date_format:Y-m-d'], 'response' => ['required', 'string', 'min:10', 'max:2000']], [], ['response' => 'justificación']);
        try {
            $service->resend($request->user(), Carbon::parse($data['report_date']), $data['response']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['closing' => $e->getMessage()]);
        }

        return redirect()->route('cash.closing', ['fecha' => $data['report_date']])->with('status', 'Justificación enviada. El cierre volvió a quedar por aprobar.');
    }

    /** 2.20 · Para el aviso emergente: cierres devueltos que esperan la justificación del usuario. */
    public function returned(Request $request): \Illuminate\Http\JsonResponse
    {
        $rows = DailyClosingService::returnedFor($request->user());

        return response()->json(['count' => $rows->count(), 'data' => $rows->map(fn ($c) => ['date' => $c->report_date->toDateString(),
            'label' => $c->report_date->format('d/m/Y'), 'by' => DailyClosing::fullName($c->returner), 'reason' => $c->return_reason,
            'url' => route('cash.closing', ['fecha' => $c->report_date->toDateString()])])->values()]);
    }

    /** 2.18 · Hoja para imprimir (o guardar en PDF desde el navegador). */
    public function print(Request $request, DailyClosingService $service): View
    {
        $date = $this->date($request->query('fecha')) ?? today();

        return view('cash.print', ['closing' => $service->forDate($date)->loadMissing('closer'), 'date' => $date, 'email' => false]);
    }

    /** 2.18 · Enviar el cierre por correo (la misma hoja, en el cuerpo del mensaje). */
    public function email(Request $request, DailyClosingService $service, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['report_date' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'string', 'max:500']], [], ['to' => 'correo']);
        $to = array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;\s]+/', $data['to'])))));
        $bad = array_filter($to, fn ($e) => ! filter_var($e, FILTER_VALIDATE_EMAIL));
        if ($to === [] || $bad || count($to) > 10) {
            return back()->withErrors(['closing' => $bad ? 'Correo no válido: '.implode(', ', $bad) : 'Escriba de 1 a 10 correos, separados por coma.']);
        }
        $date = Carbon::parse($data['report_date']);
        $closing = $service->forDate($date)->loadMissing('closer');
        if (! $closing->exists) {
            return back()->withErrors(['closing' => 'Guarde el cierre antes de enviarlo.']);
        }
        $html = view('cash.print', ['closing' => $closing, 'date' => $date, 'email' => true])->render();
        $doc = app(ClosingPdf::class)->make($closing);
        $subject = 'Cierre diario '.$date->format('d/m/Y').' · '.config('portalkn.company.brand', 'Kamsys Network').($closing->isClosed() ? '' : ' (borrador)');
        try {
            Mail::send([], [], fn ($m) => $m->to($to)->subject($subject)->html($html)->attachData($doc['pdf'], $doc['name'], ['mime' => 'application/pdf']));
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors(['closing' => 'El servidor de correo no aceptó el envío. Revise MAIL_* en el .env del portal.']);
        }
        DailyClosingEvent::create(['daily_closing_id' => $closing->id, 'user_id' => $request->user()->id, 'event' => 'emailed', 'details' => mb_substr(implode(', ', $to), 0, 500)]);
        $audit->record('cash.closing_emailed', $request->user(), $closing, null, ['to' => $to]);
        $warn = in_array(config('mail.default'), ['log', 'array'], true) ? ' Atención: el correo del servidor no está configurado (MAIL_MAILER='.config('mail.default').'); el mensaje no sale a internet.' : '';

        return redirect()->route('cash.closing', ['fecha' => $date->toDateString()])->with('status', 'Cierre enviado a '.implode(', ', $to).'.'.$warn);
    }

    /** 2.18.1 · El reporte en PDF (una hoja si el contenido lo permite): para descargar, compartir o adjuntar. */
    public function pdf(Request $request, DailyClosingService $service): Response
    {
        $date = $this->date($request->query('fecha')) ?? today();
        $closing = $service->forDate($date);
        abort_unless($closing->exists, 404);
        $doc = app(ClosingPdf::class)->make($closing);

        return response($doc['pdf'], 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => ($request->boolean('descargar') ? 'attachment' : 'inline').'; filename="'.$doc['name'].'"']);
    }

    /** 2.18.1 · Enviar el resumen y el PDF por la API de WhatsApp al número de la gerencia (si la API está configurada). */
    public function whatsapp(Request $request, DailyClosingService $service, WhatsAppClient $wa, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['report_date' => ['required', 'date_format:Y-m-d'], 'to' => ['nullable', 'string', 'max:30']]);
        $to = WhatsAppClient::normalize($data['to'] ?? config('portalkn.closing.whatsapp_to'));
        if (! $wa->enabled() || ! $to) {
            return back()->withErrors(['closing' => $wa->enabled() ? 'Escriba un número de WhatsApp válido.' : 'La API de WhatsApp no está configurada; use «Compartir PDF por WhatsApp».']);
        }
        $date = Carbon::parse($data['report_date']);
        $closing = $service->forDate($date);
        if (! $closing->exists) {
            return back()->withErrors(['closing' => 'Guarde el cierre antes de enviarlo.']);
        }
        $doc = app(ClosingPdf::class)->make($closing);
        $text = $wa->sendText($to, DailyClosingService::text($closing));
        $file = $text['ok'] ? $wa->sendDocument($to, $doc['pdf'], $doc['name'], 'Cierre diario '.$date->format('d/m/Y')) : $text;
        if (! $file['ok']) {
            return back()->withErrors(['closing' => 'WhatsApp: '.$file['error']]);
        }
        DailyClosingEvent::create(['daily_closing_id' => $closing->id, 'user_id' => $request->user()->id, 'event' => 'whatsapp', 'details' => '+'.$to]);
        $audit->record('cash.closing_whatsapp', $request->user(), $closing, null, ['to' => $to]);

        return redirect()->route('cash.closing', ['fecha' => $date->toDateString()])->with('status', 'Resumen y PDF enviados por WhatsApp a +'.$to.'.');
    }

    public function report(Request $request): View
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('mes')) ? $request->query('mes') : now()->format('Y-m');
        $from = $this->date($request->query('desde'));
        $to = $this->date($request->query('hasta'));
        if ($from && $to && $from->lte($to) && $from->diffInDays($to) <= 366) {
            $title = 'Cierres del '.$from->format('d/m/Y').' al '.$to->format('d/m/Y');
        } else {
            $from = Carbon::parse($month.'-01')->startOfMonth();
            $to = $from->copy()->endOfMonth();
            $title = 'Cierres de '.$from->locale('es')->translatedFormat('F Y');
        }

        return view('cash.report', DailyClosingService::report($from, $to) + ['title' => $title, 'month' => $from->format('Y-m'), 'from' => $from, 'to' => $to,
            'print' => $request->boolean('imprimir')]);
    }

    private function date(mixed $value): ?Carbon
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
            ? Carbon::parse($value)->startOfDay() : null;
    }
}
