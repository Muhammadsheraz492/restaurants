<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A delivery rider. float_amount is the cash they are holding — their float
 * plus any COD collected and not yet settled — and is moved only by
 * DeliveryService, so it can always be reconciled against the ledger.
 */
class Rider extends Model
{
    use BelongsToTenant;

    public const VEHICLE_BIKE = 'bike';
    public const VEHICLE_BICYCLE = 'bicycle';
    public const VEHICLE_SCOOTER = 'scooter';
    public const VEHICLE_CAR = 'car';
    public const VEHICLE_VAN = 'van';
    public const VEHICLE_PICKUP = 'pickup';
    public const VEHICLE_OTHER = 'other';

    protected $fillable = ['tenant_id', 'branch_id', 'user_id', 'employee_id', 'name', 'phone', 'vehicle', 'float_amount', 'is_active'];

    protected function casts(): array
    {
        return ['float_amount' => 'integer', 'is_active' => 'boolean'];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** Default vehicle choices available to every tenant. */
    public static function vehicleOptions(): array
    {
        return [
            self::VEHICLE_BIKE => 'Bike',
            self::VEHICLE_BICYCLE => 'Bicycle',
            self::VEHICLE_SCOOTER => 'Scooter',
            self::VEHICLE_CAR => 'Car',
            self::VEHICLE_VAN => 'Van',
            self::VEHICLE_PICKUP => 'Pickup truck',
            self::VEHICLE_OTHER => 'Other',
        ];
    }

    public static function normalizeVehicle(?string $vehicle): string
    {
        return match (strtolower(trim((string) $vehicle))) {
            'bike' => self::VEHICLE_BIKE,
            'bicycle' => self::VEHICLE_BICYCLE,
            'scooter' => self::VEHICLE_SCOOTER,
            'car' => self::VEHICLE_CAR,
            'van' => self::VEHICLE_VAN,
            'pickup', 'pickup truck', 'truck' => self::VEHICLE_PICKUP,
            default => self::VEHICLE_OTHER,
        };
    }
}