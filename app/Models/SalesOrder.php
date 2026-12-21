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
    'subtotal', 'discount_total', 'tax_total', 'delivery_charge', 'total', 'cost_total', 'paid_total', 'notes', 'created_by',
    'confirmed_at', 'fulfilled_at', 'delivery_zone', 'payment_method', 'shipping_name', 'shipping_phone', 'shipping_email',
    'shipping_address', 'shipping_area', 'public_token', 'checkout_key',
])]
class SalesOrder extends Model
{
    use BelongsToCompany;

    public const STATUSES = ['draft', 'confirmed', 'fulfilled', 'cancelled'];

    /** Where the sale was made: a sales order raised in the back office, a sale at the till, or the web shop. */
    public const CHANNELS = ['order', 'pos', 'online'];

    /** Document number prefix for each channel. */
    public const NUMBER_PREFIXES = ['order' => 'SO', 'pos' => 'POS', 'online' => 'WEB'];

    /** @var list<string> */
    protected $hidden = ['public_token', 'checkout_key'];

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
            'delivery_charge' => 'float',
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
