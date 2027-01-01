<?php

namespace App\Domain\Identity;

use App\Domain\Audit\AuditLogger;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/**
 * 2.56 · Eliminar un usuario «desde la raíz» (solo superusuarios, con doble confirmación): se borra la cuenta, su ficha de
 * empleado (opcional) y todo lo que depende de ellas según las llaves de la base:
 *  - lo que solo existe por esa persona (asistencia, ubicaciones, permisos, documentos, dispositivos, chat, rostro…) se BORRA;
 *  - lo que es de la empresa y solo la menciona (órdenes, cierres, combustible, auditoría…) se CONSERVA sin el nombre
 *    (la referencia queda vacía).
 * Los archivos de las filas borradas (fotos, documentos) también se borran del disco. No se puede deshacer.
 */
class RootPurge
{
    private const MAX_DEPTH = 6;

    /** @var array<string, list<array{table:string,column:string,rule:string,nullable:bool,has_id:bool}>> */
    private array $refs = [];

    /** @var array<string, array{delete:int, null:int}> */
    private array $plan = [];

    /** @var list<string> */
    private array $files = [];

    /** @var array<string, int> registros de la empresa que exigen saber quién los hizo (impiden el borrado total) */
    private array $blockers = [];

    private const BLOCKER_LABELS = [
        'daily_closings' => 'cierres de caja', 'shift_openings' => 'aperturas de turno', 'shift_attendance' => 'asistencias registradas a otros',
        'brigades' => 'brigadas que lidera',
    ];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /** Vista previa: qué se borra y qué se conserva, por tabla. */
    public function preview(User $user, bool $withEmployee): array
    {
        $this->plan = [];
        $this->files = [];
        $this->blockers = [];
        foreach ($this->roots($user, $withEmployee) as [$table, $id]) {
            $this->walk($table, [$id], false, 0);
        }
        ksort($this->plan);

        return ['tables' => $this->plan, 'blockers' => $this->blockers, 'files' => count(array_unique($this->files)),
            'deleted' => array_sum(array_column($this->plan, 'delete')), 'kept' => array_sum(array_column($this->plan, 'null'))];
    }

    public function purge(User $actor, User $user, bool $withEmployee, string $confirmUsername, string $actorPassword, string $reason): array
    {
        if (! $actor->isSuperuser()) {
            throw new AccessControlException('Solo un superusuario puede eliminar desde la raíz.');
        }
        if ($actor->is($user)) {
            throw new AccessControlException('No puede eliminar su propio usuario.');
        }
        if ($user->isSuperuser() && ! $user->isDeleted() && User::where('id', '!=', $user->id)->where('is_active', true)
                ->whereHas('roles', fn ($r) => $r->where('slug', User::SUPERUSER_ROLE))->count() === 0) {
            throw new AccessControlException('Debe quedar al menos un superusuario activo.');
        }
        $expected = $user->isDeleted() ? ($user->deleted_username ?? $user->username) : $user->username;
        if (! hash_equals(mb_strtolower($expected), mb_strtolower(trim($confirmUsername)))) {
            throw new AccessControlException('Primera confirmación: escriba exactamente el nombre de usuario ('.$expected.').');
        }
        if (! Hash::check($actorPassword, $actor->password)) {
            throw new AccessControlException('Segunda confirmación: su contraseña no es correcta.');
        }
        $summary = $this->preview($user, $withEmployee);
        if ($summary['blockers']) {
            throw new AccessControlException('No se puede borrar desde la raíz: tiene registros de la empresa que deben conservar quién los hizo ('
                .self::describeBlockers($summary['blockers']).'). Use «Eliminar usuario» (lo retira y conserva ese historial) o reasigne esos registros primero.');
        }
        $who = ['id' => $user->id, 'username' => $expected, 'employee_id' => $withEmployee ? $user->employee_id : null];
        if ($fp = \App\Models\FaceProfile::where('user_id', $user->id)->first()) {
            app(\App\Domain\Identity\Face\FaceAuth::class)->remove($fp);   // fotos y huella facial fuera del disco
        }
        $this->files = [];
        DB::transaction(function () use ($user, $withEmployee) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            foreach ($this->roots($user, $withEmployee) as [$table, $id]) {
                $this->walk($table, [$id], true, 0);
                $this->collectFiles($table, 'id', [$id]);
                DB::table($table)->where('id', $id)->delete();
            }
        });
        $gone = 0;
        foreach (array_unique($this->files) as $f) {
            if (Storage::disk('local')->exists($f) && Storage::disk('local')->delete($f)) {
                $gone++;
            }
        }
        // queda solo una nota en la auditoría (sin los datos borrados)
        $this->audit->record('users.purged', $actor, 'User', $who, ['rows_deleted' => $summary['deleted'], 'rows_kept_without_name' => $summary['kept'],
            'files_deleted' => $gone, 'tables' => array_keys($summary['tables'])], $reason);

        return $summary + ['files_deleted' => $gone];
    }

    public static function describeBlockers(array $blockers): string
    {
        return collect($blockers)->map(fn ($n, $k) => (self::BLOCKER_LABELS[explode('.', $k)[0]] ?? $k).': '.$n)->implode(', ');
    }

    /** @return list<array{0:string,1:int}> */
    private function roots(User $user, bool $withEmployee): array
    {
        $out = [];
        if ($withEmployee && $user->employee_id) {
            $out[] = ['employees', (int) $user->employee_id];
        }
        $out[] = ['users', $user->id];

        return $out;
    }

    /** Recorre las tablas que apuntan a $table.id. En modo ejecutar, borra o vacía la referencia. */
    private function walk(string $table, array $ids, bool $exec, int $depth): void
    {
        if (! $ids || $depth > self::MAX_DEPTH) {
            return;
        }
        foreach ($this->refsTo($table) as $ref) {
            $q = DB::table($ref['table'])->whereIn($ref['column'], $ids);
            if ($ref['table'] === $table) {
                $q->whereNotIn('id', $ids);   // autorreferencia: no tocar las filas que ya se van
            }
            $count = (clone $q)->count();
            if ($count === 0) {
                continue;
            }
            $key = $ref['table'].'.'.$ref['column'];
            // columna obligatoria «…_by» o «leader_…» sin borrado en cascada: es un registro de la empresa hecho por esta persona
            if (! $ref['nullable'] && $ref['rule'] !== 'CASCADE' && preg_match('/(_by|^leader_\w+)$/', $ref['column'])) {
                $this->blockers[$key] = ($this->blockers[$key] ?? 0) + $count;
                continue;
            }
            $delete = $ref['rule'] === 'CASCADE' || (! $ref['nullable'] && $ref['rule'] !== 'SET NULL');
            $this->plan[$key] ??= ['delete' => 0, 'null' => 0];
            $this->plan[$key][$delete ? 'delete' : 'null'] += $count;
            if ($delete) {
                if ($ref['has_id']) {
                    $childIds = (clone $q)->pluck('id')->map(fn ($v) => (int) $v)->all();
                    $this->walk($ref['table'], $childIds, $exec, $depth + 1);
                    $this->collectFiles($ref['table'], 'id', $childIds);
                } else {
                    $this->collectFiles($ref['table'], $ref['column'], $ids);
                }
                if ($exec) {
                    $q->delete();
                }
            } elseif ($exec && $ref['rule'] !== 'SET NULL') {
                $q->update([$ref['column'] => null]);
            }
        }
    }

    /** Llaves foráneas que apuntan a $table.id, con su regla al borrar y si la columna acepta vacío. */
    private function refsTo(string $table): array
    {
        if (! isset($this->refs[$table])) {
            $rows = DB::select("SELECT k.TABLE_NAME AS t, k.COLUMN_NAME AS c, r.DELETE_RULE AS rule, col.IS_NULLABLE AS nullable,
                    (SELECT COUNT(*) FROM information_schema.COLUMNS x WHERE x.TABLE_SCHEMA = k.TABLE_SCHEMA AND x.TABLE_NAME = k.TABLE_NAME AND x.COLUMN_NAME = 'id') AS has_id
                FROM information_schema.KEY_COLUMN_USAGE k
                JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
                JOIN information_schema.COLUMNS col ON col.TABLE_SCHEMA = k.TABLE_SCHEMA AND col.TABLE_NAME = k.TABLE_NAME AND col.COLUMN_NAME = k.COLUMN_NAME
                WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = ? AND k.REFERENCED_COLUMN_NAME = 'id'", [$table]);
            $this->refs[$table] = array_map(fn ($r) => ['table' => $r->t, 'column' => $r->c, 'rule' => strtoupper($r->rule),
                'nullable' => $r->nullable === 'YES', 'has_id' => (int) $r->has_id > 0], $rows);
        }

        return $this->refs[$table];
    }

    /** Rutas de archivos privados guardadas en las filas que se borran (columnas *path*, *file*, *photo*, *attachment*). */
    private function collectFiles(string $table, string $column, array $ids): void
    {
        static $cols = [];
        $cols[$table] ??= collect(DB::select('SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]))
            ->pluck('c')->filter(fn ($c) => preg_match('/(path|file|photo|attachment|image|signature|document)s?$/i', $c) && ! str_ends_with($c, '_id'))->values()->all();
        if (! $cols[$table] || ! $ids) {
            return;
        }
        foreach (DB::table($table)->whereIn($column, $ids)->get($cols[$table]) as $row) {
            foreach ((array) $row as $v) {
                if (! is_string($v) || $v === '') {
                    continue;
                }
                $list = str_starts_with($v, '[') ? (json_decode($v, true) ?: []) : [$v];
                foreach ($list as $p) {
                    if (is_string($p) && ! str_contains($p, '..') && ! str_starts_with($p, 'http') && strlen($p) < 400) {
                        $this->files[] = ltrim($p, '/');
                    }
                }
            }
        }
    }
}
