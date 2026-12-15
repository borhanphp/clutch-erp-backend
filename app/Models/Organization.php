<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'legal_name', 'email', 'phone', 'website', 'address', 'currency', 'timezone', 'date_format'])]
class Organization extends Model
{
    use HasFactory;

    public function companies(): HasMany
    {
        return $this->hasMany(Company::class);
    }

    /**
     * The system runs a single organization; create it on first access.
     */
    public static function current(): self
    {
        return self::query()->firstOrCreate([], ['name' => config('app.name')]);
    }
}
