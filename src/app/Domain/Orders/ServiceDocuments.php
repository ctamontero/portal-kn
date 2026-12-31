<?php

namespace App\Domain\Orders;

use App\Domain\Audit\AuditLogger;
use App\Domain\Orders\Documents\ContractPdf;
use App\Domain\Orders\Documents\ContractSummaryPdf;
use App\Domain\Orders\Documents\SupportSheetPdf;
use App\Domain\Identity\AccessControlException;
use App\Models\CompanySetting;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * 2.52 · Documento del cliente en cada orden: en las instalaciones, el contrato de servicio (con su resumen para enviar);
 * en las demás (soporte, averías, traslados…), la hoja de servicio técnico. Se llena con los datos de la orden (DomISP) y de
 * la empresa (Configuraciones → Empresa y contratos), y lleva la firma que el cliente da en el paso de evidencias.
 */
class ServiceDocuments
{
    public const BILLING_DAYS = [1, 15];

    public const RESULTS = ['Resuelto', 'Resuelto parcialmente', 'Requiere otra visita', 'Falla del lado del cliente'];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public static function kindFor(WorkOrder $o): string
    {
        $o->loadMissing('type');

        return $o->isInstallation() ? 'contract' : 'support';
    }

    /** Período que cubre cada pago según el día de pago. */
    public static function period(int $day): string
    {
        return $day === 15 ? 'del 15 de cada mes al 14 del mes siguiente' : 'del día 1 al último día de cada mes';
    }

    /** Período concreto de un mes (p. ej. para la primera factura): [desde, hasta]. */
    public static function periodFor(int $day, \DateTimeInterface $date): array
    {
        $d = \Illuminate\Support\Carbon::instance(\DateTime::createFromInterface($date));
        if ($day === 15) {
            $from = $d->day >= 15 ? $d->copy()->day(15) : $d->copy()->subMonthNoOverflow()->day(15);

            return [$from->toDateString(), $from->copy()->addMonthNoOverflow()->day(14)->toDateString()];
        }

        return [$d->copy()->startOfMonth()->toDateString(), $d->copy()->endOfMonth()->toDateString()];
    }

    /** Datos guardados, completados con lo que trae la orden y la configuración (para el formulario y la app). */
    public function draft(WorkOrder $o): array
    {
        $o->loadMissing(['type', 'document', 'ftthPort.element']);
        $kind = self::kindFor($o);
        $cs = CompanySetting::current();
        $saved = $o->document?->data ?? [];
        if ($kind === 'contract') {
            $plan = $cs->matchPlan($o->plan_name);
            $base = [
                'id_number' => '', 'email' => '', 'phone_alt' => '', 'customer_type' => 'Residencial', 'property' => 'Propio',
                'billing_day' => (int) $cs->default_billing_day ?: 1,
                'plan_name' => $plan['name'] ?? (string) $o->plan_name, 'plan_down' => $plan['down'] ?? '', 'plan_up' => $plan['up'] ?? '',
                'plan_price' => $plan['price'] ?? '', 'install_cost' => (float) $cs->install_cost, 'discount' => 0, 'min_term' => 0,
                'deposit' => (float) $cs->deposit, 'technology' => 'Fibra óptica (FTTH)',
                'nap' => (string) ($o->ftthPort?->element?->code ?? ''), 'port' => (string) ($o->ftthPort?->port ?? ''),
                'meters' => '', 'power' => '', 'speed_down' => '', 'speed_up' => '', 'wifi' => '', 'extra_work' => '',
                'equipment' => [['type' => 'ONU', 'model' => '', 'serial' => '', 'state' => 'Nuevo', 'value' => ''], ['type' => 'Router Wi-Fi', 'model' => '', 'serial' => '', 'state' => 'Nuevo', 'value' => '']],
                'consent_notices' => true, 'consent_promos' => false,
            ];
        } else {
            $base = ['problem' => (string) ($o->description ?: $o->title), 'diagnosis' => '', 'work_done' => (string) ($o->resolution ?? ''),
                'replaced' => '', 'result' => 'Resuelto', 'cost' => '', 'notes' => '', 'power' => '', 'speed_down' => '', 'speed_up' => ''];
        }

        return ['kind' => $kind, 'number' => $o->document?->number, 'data' => array_replace($base, array_intersect_key($saved, $base)),
            'plans' => $cs->planList(), 'billing_days' => self::BILLING_DAYS, 'results' => self::RESULTS,
            'required' => $kind === 'contract' ? ['id_number', 'billing_day', 'plan_name', 'plan_price'] : ['diagnosis', 'work_done'],
            'complete' => $o->document ? self::isComplete($kind, $o->document->data) : false, 'signed' => (bool) $o->signature_path];
    }

    public static function isComplete(string $kind, array $data): bool
    {
        $req = $kind === 'contract' ? ['id_number', 'billing_day', 'plan_name', 'plan_price'] : ['diagnosis', 'work_done'];
        foreach ($req as $k) {
            if (trim((string) ($data[$k] ?? '')) === '') {
                return false;
            }
        }

        return true;
    }

    /** Guarda lo llenado (oficina o técnico de la orden). */
    public function save(User $actor, WorkOrder $o, array $in): WorkOrderDocument
    {
        if (! WorkOrderService::canWork($actor, $o)) {
            throw new AccessControlException('Solo la oficina o el técnico asignado pueden llenar este documento.');
        }
        $kind = self::kindFor($o);
        $s = fn ($k, $max = 250) => mb_substr(trim((string) ($in[$k] ?? '')), 0, $max);
        $num = fn ($k) => ($v = trim(str_replace([',', 'RD$', '$', ' '], '', (string) ($in[$k] ?? '')))) === '' ? '' : (is_numeric($v) ? (float) $v : '');
        if ($kind === 'contract') {
            $day = (int) ($in['billing_day'] ?? 0);
            if (! in_array($day, self::BILLING_DAYS, true)) {
                throw new AccessControlException('El día de pago debe ser el 1 o el 15.');
            }
            $id = preg_replace('/[^0-9A-Za-z-]/', '', (string) ($in['id_number'] ?? ''));
            $email = $s('email', 160);
            if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new AccessControlException('El correo del cliente no es válido.');
            }
            $equipment = [];
            foreach (array_slice(is_array($in['equipment'] ?? null) ? $in['equipment'] : [], 0, 6) as $e) {
                $e = is_array($e) ? $e : [];
                $row = ['type' => mb_substr(trim((string) ($e['type'] ?? '')), 0, 40), 'model' => mb_substr(trim((string) ($e['model'] ?? '')), 0, 80),
                    'serial' => mb_substr(trim((string) ($e['serial'] ?? '')), 0, 80), 'state' => mb_substr(trim((string) ($e['state'] ?? '')), 0, 30),
                    'value' => is_numeric(str_replace(',', '', (string) ($e['value'] ?? ''))) ? (float) str_replace(',', '', (string) $e['value']) : ''];
                if ($row['type'] !== '' && ($row['serial'] !== '' || $row['model'] !== '')) {
                    $equipment[] = $row;
                }
            }
            $data = ['id_number' => mb_substr($id, 0, 20), 'email' => $email, 'phone_alt' => $s('phone_alt', 40),
                'customer_type' => in_array($in['customer_type'] ?? '', ['Residencial', 'Comercial'], true) ? $in['customer_type'] : 'Residencial',
                'property' => in_array($in['property'] ?? '', ['Propio', 'Alquilado con autorización del propietario'], true) ? $in['property'] : 'Propio',
                'billing_day' => $day, 'plan_name' => $s('plan_name', 80), 'plan_down' => $num('plan_down'), 'plan_up' => $num('plan_up'),
                'plan_price' => $num('plan_price'), 'install_cost' => $num('install_cost'), 'discount' => $num('discount') ?: 0,
                'min_term' => min(24, max(0, (int) ($in['min_term'] ?? 0))), 'deposit' => $num('deposit') ?: 0,
                'technology' => in_array($in['technology'] ?? '', ['Fibra óptica (FTTH)', 'Radioenlace'], true) ? $in['technology'] : 'Fibra óptica (FTTH)',
                'nap' => $s('nap', 60), 'port' => $s('port', 10), 'meters' => $num('meters'), 'power' => $s('power', 12),
                'speed_down' => $num('speed_down'), 'speed_up' => $num('speed_up'), 'wifi' => $s('wifi', 60), 'extra_work' => $s('extra_work', 500),
                'equipment' => $equipment, 'consent_notices' => filter_var($in['consent_notices'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'consent_promos' => filter_var($in['consent_promos'] ?? false, FILTER_VALIDATE_BOOLEAN)];
            if ((float) $data['deposit'] > 0 && $data['plan_price'] !== '' && (float) $data['deposit'] > (float) $data['plan_price']) {
                throw new AccessControlException('El depósito no puede pasar de una mensualidad (Reglamento 062-17 del INDOTEL).');
            }
            if ((int) $data['min_term'] > 0 && (float) $data['discount'] <= 0) {
                $data['min_term'] = 0;   // sin descuento no hay plazo mínimo
            }
        } else {
            $data = ['problem' => $s('problem', 1000), 'diagnosis' => $s('diagnosis', 1000), 'work_done' => $s('work_done', 1500),
                'replaced' => $s('replaced', 300), 'result' => in_array($in['result'] ?? '', self::RESULTS, true) ? $in['result'] : 'Resuelto',
                'cost' => $num('cost'), 'notes' => $s('notes', 500), 'power' => $s('power', 12), 'speed_down' => $num('speed_down'), 'speed_up' => $num('speed_up')];
        }

        $doc = DB::transaction(function () use ($actor, $o, $kind, $data) {
            $doc = WorkOrderDocument::where('work_order_id', $o->id)->lockForUpdate()->first();
            $before = $doc?->data;
            if (! $doc) {
                $doc = new WorkOrderDocument(['work_order_id' => $o->id, 'kind' => $kind, 'number' => self::nextNumber($kind), 'created_by' => $actor->id]);
            }
            $doc->fill(['kind' => $kind, 'nic' => $o->nic, 'client_name' => $o->client_name, 'data' => $data, 'updated_by' => $actor->id]);
            if ($o->signature_path && ! $doc->signed_at) {
                $doc->fill(['signed_at' => $o->signed_at, 'company' => CompanySetting::current()->forDocuments()]);
            }
            $doc->save();
            $this->audit->record('orders.document_saved', $actor, $doc, $before, ['kind' => $kind, 'order' => $o->code]);

            return $doc;
        });
        $o->setRelation('document', $doc);

        return $doc;
    }

    /** Al firmar, al marcar «cliente no presente» y al completar: el documento queda registrado con su número. */
    public function onSigned(WorkOrder $o): void
    {
        DB::transaction(function () use ($o) {
            $doc = WorkOrderDocument::where('work_order_id', $o->id)->lockForUpdate()->first();
            if (! $doc) {
                $kind = self::kindFor($o);
                $doc = new WorkOrderDocument(['work_order_id' => $o->id, 'kind' => $kind, 'number' => self::nextNumber($kind),
                    'nic' => $o->nic, 'client_name' => $o->client_name, 'data' => $this->draft($o)['data']]);
            }
            $data = $doc->data;
            if ($doc->kind === 'support' && trim((string) ($data['work_done'] ?? '')) === '' && $o->resolution) {
                $data['work_done'] = mb_substr((string) $o->resolution, 0, 1500);   // lo que el técnico escribió en «Qué se hizo»
            }
            $doc->fill(['data' => $data, 'nic' => $o->nic, 'client_name' => $o->client_name,
                'signed_at' => $o->signature_path ? $o->signed_at : null, 'company' => $doc->company ?: CompanySetting::current()->forDocuments()])->save();
            $o->setRelation('document', $doc);
        });
    }

    /** Antes de la firma del técnico: si la empresa lo exige, el documento debe estar completo. */
    public function assertReadyToSign(WorkOrder $o): void
    {
        if (! CompanySetting::current()->require_documents) {
            return;
        }
        $kind = self::kindFor($o);
        $o->loadMissing('document');
        if (! $o->document || ! self::isComplete($kind, $o->document->data)) {
            throw new AccessControlException($kind === 'contract'
                ? 'Antes de la firma, llene el contrato: cédula del cliente, día de pago y plan con su precio.'
                : 'Antes de la firma, llene la hoja de servicio: diagnóstico y trabajo realizado.');
        }
    }

    private static function nextNumber(string $kind): string
    {
        $prefix = ($kind === 'contract' ? 'CT' : 'HS').'-'.now()->format('Y').'-';
        $last = WorkOrderDocument::where('number', 'like', $prefix.'%')->orderByDesc('number')->value('number');

        return $prefix.str_pad((string) ((int) substr((string) $last, strlen($prefix)) + 1), 5, '0', STR_PAD_LEFT);
    }

    /** Todo lo que necesita un PDF (sin consultas dentro del generador). */
    public function viewModel(WorkOrder $o): array
    {
        $o->loadMissing(['type', 'technician', 'document', 'ftthPort.element']);
        $draft = $this->draft($o);
        $x = $draft['data'];
        $doc = $o->document;
        $cs = CompanySetting::current();
        $company = $doc?->company ?: $cs->forDocuments();
        $fmt = fn ($dt) => $dt ? $dt->format('d/m/Y').' '.str_replace(['AM', 'PM'], ['a. m.', 'p. m.'], $dt->format('h:i A')) : '';
        $sig = $o->signature_path && Storage::disk('local')->exists($o->signature_path) ? Storage::disk('local')->path($o->signature_path) : null;
        $day = (int) ($x['billing_day'] ?? 1) ?: 1;
        $activated = $o->completed_at ?? $o->signed_at ?? $o->started_at;

        return [
            'kind' => $draft['kind'], 'company' => $company, 'logo' => resource_path('pdf-logo.jpg'),
            'number' => $doc?->number ?? 'Borrador', 'date' => ($o->signed_at ?? now())->format('d/m/Y'),
            'order_code' => $o->code, 'ticket' => $o->domisp_order_id ? (string) $o->domisp_order_id : '',
            'technician' => $o->technician?->fullName() ?? '', 'type_name' => $o->type?->name ?? '',
            'client' => ['name' => (string) ($o->client_name ?: '—'), 'id_number' => (string) ($x['id_number'] ?? ''), 'phone' => (string) ($o->client_phone ?? ''),
                'phone_alt' => (string) ($x['phone_alt'] ?? ''), 'email' => (string) ($x['email'] ?? ''),
                'address' => trim(implode(', ', array_filter([$o->address, $o->zone]))), 'reference' => (string) ($o->location_reference ?? ''),
                'coords' => $o->latitude && $o->longitude ? round((float) $o->latitude, 5).', '.round((float) $o->longitude, 5) : '',
                'nic' => (string) ($o->nic ?? ''), 'type' => (string) ($x['customer_type'] ?? 'Residencial'), 'property' => (string) ($x['property'] ?? 'Propio')],
            'plan' => ['name' => (string) ($x['plan_name'] ?? $o->plan_name ?? ''), 'down' => $x['plan_down'] ?? '', 'up' => $x['plan_up'] ?? '',
                'price' => $x['plan_price'] ?? '', 'install_cost' => $x['install_cost'] ?? $cs->install_cost, 'discount' => $x['discount'] ?? 0,
                'min_term' => $x['min_term'] ?? 0, 'deposit' => $x['deposit'] ?? 0, 'reconnection' => (float) $cs->reconnection_fee,
                'temp_fee' => (float) $cs->temp_suspension_fee, 'data_limit' => ''],
            'billing' => ['day' => $day, 'period' => self::period($day), 'suspend_days' => (int) $cs->suspend_after_days, 'terminate_months' => (int) $cs->terminate_after_months],
            'install' => ['meters_included' => (int) $cs->install_meters, 'technology' => mb_strtolower((string) ($x['technology'] ?? 'fibra óptica (FTTH)')),
                'nap' => (string) ($x['nap'] ?? ''), 'port' => (string) ($x['port'] ?? ''), 'meters' => (string) ($x['meters'] ?? ''),
                'power' => (string) ($x['power'] ?? ''), 'speed_down' => (string) ($x['speed_down'] ?? ''), 'speed_up' => (string) ($x['speed_up'] ?? ''),
                'wifi' => (string) ($x['wifi'] ?? ''), 'extra_work' => (string) ($x['extra_work'] ?? ''), 'activated_at' => $fmt($activated)],
            'equipment' => array_map(fn ($e) => $e + ['type' => '', 'model' => '', 'serial' => '', 'state' => '', 'value' => ''], $x['equipment'] ?? []),
            'consent' => ['notices' => (bool) ($x['consent_notices'] ?? true), 'promos' => (bool) ($x['consent_promos'] ?? false)],
            'signature' => ['path' => $sig, 'name' => (string) ($o->signer_name ?? ''), 'at' => $fmt($o->signed_at), 'absent' => $o->client_absent_reason],
            'support' => ['problem' => (string) ($x['problem'] ?? ''), 'diagnosis' => (string) ($x['diagnosis'] ?? ''), 'work_done' => (string) ($x['work_done'] ?? $o->resolution ?? ''),
                'replaced' => (string) ($x['replaced'] ?? ''), 'result' => (string) ($x['result'] ?? 'Resuelto'), 'cost' => (string) ($x['cost'] ?? ''),
                'notes' => (string) ($x['notes'] ?? ''), 'power' => (string) ($x['power'] ?? ''), 'speed_down' => (string) ($x['speed_down'] ?? ''),
                'speed_up' => (string) ($x['speed_up'] ?? ''), 'started' => $fmt($o->started_at), 'finished' => $fmt($o->completed_at)],
        ];
    }

    /** @param  string  $which  contract|summary|support @return array{name: string, pdf: string} */
    public function pdf(WorkOrder $o, string $which): array
    {
        $vm = $this->viewModel($o);
        $which = $vm['kind'] === 'support' ? 'support' : ($which === 'summary' ? 'summary' : 'contract');

        return match ($which) {
            'summary' => (new ContractSummaryPdf)->make($vm),
            'support' => (new SupportSheetPdf)->make($vm),
            default => (new ContractPdf)->make($vm),
        };
    }

    /** Mensaje corto para acompañar el PDF por WhatsApp. */
    public function message(WorkOrder $o): string
    {
        $vm = $this->viewModel($o);
        $brand = $vm['company']['brand'] ?: $vm['company']['legal_name'];
        $first = explode(' ', trim($vm['client']['name']))[0] ?? '';

        return $vm['kind'] === 'contract'
            ? "Hola, $first. Gracias por elegir $brand. Le enviamos el resumen de su contrato {$vm['number']}: plan {$vm['plan']['name']}, ".\App\Domain\Orders\Documents\BrandedPdf::money($vm['plan']['price'])
                ." al mes, pago el día {$vm['billing']['day']} (servicio {$vm['billing']['period']})."
            : "Hola, $first. Le enviamos la hoja de servicio {$vm['number']} de la visita técnica de hoy (orden {$vm['order_code']}). Resultado: {$vm['support']['result']}.";
    }
}
