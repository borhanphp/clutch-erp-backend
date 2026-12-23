<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['company_id', 'name'])]
class ExpenseCategory extends Model
{
    use BelongsToCompany;

    /** Offered to a company the first time it records an expense. */
    public const DEFAULTS = ['Rent', 'Salaries', 'Electricity & utilities', 'Internet & phone', 'Transport', 'Repairs & maintenance', 'Marketing', 'Other'];

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }
}
