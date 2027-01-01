<?php

namespace App\Http\Controllers\Orders;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Domain\Orders\ServiceDocuments;
use App\Domain\Orders\WorkOrderService;
use App\Http\Controllers\Controller;
use App\Integration\Mail\MailSettings;
use App\Integration\WhatsApp\WhatsAppClient;
use App\Models\WorkOrder;
use App\Models\WorkOrderDocument;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;

/** 2.52 · Contrato (instalación) u hoja de servicio técnico (soporte) de una orden: llenarlo, verlo en PDF y enviarlo al cliente. */
class ServiceDocumentController extends Controller
{
    public function __construct(private readonly ServiceDocuments $docs)
    {
    }

    private function assertCanSee(Request $request, WorkOrder $order): void
    {
        abort_unless($request->user()->hasPermission('orders.view') || WorkOrderService::canWork($request->user(), $order), 403, 'Esta orden no está asignada a usted.');
    }

    public function edit(Request $request, WorkOrder $order): View
    {
        $this->assertCanSee($request, $order);
        $draft = $this->docs->draft($order);

        return view('orders.document', ['order' => $order, 'draft' => $draft, 'd' => $draft['data'],
            'canEdit' => WorkOrderService::canWork($request->user(), $order), 'office' => $request->user()->hasPermission('orders.manage'),
            'whatsapp' => app(WhatsAppClient::class)->enabled(), 'mail' => MailSettings::enabled(),
            'message' => $order->document ? $this->docs->message($order) : null]);
    }

    public function update(Request $request, WorkOrder $order): RedirectResponse
    {
        $this->assertCanSee($request, $order);
        try {
            $doc = $this->docs->save($request->user(), $order, $request->all());
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['document' => $e->getMessage()]);
        }
        $ok = ServiceDocuments::isComplete($doc->kind, $doc->data);

        return redirect()->route('orders.document', $order)->with('status', $doc->kindLabel().' '.$doc->number.' guardado.'
            .($ok ? '' : ' Faltan datos obligatorios.'));
    }

    /** ?doc=contract|summary|support · ?descargar=1 */
    public function pdf(Request $request, WorkOrder $order): Response
    {
        $this->assertCanSee($request, $order);
        $doc = $this->docs->pdf($order, (string) $request->query('doc', 'contract'));

        return response($doc['pdf'], 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('descargar') ? 'attachment' : 'inline').'; filename="'.$doc['name'].'"']);
    }

    /** Enviar al cliente: el resumen del contrato (o la hoja de servicio) por WhatsApp o por correo. */
    public function send(Request $request, WorkOrder $order, AuditLogger $audit, WhatsAppClient $wa): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('orders.manage'), 403);
        $data = $request->validate(['channel' => ['required', 'in:whatsapp,email'], 'to' => ['required', 'string', 'max:160'], 'full' => ['nullable', 'boolean']]);
        $doc = $order->document;
        if (! $doc) {
            return back()->withErrors(['document' => 'Guarde el documento antes de enviarlo.']);
        }
        $files = $doc->kind === 'contract'
            ? array_values(array_filter([$this->docs->pdf($order, 'summary'), $request->boolean('full') ? $this->docs->pdf($order, 'contract') : null]))
            : [$this->docs->pdf($order, 'support')];
        $text = $this->docs->message($order);
        if ($data['channel'] === 'whatsapp') {
            $to = WhatsAppClient::normalize($data['to']);
            if (! $wa->enabled() || ! $to) {
                return back()->withErrors(['document' => $wa->enabled() ? 'Escriba un número de WhatsApp válido.' : 'La API de WhatsApp no está configurada: descargue el PDF y envíelo desde el WhatsApp de la empresa.']);
            }
            $r = $wa->sendText($to, $text);
            foreach ($files as $f) {
                $r = $r['ok'] ? $wa->sendDocument($to, $f['pdf'], $f['name'], $doc->kindLabel().' '.$doc->number) : $r;
            }
            if (! $r['ok']) {
                return back()->withErrors(['document' => 'WhatsApp: '.$r['error']]);
            }
            $dest = '+'.$to;
        } else {
            if (! filter_var($data['to'], FILTER_VALIDATE_EMAIL) || ! MailSettings::enabled()) {
                return back()->withErrors(['document' => MailSettings::enabled() ? 'Escriba un correo válido.' : 'El correo (SMTP) no está configurado.']);
            }
            try {
                MailSettings::apply();
                $company = $doc->company['brand'] ?? $doc->company['legal_name'] ?? config('portalkn.company.name');
                Mail::send([], [], function ($m) use ($data, $order, $doc, $files, $text, $company) {
                    $m->to($data['to'], $order->client_name)->subject($doc->kindLabel().' '.$doc->number.' · '.$company)->text($text);
                    foreach ($files as $f) {
                        $m->attachData($f['pdf'], $f['name'], ['mime' => 'application/pdf']);
                    }
                });
            } catch (\Throwable $e) {
                return back()->withErrors(['document' => 'No se pudo enviar el correo: '.$e->getMessage()]);
            }
            $dest = $data['to'];
        }
        $doc->forceFill(['sent_at' => now(), 'sent_to' => mb_substr($dest, 0, 160)])->save();
        $audit->record('orders.document_sent', $request->user(), $doc, null, ['to' => $dest, 'channel' => $data['channel']]);

        return back()->with('status', $doc->kindLabel().' enviado a '.$dest.'.');
    }

    /** Historial de documentos de un cliente (por NIC): contratos y hojas de servicio de todas sus órdenes. */
    public function client(Request $request, string $nic): View
    {
        abort_unless($request->user()->hasPermission('orders.view'), 403);
        $docs = WorkOrderDocument::with('order.type', 'order.technician')->where('nic', $nic)->orderByDesc('created_at')->get();

        return view('orders.client-documents', ['nic' => $nic, 'docs' => $docs, 'client' => $docs->first()?->client_name
            ?? WorkOrder::where('nic', $nic)->latest('id')->value('client_name')]);
    }
}
