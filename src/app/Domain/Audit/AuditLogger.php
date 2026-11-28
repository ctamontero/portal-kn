<?php

namespace App\Domain\Audit;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Punto único para escribir la auditoría de cambios. */
class AuditLogger
{
    public function record(
        string $action,
        ?User $actor,
        Model|string|null $entity = null,
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
    ): AuditLog {
        [$type, $id] = match (true) {
            $entity instanceof Model => [class_basename($entity), (string) $entity->getKey()],
            is_string($entity) => [$entity, null],
            default => [null, null],
        };
        $request = app()->runningInConsole() ? null : request();

        return AuditLog::create([
            'actor_id' => $actor?->getKey(),
            'action' => $action,
            'entity_type' => $type,
            'entity_id' => $id,
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'ip_address' => $request?->ip() ?? (app()->runningInConsole() ? 'consola' : null),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : 'artisan',
        ]);
    }
}
