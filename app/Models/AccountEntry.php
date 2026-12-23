<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One movement of money in an account: positive when money comes in, negative when it goes out.
 */
#[Fillable(['company_id', 'money_account_id', 'branch_id', 'entry_date', 'type', 'amount', 'source_type', 'source_id', 'description', 'created_by'])]
class AccountEntry extends Model
{
    use BelongsToCompany;

    public const TYPES = ['customer_payment', 'supplier_payment', 'expense', 'transfer', 'deposit', 'withdrawal'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'amount' => 'float'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class, 'money_account_id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
