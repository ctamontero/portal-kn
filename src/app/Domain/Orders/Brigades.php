<?php

namespace App\Domain\Orders;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Models\Brigade;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 2.33 · Brigadas del día: la secretaría las arma al abrir el turno (o copia las de ayer). Al asignar una orden a una
 * brigada, el jefe queda como técnico principal (el que cierra en DomISP) y los compañeros también la ven y la trabajan.
 */
class Brigades
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /** @return Collection<int, Brigade> */
    public function forDate(Carbon $date): Collection
    {
        return Brigade::with(['leader', 'members'])->whereDate('work_date', $date->toDateString())->orderBy('id')->get();
    }

    public function of(int $employeeId, ?Carbon $date = null): ?Brigade
    {
        $date ??= today();

        return Brigade::with(['leader', 'members'])->whereDate('work_date', $date->toDateString())
            ->whereHas('members', fn ($q) => $q->whereKey($employeeId))->first();
    }

    /** Técnicos que pueden ir en una brigada: activos y con usuario de campo. */
    public function technicians(): Collection
    {
        return Employee::where('status', 'active')->with('user.roles')->orderBy('first_name')->orderBy('last_name')->get()
            ->filter(fn (Employee $e) => $e->user?->is_active && $e->user->hasPermission('orders.own'))->values();
    }

    /**
     * Guarda las brigadas de un día. $rows: [['leader' => id, 'members' => [id, …]], …]; las filas vacías se ignoran.
     *
     * @return int brigadas guardadas
     */
    public function save(User $actor, Carbon $date, array $rows): int
    {
        if ($date->lt(today())) {
            throw new AccessControlException('Las brigadas de días anteriores no se cambian.');
        }
        $valid = $this->technicians()->pluck('id')->all();
        $clean = [];
        $seen = [];
        foreach ($rows as $i => $row) {
            $leader = (int) ($row['leader'] ?? 0);
            $members = array_values(array_unique(array_filter(array_map('intval', (array) ($row['members'] ?? [])), fn ($id) => $id && $id !== $leader)));
            if (! $leader && ! $members) {
                continue;
            }
            $n = count($clean) + 1;
            if (! $leader) {
                throw new AccessControlException("Brigada {$n}: elija el jefe de la brigada.");
            }
            if (! $members) {
                throw new AccessControlException("Brigada {$n}: agregue al menos un compañero.");
            }
            foreach (array_merge([$leader], $members) as $id) {
                if (! in_array($id, $valid, true)) {
                    throw new AccessControlException("Brigada {$n}: hay un empleado que no es técnico activo.");
                }
                if (isset($seen[$id])) {
                    throw new AccessControlException('Un técnico no puede estar en dos brigadas el mismo día ('.Employee::find($id)?->fullName().').');
                }
                $seen[$id] = true;
            }
            $clean[] = ['leader' => $leader, 'members' => $members];
        }

        DB::transaction(function () use ($actor, $date, $clean) {
            $existing = $this->forDate($date)->values();
            $before = $existing->map(fn (Brigade $b) => $b->label())->all();
            DB::table('brigade_members')->whereDate('work_date', $date->toDateString())->delete();
            foreach ($clean as $i => $row) {
                $b = $existing[$i] ?? new Brigade(['work_date' => $date->toDateString(), 'created_by' => $actor->id]);
                $b->forceFill(['name' => 'Brigada '.($i + 1), 'leader_employee_id' => $row['leader']])->save();
                $b->members()->attach(collect(array_merge([$row['leader']], $row['members']))
                    ->mapWithKeys(fn ($id) => [$id => ['work_date' => $date->toDateString()]])->all());
            }
            foreach ($existing->slice(count($clean)) as $extra) {
                $extra->delete();
            }
            $this->audit->record('brigades.saved', $actor, null, ['date' => $date->toDateString(), 'brigades' => $before],
                ['date' => $date->toDateString(), 'brigades' => $this->forDate($date)->map(fn (Brigade $b) => $b->label())->all()]);
        });

        return count($clean);
    }

    /** Copia las brigadas del último día que tuvo (sin pasar de 14 días atrás), solo con técnicos todavía activos. */
    public function copyPrevious(User $actor, Carbon $date): int
    {
        $last = Brigade::whereDate('work_date', '<', $date->toDateString())->whereDate('work_date', '>=', $date->copy()->subDays(14)->toDateString())
            ->max('work_date');
        if (! $last) {
            throw new AccessControlException('No hay brigadas de los últimos 14 días para copiar.');
        }
        $valid = $this->technicians()->pluck('id')->all();
        $rows = $this->forDate(Carbon::parse($last))->map(fn (Brigade $b) => [
            'leader' => in_array($b->leader_employee_id, $valid, true) ? $b->leader_employee_id : 0,
            'members' => $b->partners()->pluck('id')->filter(fn ($id) => in_array($id, $valid, true))->values()->all(),
        ])->filter(fn ($r) => $r['leader'] && $r['members'])->values()->all();

        return $this->save($actor, $date, $rows);
    }
}
