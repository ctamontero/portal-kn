<?php

namespace App\Domain\Site;

use App\Domain\Audit\AuditLogger;
use App\Domain\Ftth\FtthService;
use App\Integration\Push\PushNotifier;
use App\Models\SiteRequest;
use App\Models\User;
use Illuminate\Database\QueryException;

/** 2.11 · Fase 10: cobertura pública (sin revelar la red) y solicitudes que llegan a la oficina. */
class SiteService
{
    public const PUBLIC_MESSAGES = [
        'available' => '¡Buenas noticias! Tenemos fibra óptica en su zona. Déjenos sus datos y le llamamos para instalar.',
        'coverage' => 'Su casa está dentro de nuestra zona de servicio. Déjenos sus datos y un técnico confirma la instalación.',
        'nearby' => 'Nuestra red está cerca de su casa. Déjenos sus datos y un técnico revisa si podemos llegar.',
        'outside' => 'Todavía no llegamos a esa zona, pero estamos creciendo. Déjenos sus datos y le avisamos.',
    ];

    public function __construct(private readonly FtthService $ftth, private readonly AuditLogger $audit, private readonly PushNotifier $push)
    {
    }

    /** @return array{status: string, available: bool, message: string} */
    public function coverage(float $lat, float $lng): array
    {
        $status = $this->ftth->feasibility($lat, $lng)['status'];

        return ['status' => $status, 'available' => $status === 'available', 'message' => self::PUBLIC_MESSAGES[$status]];
    }

    /** @param  array<string, mixed>  $data */
    public function submit(array $data, ?string $ip): SiteRequest
    {
        $coverage = isset($data['latitude'], $data['longitude']) && $data['latitude'] !== null && $data['longitude'] !== null
            ? $this->ftth->feasibility((float) $data['latitude'], (float) $data['longitude'])['status'] : null;
        $attrs = [
            'kind' => $data['kind'] ?? 'service', 'name' => trim((string) $data['name']), 'phone' => trim((string) $data['phone']),
            'email' => $data['email'] ?? null, 'address' => $data['address'] ?? null, 'plan' => $data['plan'] ?? null,
            'message' => $data['message'] ?? null, 'latitude' => $data['latitude'] ?? null, 'longitude' => $data['longitude'] ?? null,
            'coverage' => $coverage, 'status' => 'new', 'ip' => $ip,
        ];
        $req = null;
        for ($try = 0; $try < 3 && ! $req; $try++) {
            try {
                $req = SiteRequest::create($attrs + ['code' => SiteRequest::nextCode()]);
            } catch (QueryException $e) {
                if ($try === 2) {
                    throw $e;
                }
            }
        }
        $this->audit->record('site.request_received', null, $req, null, ['code' => $req->code, 'kind' => $req->kind, 'coverage' => $coverage]);
        $this->notify($req);

        return $req;
    }

    public function update(User $by, SiteRequest $req, string $status, ?string $notes): void
    {
        $before = $req->only(['status', 'notes']);
        $req->forceFill(['status' => $status, 'notes' => $notes, 'handled_by' => $by->id, 'handled_at' => now()])->save();
        $this->audit->record('site.request_updated', $by, $req, $before, $req->only(['status', 'notes']));
    }

    private function notify(SiteRequest $req): void
    {
        User::where('is_active', true)->get()->filter(fn (User $u) => $u->hasPermission('site.requests'))->each(function (User $u) use ($req) {
            try {
                $this->push->toUser($u->id, '🌐 Solicitud desde el sitio', $req->code.' · '.$req->name.' · '.(SiteRequest::KINDS[$req->kind] ?? ''),
                    ['type' => 'site_request', 'id' => (string) $req->id], 'avisos');
            } catch (\Throwable) {
                // el aviso no impide guardar la solicitud
            }
        });
    }
}
