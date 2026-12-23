<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Somewhere the business keeps money: a branch's cash drawer, a bank account or a mobile banking wallet.
 * Its balance is the opening balance plus every entry in its ledger.
 */
#[Fillable(['company_id', 'branch_id', 'name', 'type', 'account_number', 'opening_balance', 'is_active'])]
class MoneyAccount extends Model
{
    use BelongsToCompany;

    public const TYPES = ['cash', 'bank', 'mobile_banking'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['opening_balance' => 'float', 'is_active' => 'boolean'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(AccountEntry::class);
    }

    public function balance(): float
    {
        return round($this->opening_balance + (float) $this->entries()->sum('amount'), 2);
    }
}
