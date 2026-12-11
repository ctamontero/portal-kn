<?php

namespace App\Domain\Fleet;

use App\Domain\Audit\AuditLogger;
use App\Integration\Push\PushNotifier;
use App\Integration\WhatsApp\WhatsAppClient;
use App\Models\MaintenancePlan;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * 2.20 · Alertas del mantenimiento programado: cuando un plan entra en «pronto» o «vencido» se avisa a los gerentes y
 * superusuarios por la app (push), por WhatsApp y por correo. Un mismo estado se avisa una vez; si sigue vencido,
 * se repite cada semana. Al registrar el mantenimiento o cambiar el plan, empieza de nuevo.
 */
class MaintenanceAlerts
{
    public const REPEAT_OVERDUE_DAYS = 7;

    public function __construct(private readonly PushNotifier $push, private readonly WhatsAppClient $wa, private readonly AuditLogger $audit) {}

    /** @return array{plans: int, push: int, whatsapp: int, email: int, recipients: int} */
    public function run(): array
    {
        $out = ['plans' => 0, 'push' => 0, 'whatsapp' => 0, 'email' => 0, 'recipients' => 0];
        $plans = MaintenancePlan::with('vehicle')->where('active', true)->get()
            ->filter(fn (MaintenancePlan $p) => $p->vehicle && $p->vehicle->status !== 'inactive')
            ->map(fn (MaintenancePlan $p) => [$p, $p->state($p->vehicle->odometer_km)])
            ->filter(fn ($x) => $x[1] !== 'ok' && $this->due($x[0], $x[1]))->values();
        if ($plans->isEmpty()) {
            return $out;
        }
        $people = self::recipients();
        $out['recipients'] = $people->count();
        foreach ($plans as [$plan, $state]) {
            [$title, $body] = self::message($plan, $state);
            foreach ($people as $u) {
                try {
                    $out['push'] += $this->push->toUser($u->id, $title, $body, ['type' => 'maintenance', 'vehicle_id' => (string) $plan->vehicle_id], 'ordenes');
                } catch (\Throwable $e) {
                    Log::warning('Alerta de mantenimiento (push): '.$e->getMessage());
                }
                $phone = $u->employee?->whatsappNumber();   // 2.37 · la flota que usa ahora (Kamsys MDM) o el teléfono de su ficha
                if ($phone && $this->wa->enabled()) {
                    $r = $this->wa->sendText($phone, '*'.$title."*\n".$body);
                    $out['whatsapp'] += $r['ok'] ? 1 : 0;
                    if (! $r['ok']) {
                        Log::info('Alerta de mantenimiento (WhatsApp) a +'.$phone.': '.$r['error']);
                    }
                }
            }
            $emails = $people->map(fn (User $u) => $u->email ?: $u->employee?->email)->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))->unique()->values()->all();
            if ($emails) {
                try {
                    Mail::raw($body."\n\n— Portal KN · Flotilla", fn ($m) => $m->to($emails)->subject($title));
                    $out['email'] += count($emails);
                } catch (\Throwable $e) {
                    Log::warning('Alerta de mantenimiento (correo): '.$e->getMessage());
                }
            }
            $plan->forceFill(['alerted_state' => $state, 'alerted_at' => now()])->save();
            $this->audit->record('fleet.maintenance_alert', null, $plan, null, ['state' => $state, 'recipients' => $people->pluck('id')->all()]);
            $out['plans']++;
        }

        return $out;
    }

    /** Un estado nuevo se avisa; el vencido se repite cada semana. */
    private function due(MaintenancePlan $plan, string $state): bool
    {
        if ($plan->alerted_state !== $state) {
            return $state === 'overdue' || $plan->alerted_state !== 'overdue';
        }

        return $state === 'overdue' && (! $plan->alerted_at || $plan->alerted_at->lte(now()->subDays(self::REPEAT_OVERDUE_DAYS)));
    }

    /** Gerentes y superusuarios activos. */
    public static function recipients(): Collection
    {
        return User::with(['employee', 'roles'])->where('is_active', true)->whereNull('deleted_at')
            ->whereHas('roles', fn ($q) => $q->whereIn('slug', [User::SUPERUSER_ROLE, 'gerente']))->get();
    }

    /** @return array{0: string, 1: string} */
    public static function message(MaintenancePlan $plan, string $state): array
    {
        $v = $plan->vehicle;
        $title = ($state === 'overdue' ? 'Mantenimiento VENCIDO' : 'Mantenimiento próximo').': '.$v->code.($v->plate ? ' ('.$v->plate.')' : '');
        $body = $plan->name.' · próximo: '.$plan->dueText().' · kilometraje actual: '.number_format((int) $v->odometer_km).' km'
            .($v->driver ? ' · asignado a '.$v->driver->fullName() : '')
            .($plan->tasks ? "\nTrabajos a realizar: ".$plan->tasks : '');

        return [$title, $body];
    }
}
