<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Observers\StockMovementObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable([
    'company_id', 'branch_id', 'product_id', 'type', 'quantity', 'unit_cost', 'balance_after',
    'reference_type', 'reference_id', 'reference_number', 'note', 'user_id', 'created_at',
])]
#[ObservedBy(StockMovementObserver::class)]
class StockMovement extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    public const TYPES = ['opening', 'purchase', 'sale', 'transfer_in', 'transfer_out', 'adjustment', 'service'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'unit_cost' => 'float',
            'balance_after' => 'float',
            'created_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }
}
