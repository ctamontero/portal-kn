<?php

namespace App\Models;

use App\Models\Concerns\FleetExpense;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Mantenimiento hecho o reparación de una avería, con costo y taller. */
class MaintenanceRecord extends Model
{
    use FleetExpense;

    public const KINDS = ['preventivo' => 'Mantenimiento', 'reparacion' => 'Reparación'];

    protected $fillable = ['vehicle_id', 'maintenance_plan_id', 'user_id', 'kind', 'description', 'workshop', 'performed_at', 'odometer_km',
        'amount', 'payment', 'invoice_path', 'status', 'reviewed_by', 'reviewed_at', 'review_note', 'sicf_reference', 'sicf_synced_at'];

    protected function casts(): array
    {
        return ['performed_at' => 'date', 'reviewed_at' => 'datetime', 'sicf_synced_at' => 'datetime', 'amount' => 'decimal:2', 'odometer_km' => 'integer'];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlan::class, 'maintenance_plan_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}
