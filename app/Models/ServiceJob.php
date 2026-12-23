<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable([
    'company_id', 'branch_id', 'customer_id', 'number', 'status', 'received_date',
    'customer_name', 'customer_phone', 'device_brand', 'device_model', 'imei_1', 'imei_2',
    'accessories', 'accessories_note', 'problem', 'condition_notes', 'estimated_delivery_date',
    'estimated_cost', 'advance_paid', 'work_done', 'service_charge', 'parts_total', 'discount',
    'total', 'cost_total', 'paid_on_delivery', 'paid_later', 'warranty_days', 'notes', 'created_by',
    'started_at', 'completed_at', 'delivered_at', 'cancelled_at',
])]
class ServiceJob extends Model
{
    use BelongsToCompany;

    public const STATUSES = ['received', 'in_progress', 'ready', 'delivered', 'cancelled'];

    /** Statuses in which intake details, parts and charges can still be changed. */
    public const EDITABLE_STATUSES = ['received', 'in_progress'];

    public const ACCESSORIES = ['phone', 'sim', 'memory_card', 'charger', 'box', 'other'];

    protected $appends = ['balance_due'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'received_date' => 'date:Y-m-d',
            'estimated_delivery_date' => 'date:Y-m-d',
            'accessories' => 'array',
            'estimated_cost' => 'float',
            'advance_paid' => 'float',
            'service_charge' => 'float',
            'parts_total' => 'float',
            'discount' => 'float',
            'total' => 'float',
            'cost_total' => 'float',
            'paid_on_delivery' => 'float',
            'paid_later' => 'float',
            'warranty_days' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * What the customer still owes: the bill less the advance, anything paid on delivery and dues collected since.
     * While the job is on the bench and not yet billed, the estimate stands in for the bill.
     */
    protected function balanceDue(): Attribute
    {
        return Attribute::get(function (): float {
            if ($this->status === 'cancelled') {
                return 0.0;
            }

            if ($this->isEditable()) {
                $expected = (float) $this->total > 0 ? (float) $this->total : (float) ($this->estimated_cost ?? 0);

                return max(0.0, round($expected - (float) $this->advance_paid, 2));
            }

            return round((float) $this->total - (float) $this->advance_paid - (float) $this->paid_on_delivery - (float) $this->paid_later, 2);
        });
    }

    /**
     * A job finished with nothing on its bill (no parts, no service charge) is charged what the
     * customer was quoted: the estimated cost becomes the service charge.
     */
    public function chargeEstimateIfUnbilled(): void
    {
        $estimate = (float) ($this->estimated_cost ?? 0);

        if ($estimate > 0 && round((float) $this->parts_total + (float) $this->service_charge, 2) <= 0) {
            $this->fill(['service_charge' => $estimate, 'discount' => 0, 'total' => $estimate]);
        }
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE_STATUSES, true);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ServiceJobItem::class);
    }

    public function payments(): MorphMany
    {
        return $this->morphMany(Payment::class, 'payable')->orderBy('id');
    }
}
