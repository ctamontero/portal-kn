<?php

namespace App\Models;

use App\Models\Concerns\FleetExpense;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Carga de combustible (galones, monto, kilometraje y foto del recibo). */
class FuelLoad extends Model
{
    use FleetExpense;

    protected $fillable = ['vehicle_id', 'employee_id', 'user_id', 'loaded_at', 'odometer_km', 'gallons', 'amount', 'station', 'payment',
        'receipt_path', 'status', 'reviewed_by', 'reviewed_at', 'review_note', 'sicf_reference', 'sicf_synced_at', 'legacy_id',
        // 2.12 · datos del comprobante
        'price_per_gallon', 'itbis', 'fuel_type', 'supplier_rnc', 'ncf', 'receipt_date', 'security_code', 'receipt_payment_method', 'ai_confidence'];

    /** Campos del comprobante (todos opcionales). */
    public const RECEIPT_FIELDS = ['price_per_gallon', 'itbis', 'fuel_type', 'supplier_rnc', 'ncf', 'receipt_date', 'security_code', 'receipt_payment_method', 'ai_confidence'];

    protected function casts(): array
    {
        return ['loaded_at' => 'datetime', 'reviewed_at' => 'datetime', 'sicf_synced_at' => 'datetime', 'gallons' => 'decimal:3', 'amount' => 'decimal:2', 'odometer_km' => 'integer',
            'price_per_gallon' => 'decimal:2', 'itbis' => 'decimal:2', 'receipt_date' => 'date'];
    }

    /** Sin NCF o sin RNC de la estación el gasto no da crédito fiscal. */
    public function missingFiscalData(): bool
    {
        return ! $this->ncf || ! $this->supplier_rnc;
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Rendimiento desde la carga anterior (km por galón, suponiendo tanque lleno). */
    public function kmPerGallon(): ?float
    {
        $prev = self::where('vehicle_id', $this->vehicle_id)->where('status', '!=', 'rejected')->where('id', '!=', $this->id)
            ->where('loaded_at', '<', $this->loaded_at)->orderByDesc('loaded_at')->first();
        $km = $prev ? $this->odometer_km - $prev->odometer_km : null;

        return $km !== null && $km > 0 && (float) $this->gallons > 0 ? round($km / (float) $this->gallons, 1) : null;
    }
}
