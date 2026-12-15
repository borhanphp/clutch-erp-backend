<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['company_id', 'branch_id', 'number', 'reason', 'adjustment_date', 'notes', 'value_change', 'created_by'])]
class StockAdjustment extends Model
{
    use BelongsToCompany;

    public const REASONS = ['count', 'damage', 'loss', 'found', 'expired', 'other'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['adjustment_date' => 'date:Y-m-d', 'value_change' => 'float'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockAdjustmentItem::class);
    }
}
