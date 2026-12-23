<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Money received against a sale or a service job, with how it was paid and the account it went into.
 * Kind "sale" is taken at the sale or on delivery; "due" is a balance collected later.
 */
#[Fillable(['company_id', 'branch_id', 'payable_type', 'payable_id', 'kind', 'method', 'money_account_id', 'amount', 'reference', 'received_by', 'paid_at'])]
class Payment extends Model
{
    use BelongsToCompany;

    public const METHODS = ['cash', 'card', 'mobile_banking', 'bank_transfer', 'cheque', 'other'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'paid_at' => 'datetime',
        ];
    }

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class, 'money_account_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
