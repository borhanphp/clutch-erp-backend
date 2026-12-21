<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable([
    'company_id', 'branch_id', 'customer_id', 'number', 'status', 'channel', 'order_date', 'customer_reference',
    'subtotal', 'discount_total', 'tax_total', 'total', 'cost_total', 'paid_total', 'notes', 'created_by',
    'confirmed_at', 'fulfilled_at',
])]
class SalesOrder extends Model
{
    use BelongsToCompany;

    public const STATUSES = ['draft', 'confirmed', 'fulfilled', 'cancelled'];

    /** Where the sale was made: a sales order raised in the back office, or a sale at the till. */
    public const CHANNELS = ['order', 'pos'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_date' => 'date:Y-m-d',
            'subtotal' => 'float',
            'discount_total' => 'float',
            'tax_total' => 'float',
            'total' => 'float',
            'cost_total' => 'float',
            'paid_total' => 'float',
            'confirmed_at' => 'datetime',
            'fulfilled_at' => 'datetime',
        ];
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
        return $this->hasMany(SalesOrderItem::class);
    }

    public function payments(): MorphMany
    {
        return $this->morphMany(Payment::class, 'payable')->orderBy('id');
    }
}
