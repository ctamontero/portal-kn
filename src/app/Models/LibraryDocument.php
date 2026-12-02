<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 2.11 · Documento de la biblioteca (reglamentos, políticas, formularios…), con versiones y constancia de lectura. */
class LibraryDocument extends Model
{
    public const CATEGORIES = ['Reglamentos', 'Políticas', 'Procedimientos', 'Manuales', 'Guías técnicas', 'Formularios', 'Contratos individuales', 'Comunicados', 'Otros'];

    /** 2.24 · Secciones del KB: clave => [nombre, descripción, ícono, color]. */
    public const SECTIONS = [
        'onu' => ['ONU y equipos', 'Configurar y diagnosticar ONU de la OLT ZTE C300: Huawei, ZTE, HSGQ, Zikun, TP-Link…', '📡', '#008dd4'],
        'instalaciones' => ['Instalaciones', 'FTTH y radioenlace paso a paso, averías y reemplazos', '🛠️', '#173d91'],
        'manuales' => ['Manuales de entrenamiento', 'El manual operativo de cada puesto', '📘', '#127a46'],
        'politicas' => ['Políticas', 'Cómo se hace en Kamsys: instalaciones, soporte, datos, clientes y colegas', '⚖️', '#e30613'],
    ];

    public const VIDEO_MB = 400;

    public const STATUSES = ['active' => 'Publicado', 'missing_file' => 'Falta el archivo', 'archived' => 'Archivado'];

    public const EXTENSIONS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'jpg', 'jpeg', 'png', 'txt'];

    protected $fillable = ['title', 'code', 'category', 'kind', 'section', 'sort', 'description', 'body', 'version', 'audience', 'roles', 'requires_ack', 'status',
        'file_path', 'file_name', 'mime', 'size', 'sha256', 'video_path', 'video_name', 'video_mime', 'video_size',
        'legacy_id', 'published_at', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['roles' => 'array', 'body' => 'array', 'requires_ack' => 'boolean', 'version' => 'integer', 'size' => 'integer',
            'video_size' => 'integer', 'sort' => 'integer', 'published_at' => 'datetime'];
    }

    public function assets(): HasMany
    {
        return $this->hasMany(LibraryAsset::class);
    }

    public function isGuide(): bool
    {
        return $this->kind === 'guide';
    }

    public function hasVideo(): bool
    {
        return (bool) $this->video_path;
    }

    public function sectionInfo(): ?array
    {
        return self::SECTIONS[$this->section] ?? null;
    }

    /** Pasos de la guía (cada uno: title, text, image, tip, warning). */
    public function steps(): array
    {
        return array_values((array) ($this->body['steps'] ?? []));
    }

    public function versions(): HasMany
    {
        return $this->hasMany(LibraryVersion::class)->orderByDesc('version');
    }

    public function acknowledgments(): HasMany
    {
        return $this->hasMany(LibraryAcknowledgment::class);
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function hasFile(): bool
    {
        return (bool) $this->file_path;
    }

    public function humanVideoSize(): string
    {
        return number_format(((int) $this->video_size) / 1048576, 1).' MB';
    }

    /** ¿Va dirigido a este usuario? (la gestión ve todo) */
    public function isFor(User $user): bool
    {
        if ($user->hasPermission('library.manage')) {
            return true;
        }
        if ($this->status !== 'active') {
            return false;
        }

        return $this->audience !== 'roles' || $user->roles->pluck('slug')->intersect($this->roles ?? [])->isNotEmpty();
    }

    /** Documentos publicados que le tocan al usuario. */
    public function scopeVisibleTo(Builder $q, User $user): Builder
    {
        if ($user->hasPermission('library.manage')) {
            return $q;
        }
        $roles = $user->roles->pluck('slug')->all();

        return $q->where('status', 'active')->where(function ($q) use ($roles) {
            $q->where('audience', 'all');
            foreach ($roles as $slug) {
                $q->orWhereJsonContains('roles', $slug);
            }
        });
    }

    public function acknowledgedBy(User $user): ?LibraryAcknowledgment
    {
        return $this->acknowledgments()->where('user_id', $user->id)->where('version', $this->version)->first();
    }

    public function humanSize(): string
    {
        $b = (int) $this->size;

        return $b >= 1048576 ? number_format($b / 1048576, 1).' MB' : number_format(max(1, $b / 1024)).' KB';
    }
}
