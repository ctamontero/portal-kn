<?php

namespace App\Domain\Orders;

use App\Domain\Identity\AccessControlException;
use App\Integration\Domisp\DomispClient;
use App\Integration\Domisp\DomispException;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderEvent;
use App\Models\WorkOrderEvidence;
use App\Models\WorkOrderType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reglas de las órdenes de trabajo. La oficina (orders.manage) asigna y decide;
 * el técnico (orders.own) avanza, pospone y completa solo las órdenes asignadas a él.
 * Cada paso queda en la historia de la orden.
 */
class WorkOrderService
{
    /** GPS del teléfono para los eventos de esta petición (solo lo ve la oficina). */
    private ?array $gps = null;

    public function __construct(private readonly DomispClient $domisp)
    {
    }

    public function withGps(?array $gps): static
    {
        $this->gps = $gps;

        return $this;
    }

    /** Crea una orden a partir de datos ya normalizados (lo usa la sincronización con DomISP). */
    public function createFromRemote(WorkOrderType $type, array $data, ?Employee $technician): WorkOrder
    {
        $order = DB::transaction(function () use ($type, $data, $technician) {
            $opened = $data['opened_at'] ?? now();
            $order = WorkOrder::create($data + [
                'code' => 'TMP-'.Str::random(12),
                'work_order_type_id' => $type->id,
                'source' => 'domisp',
                'status' => 'pending',
                'opened_at' => $opened,
                'due_at' => null,   // 2.32 · el plazo (SLA) empieza a contar al marcar «En camino»
            ]);
            $order->forceFill(['code' => self::codeFor($order->id)])->save();
            $this->event($order, null, 'imported', null, 'pending', 'Ticket DomISP #'.$order->domisp_order_id);
            if ($technician && $technician->isActive()) {
                // 2.33 · si el técnico va en una brigada hoy, sus compañeros también quedan en la orden
                $brigade = app(Brigades::class)->of($technician->id);
                $order->forceFill(['status' => 'assigned', 'assigned_employee_id' => $technician->id, 'assigned_at' => now(), 'brigade_id' => $brigade?->id])->save();
                $order->members()->sync($brigade ? $brigade->partners()->reject(fn ($e) => $e->id === $technician->id)->pluck('id')->all() : []);
                $this->event($order, null, 'assigned', 'pending', 'assigned', 'Asignada en DomISP a '.$technician->fullName()
                    .($brigade ? ' ('.$brigade->name.')' : ''));
            }

            return $order;
        });
        if ($order->status === 'assigned') {
            $this->notifyAssigned($order);
        }

        return $order;
    }

    /** Aviso a la app del técnico (y de sus compañeros de brigada). Nunca interrumpe la asignación. */
    private function notifyAssigned(WorkOrder $order): void
    {
        try {
            app(\App\Integration\Push\PushNotifier::class)->orderAssigned($order->fresh(['technician.user', 'members.user']));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Portal KN push: '.$e->getMessage());
        }
    }

    public static function codeFor(int $id): string
    {
        return 'OT-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Asigna la orden a un técnico solo, o a una brigada (2.33): el jefe queda como técnico principal y los compañeros
     * también la ven y la trabajan.
     */
    public function assign(User $actor, WorkOrder $order, Employee $technician, ?string $comment = null, ?\App\Models\Brigade $brigade = null): void
    {
        $this->assertManage($actor);
        $this->assertOpen($order);
        if (! $technician->isActive()) {
            throw new AccessControlException('Solo se puede asignar a un empleado activo.');
        }
        $partners = $brigade ? $brigade->partners()->reject(fn ($e) => $e->id === $technician->id)->pluck('id')->sort()->values()->all() : [];
        $previous = $order->technician;
        if ($previous && $previous->is($technician) && $order->brigade_id === $brigade?->id
            && $order->members()->pluck('employees.id')->sort()->values()->all() === $partners) {
            return;
        }
        if ($previous && $previous->is($technician)) {
            // mismo técnico, cambia la brigada: solo se actualizan los compañeros
            DB::transaction(function () use ($actor, $order, $brigade, $partners) {
                $order->forceFill(['brigade_id' => $brigade?->id])->save();
                $order->members()->sync($partners);
                $this->event($order, $actor, 'note', null, null, $brigade ? 'Brigada: '.$brigade->label() : 'Sin compañeros: solo el técnico principal');
            });
            $this->notifyAssigned($order);

            return;
        }
        DB::transaction(function () use ($actor, $order, $technician, $previous, $comment, $brigade, $partners) {
            $order->members()->sync($partners);
            $from = $order->status;
            $order->forceFill([
                'assigned_employee_id' => $technician->id, 'assigned_at' => now(), 'status' => 'assigned',
                'postponed_until' => null, 'postpone_reason' => null, 'status_before_postpone' => null, 'step_at' => now(),
                // 2.32 · el SLA vuelve a empezar cuando el nuevo técnico marque «En camino»
                'en_route_at' => null, 'due_at' => null, 'postponed_at' => null, 'alert_sent_at' => null,
                'brigade_id' => $brigade?->id,
            ])->save();
            $this->event($order, $actor, 'assigned', $from, 'assigned', $comment,
                ['from' => $previous?->fullName(), 'to' => $brigade ? $brigade->label() : $technician->fullName()]);
        });
        $this->notifyAssigned($order);
    }

    /** Avance de campo: asignada → en camino → en trabajo. */
    public function advance(User $actor, WorkOrder $order, string $to): void
    {
        $this->assertCanWork($actor, $order);
        $allowed = WorkOrder::FIELD_FLOW[$order->status] ?? [];
        if (! in_array($to, $allowed, true)) {
            throw new AccessControlException('Ese paso no corresponde al estado actual de la orden.');
        }
        $from = $order->status;
        $extra = $to === 'in_progress' && ! $order->started_at ? ['started_at' => now()] : [];
        if ($to === 'en_route') {
            // 2.32 · aquí empieza a correr el SLA del tipo de orden
            $sla = (int) ($order->type?->sla_minutes ?? 0);
            $extra += ['en_route_at' => now(), 'due_at' => $sla > 0 ? now()->addMinutes($sla) : null, 'alert_sent_at' => null];
        }
        $order->forceFill(['status' => $to, 'step_at' => now()] + $extra)->save();
        $this->event($order, $actor, 'status_changed', $from, $to);
        if ($to === 'en_route') {
            $this->ensureClientPhone($order);
            app(\App\Domain\Messaging\MessageService::class)->onEnRoute($order); // 2.11 · aviso al cliente (si está activo)
        }
    }

    /**
     * 2.11 · Teléfono del cliente: muchos tickets de DomISP no lo traen. Al marcar «En camino»
     * (o al abrir la orden ya revelada) se busca una vez en el servicio del NIC y se guarda.
     */
    public function ensureClientPhone(WorkOrder $order): ?string
    {
        if ($order->client_phone) {
            return $order->client_phone;
        }
        // Primero lo que ya trajo el ticket (cualquier campo de teléfono)
        if ($phone = self::findPhone($order->remote_payload)) {
            $order->forceFill(['client_phone' => mb_substr($phone, 0, 60)])->save();

            return $phone;
        }
        if (! $this->domisp->isReady() || (! $order->nic && ! $order->client_name)) {
            return null;
        }
        $key = 'order-phone-lookup:'.$order->id;
        if (! \Illuminate\Support\Facades\Cache::add($key, 1, now()->addMinutes(30))) {
            return null;
        }
        try {
            $phone = $order->nic ? self::findPhone($this->domisp->get('services', ['nic' => $order->nic], 8)) : null;
            // Si el servicio no lo trae, la ficha del cliente en DomISP (por nombre)
            if (! $phone && $order->client_name) {
                $clients = $this->domisp->get('clients', ['client' => $order->client_name], 8);
                $list = is_array($clients) ? ($clients['data'] ?? $clients) : [];
                // Solo si hay un único cliente con ese nombre: nunca adivinar entre homónimos
                if (is_array($list) && (! array_is_list($list) || count($list) === 1)) {
                    $phone = self::findPhone($list);
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::info('Portal KN: teléfono del cliente no disponible en DomISP: '.$e->getMessage());

            return null;
        }
        if ($phone) {
            $order->forceFill(['client_phone' => mb_substr($phone, 0, 60)])->save();
        }

        return $phone;
    }

    /** Busca un teléfono en la respuesta de DomISP (celular primero), sin importar cómo se llame el campo. */
    public static function findPhone(mixed $data): ?string
    {
        if (! is_array($data)) {
            return null;
        }
        $found = [];
        $walk = function (array $node, int $depth) use (&$walk, &$found): void {
            foreach ($node as $key => $value) {
                if (is_array($value) && $depth < 5) {
                    $walk($value, $depth + 1);
                } elseif (is_string($key) && (is_string($value) || is_int($value))
                    && preg_match('/(phone|tel[eé]fono|telefono|celular|cell|movil|móvil|mobile|whatsapp)/iu', $key)
                    && strlen(preg_replace('/\D/', '', (string) $value)) >= 7) {
                    $priority = preg_match('/(cel|movil|móvil|mobile|whatsapp)/iu', $key) ? 0 : 1;
                    $found[] = [$priority, trim((string) $value)];
                }
            }
        };
        $walk($data, 0);
        usort($found, fn ($a, $b) => $a[0] <=> $b[0]);

        return $found[0][1] ?? null;
    }

    /**
     * Completa la orden. El técnico solo puede hacerlo en el último paso (con evidencias
     * confirmadas y «qué se hizo» guardado); la oficina puede completarla escribiendo la nota.
     */
    public function complete(User $actor, WorkOrder $order, ?string $resolution = null): void
    {
        $this->assertCanWork($actor, $order);
        if (! in_array($order->status, ['assigned', 'en_route', 'in_progress'], true)) {
            throw new AccessControlException('Solo se completa una orden asignada o en trabajo.');
        }
        if ($this->isFieldOnly($actor) && $order->fieldStep() !== 'complete') {
            throw new AccessControlException('Complete primero el paso «'.(WorkOrder::STEPS[$order->fieldStep()] ?? $order->fieldStep()).'».');
        }
        // 2.35 · si en Configuraciones la actualización de la caja NAP es obligatoria, el técnico la hace antes de completar
        if ($this->isFieldOnly($actor) && app(\App\Domain\Ftth\NapChecks::class)->missingFor($order)) {
            throw new AccessControlException('Antes de completar, actualice la caja NAP (puertos disponibles).');
        }
        $resolution = trim((string) ($resolution ?? $order->resolution));
        if (mb_strlen($resolution) < 5) {
            throw new AccessControlException('Describa qué se hizo (al menos 5 caracteres).');
        }
        $from = $order->status;
        // 2.34 · encuesta de satisfacción pendiente para la secretaría
        $survey = \App\Models\OrderSetting::current()->survey_enabled;
        DB::transaction(function () use ($actor, $order, $resolution, $from, $survey) {
            $order->forceFill([
                'status' => 'completed', 'completed_at' => now(), 'resolution' => $resolution, 'step_at' => now(),
                'started_at' => $order->started_at ?? now(),
                // 2.36 · el ticket de DomISP se cierra cuando la oficina cierra la orden (después de la encuesta)
                'remote_close_state' => $this->shouldCloseRemote($order) ? 'survey' : $order->remote_close_state,
                'survey_status' => $survey ? 'pending' : null,
            ])->save();
            $this->event($order, $actor, 'status_changed', $from, 'completed', $resolution);
        });
        app(ServiceDocuments::class)->onSigned($order);   // 2.52 · contrato u hoja de servicio registrado con la orden
        if ($order->remote_close_state === 'pending') {
            $this->closeRemote($order, $actor);
        }
    }

    /** Paso 3 → 4: el técnico confirma que terminó de subir evidencias (al menos una foto). */
    public function confirmEvidence(User $actor, WorkOrder $order): void
    {
        $this->assertCanWork($actor, $order);
        if ($order->fieldStep() !== 'evidence') {
            throw new AccessControlException('Este paso no corresponde ahora.');
        }
        if (! $order->evidence()->exists()) {
            throw new AccessControlException('Suba al menos una foto antes de continuar.');
        }
        $order->loadMissing('type');
        if (! $order->signatureReady()) {
            throw new AccessControlException('Falta la firma del cliente (o marque «Cliente no presente» con el motivo).');
        }
        $order->forceFill(['evidence_confirmed_at' => now(), 'step_at' => now()])->save();
        $this->event($order, $actor, 'step', null, null, 'Evidencias completas ('.$order->evidence()->count().' foto(s))');
    }

    /** Paso 4 → 5: guarda «qué se hizo». */
    public function saveResolution(User $actor, WorkOrder $order, string $resolution): void
    {
        $this->assertCanWork($actor, $order);
        if (! in_array($order->fieldStep(), ['resolution', 'complete'], true)) {
            throw new AccessControlException('Primero complete los pasos anteriores.');
        }
        $resolution = trim($resolution);
        if (mb_strlen($resolution) < 5) {
            throw new AccessControlException('Describa qué se hizo (al menos 5 caracteres).');
        }
        $order->forceFill(['resolution' => $resolution, 'resolution_saved_at' => now(), 'step_at' => now()])->save();
        $this->event($order, $actor, 'step', null, null, 'Qué se hizo: '.$resolution);
    }

    public function postpone(User $actor, WorkOrder $order, string $until, string $reason): void
    {
        $this->assertCanWork($actor, $order);
        if (! in_array($order->status, ['pending', 'assigned', 'en_route', 'in_progress'], true)) {
            throw new AccessControlException('Esta orden no se puede posponer en su estado actual.');
        }
        $from = $order->status;
        $order->forceFill(['status' => 'postponed', 'status_before_postpone' => $from, 'postponed_until' => $until,
            'postpone_reason' => mb_substr(trim($reason), 0, 500), 'step_at' => now(), 'postponed_at' => now()])->save();
        $this->event($order, $actor, 'status_changed', $from, 'postponed', $reason, ['until' => $until]);
    }

    /** Reanuda una orden pospuesta en el mismo paso en que quedó (técnico asignado u oficina). */
    public function resume(User $actor, WorkOrder $order): void
    {
        $this->assertCanWork($actor, $order, allowClosed: true);
        if ($order->status !== 'postponed') {
            throw new AccessControlException('La orden no está pospuesta.');
        }
        $to = $order->assigned_employee_id ? ($order->status_before_postpone ?: 'assigned') : 'pending';
        if ($to === 'pending' && $order->assigned_employee_id) {
            $to = 'assigned';
        }
        // 2.32 · el SLA se pausó mientras estuvo pospuesta: el vencimiento se corre ese tiempo
        $due = $order->due_at && $order->postponed_at ? $order->due_at->copy()->addSeconds((int) $order->postponed_at->diffInSeconds(now())) : $order->due_at;
        $order->forceFill(['status' => $to, 'status_before_postpone' => null, 'postponed_until' => null, 'postpone_reason' => null, 'step_at' => now(),
            'due_at' => $due, 'postponed_at' => null, 'alert_sent_at' => null])->save();
        $this->event($order, $actor, 'status_changed', 'postponed', $to, 'Reanudada');
    }

    public function cancel(User $actor, WorkOrder $order, string $reason): void
    {
        $this->assertManage($actor);
        $this->assertOpen($order);
        $from = $order->status;
        $order->forceFill(['status' => 'cancelled', 'completed_at' => now(), 'resolution' => trim($reason)])->save();
        $this->event($order, $actor, 'status_changed', $from, 'cancelled', $reason);
    }

    /** Notas en la historia: solo la oficina. El técnico solo la ve. */
    public function note(User $actor, WorkOrder $order, string $text): void
    {
        $this->assertManage($actor);
        $this->event($order, $actor, 'note', null, null, trim($text));
    }

    /**
     * Guarda fotos de evidencia. El técnico solo puede subirlas en el paso «Subir evidencias»;
     * la oficina, en cualquier momento.
     *
     * @param  list<UploadedFile>  $files
     */
    public function addEvidence(User $actor, WorkOrder $order, array $files, ?string $caption): int
    {
        $this->assertCanWork($actor, $order, allowClosed: ! $this->isFieldOnly($actor));
        if ($this->isFieldOnly($actor) && $order->fieldStep() !== 'evidence') {
            throw new AccessControlException('Las evidencias se suben en el paso «Subir evidencias», después de marcar «En trabajo».');
        }
        $saved = [];
        foreach ($files as $file) {
            $path = $file->store('work-orders/'.$order->id, 'local');
            $saved[] = $order->evidence()->create([
                'user_id' => $actor->id, 'path' => $path,
                'original_name' => mb_substr($file->getClientOriginalName() ?: 'foto.jpg', 0, 190),
                'mime' => (string) $file->getMimeType(), 'size' => (int) $file->getSize(),
                'caption' => $caption ? mb_substr(trim($caption), 0, 255) : null,
            ])->original_name;
        }
        $order->forceFill(['step_at' => now()])->save();
        $this->event($order, $actor, 'evidence_added', null, null, $caption, ['files' => $saved]);

        return count($saved);
    }

    /**
     * 2.32 · Firma del cliente (imagen JPEG o PNG). El técnico firma en el paso «Subir evidencias»; la oficina, en cualquier momento.
     */
    public function saveSignature(User $actor, WorkOrder $order, string $image, string $signer): void
    {
        $this->assertCanWork($actor, $order, allowClosed: ! $this->isFieldOnly($actor));
        if ($this->isFieldOnly($actor) && $order->fieldStep() !== 'evidence') {
            throw new AccessControlException('La firma del cliente se toma en el paso «Subir evidencias».');
        }
        if ($this->isFieldOnly($actor)) {
            app(ServiceDocuments::class)->assertReadyToSign($order);   // 2.52 · contrato u hoja llenos antes de la firma (si se exige)
        }
        $signer = trim(preg_replace('/\s+/u', ' ', $signer));
        if (mb_strlen($signer) < 3) {
            throw new AccessControlException('Escriba el nombre de quien firma.');
        }
        $info = @getimagesizefromstring($image);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) || strlen($image) > 3_000_000) {
            throw new AccessControlException('La firma no se pudo leer. Vuelva a firmar.');
        }
        $ext = $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg';
        $path = 'work-orders/'.$order->id.'/firma-'.now()->format('YmdHis').'.'.$ext;
        \Illuminate\Support\Facades\Storage::disk('local')->put($path, $image);
        $old = $order->signature_path;
        $order->forceFill(['signature_path' => $path, 'signer_name' => mb_substr(self::properName($signer), 0, 120), 'signed_at' => now(),
            'client_absent_reason' => null, 'no_signature_approved_at' => null, 'no_signature_approved_by' => null, 'step_at' => now()])->save();
        if ($old && $old !== $path) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($old);
        }
        $this->event($order, $actor, 'signed', null, null, 'Firmó el cliente: '.$order->signer_name);
        app(ServiceDocuments::class)->onSigned($order);   // 2.52
    }

    /** 2.32 · Cliente no presente: sin firma, con el motivo. La oficina lo aprueba después. */
    public function markClientAbsent(User $actor, WorkOrder $order, string $reason): void
    {
        $this->assertCanWork($actor, $order, allowClosed: ! $this->isFieldOnly($actor));
        if ($this->isFieldOnly($actor) && $order->fieldStep() !== 'evidence') {
            throw new AccessControlException('Esto se indica en el paso «Subir evidencias».');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new AccessControlException('Explique por qué no firmó el cliente (al menos 5 caracteres).');
        }
        if ($order->signature_path) {
            throw new AccessControlException('El cliente ya firmó esta orden.');
        }
        $order->forceFill(['client_absent_reason' => mb_substr($reason, 0, 500), 'no_signature_approved_at' => null,
            'no_signature_approved_by' => null, 'step_at' => now()])->save();
        $this->event($order, $actor, 'client_absent', null, null, 'Cliente no presente (sin firma): '.$reason);
        app(ServiceDocuments::class)->onSigned($order);   // 2.52
    }

    /** 2.32 · La oficina aprueba una orden sin firma por cliente no presente. */
    public function approveNoSignature(User $actor, WorkOrder $order): void
    {
        $this->assertManage($actor);
        if ($order->signatureState() !== 'absent') {
            throw new AccessControlException('Esta orden no tiene una falta de firma por aprobar.');
        }
        $order->forceFill(['no_signature_approved_at' => now(), 'no_signature_approved_by' => $actor->id])->save();
        $this->event($order, $actor, 'no_signature_approved', null, null, 'Aprobada sin firma del cliente');
    }

    private static function properName(string $name): string
    {
        return mb_convert_case(mb_strtolower($name), MB_CASE_TITLE);
    }

    /** Técnico sin permisos de oficina: sigue la secuencia estricta. */
    public function isFieldOnly(User $actor): bool
    {
        return ! $actor->hasPermission('orders.manage');
    }

    /**
     * Cierra el ticket en DomISP. Necesita el id de personal de DomISP del técnico
     * (o de quien cierra). Si falla, queda pendiente y la sincronización lo reintenta.
     */
    public function closeRemote(WorkOrder $order, ?User $actor = null): bool
    {
        if (! $order->domisp_order_id || ! in_array($order->remote_close_state, ['pending', 'mapping_required', 'failed'], true)) {
            return false;
        }
        $staffId = $order->technician?->domisp_staff_id ?? $actor?->employee?->domisp_staff_id;
        if (! $staffId) {
            $this->remoteState($order, 'mapping_required', 'Falta enlazar al técnico con su usuario de DomISP (Integraciones → DomISP).', $actor);

            return false;
        }
        try {
            $this->domisp->closeOrder((int) $order->domisp_order_id, (int) $staffId, self::closingNote($order));
        } catch (DomispException $e) {
            $this->remoteState($order, 'failed', $e->getMessage(), $actor);

            return false;
        }
        $order->forceFill(['remote_close_state' => 'closed', 'remote_close_error' => null, 'domisp_status' => 'closed', 'remote_synced_at' => now()])->save();
        $this->event($order, $actor, 'remote_closed', null, null, 'Ticket cerrado en DomISP');

        return true;
    }

    /** 2.34 · Comentario del cierre en DomISP: qué se hizo y el resultado de la encuesta de satisfacción. */
    public static function closingNote(WorkOrder $order): string
    {
        $note = (string) ($order->resolution ?: 'Orden completada en el Portal KN.');
        $survey = $order->survey()->first();
        $extra = match (true) {
            $survey !== null => $survey->summary(),
            $order->survey_status === 'no_answer' => 'Encuesta de satisfacción: el cliente no contestó.',
            $order->survey_status === 'refused' => 'Encuesta de satisfacción: el cliente no quiso responder.',
            default => null,
        };

        return $extra ? $note."\n\n".$extra : $note;
    }

    /* ---------------------------------------------------------------- */

    private function shouldCloseRemote(WorkOrder $order): bool
    {
        return $order->source === 'domisp' && $order->domisp_order_id && $order->type?->domisp_closable
            && (bool) $this->domisp->settings()->option('close_remote', true) && $order->remote_close_state !== 'closed';
    }

    private function remoteState(WorkOrder $order, string $state, string $error, ?User $actor): void
    {
        $changed = $order->remote_close_state !== $state || $order->remote_close_error !== $error;
        $order->forceFill(['remote_close_state' => $state, 'remote_close_error' => mb_substr($error, 0, 1000)])->save();
        if ($changed) {
            $this->event($order, $actor, 'remote_close_failed', null, null, $error);
        }
    }

    public static function canWork(User $user, WorkOrder $order): bool
    {
        return $user->hasPermission('orders.manage')
            || ($user->hasPermission('orders.own') && $user->employee_id && $order->hasWorker($user->employee_id));   // 2.33 · también los compañeros
    }

    private function assertCanWork(User $actor, WorkOrder $order, bool $allowClosed = false): void
    {
        if (! self::canWork($actor, $order)) {
            throw new AccessControlException('Solo la oficina o el técnico asignado pueden trabajar esta orden.');
        }
        if (! $allowClosed) {
            $this->assertOpen($order);
        }
    }

    private function assertManage(User $actor): void
    {
        if (! $actor->hasPermission('orders.manage')) {
            throw new AccessControlException('No tiene permiso para administrar órdenes.');
        }
    }

    private function assertOpen(WorkOrder $order): void
    {
        if (! $order->isOpen()) {
            throw new AccessControlException('La orden ya está cerrada.');
        }
    }

    private function event(WorkOrder $order, ?User $actor, string $type, ?string $from, ?string $to, ?string $comment = null, ?array $details = null): void
    {
        if ($actor && $this->gps) {
            $details = ($details ?? []) + ['gps' => $this->gps];
        }
        WorkOrderEvent::create([
            'work_order_id' => $order->id, 'user_id' => $actor?->id, 'type' => $type,
            'from_status' => $from, 'to_status' => $to, 'comment' => $comment, 'details' => $details,
        ]);
    }

    public function recordRemoteEvent(WorkOrder $order, string $type, ?string $from, ?string $to, string $comment, ?array $details = null): void
    {
        $this->event($order, null, $type, $from, $to, $comment, $details);
    }
}
