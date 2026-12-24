<?php

namespace App\Models\Recruitment;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.45 · Una evaluación aplicada a un candidato, con su orden aleatorio, respuestas y resultado. */
class Assessment extends Model
{
    public const STATUSES = ['created' => 'Enlace creado', 'started' => 'En curso', 'submitted' => 'Completada', 'expired' => 'Tiempo vencido', 'cancelled' => 'Anulada'];

    protected $table = 'recruitment_assessments';

    protected $fillable = ['candidate_id', 'test_version_id', 'version_sha256', 'mode', 'token', 'status', 'layout', 'time_limit_minutes', 'started_at', 'deadline_at',
        'submitted_at', 'answers', 'result', 'total', 'channel', 'events', 'relay_state', 'relay_synced_at', 'created_by'];

    protected function casts(): array
    {
        return ['layout' => 'array', 'answers' => 'array', 'result' => 'array', 'events' => 'array', 'started_at' => 'datetime', 'deadline_at' => 'datetime',
            'submitted_at' => 'datetime', 'relay_synced_at' => 'datetime', 'total' => 'float'];
    }

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class, 'candidate_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(TestVersion::class, 'test_version_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isFinished(): bool
    {
        return in_array($this->status, ['submitted', 'expired'], true);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['created', 'started'], true);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function secondsLeft(): ?int
    {
        return $this->deadline_at ? max(0, now()->diffInSeconds($this->deadline_at, false)) : null;
    }
}
