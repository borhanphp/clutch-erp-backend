<?php

namespace App\Models;

use App\Support\MediaStorage;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

#[Fillable(['name', 'tagline', 'legal_name', 'email', 'phone', 'website', 'address', 'currency', 'timezone', 'date_format'])]
#[Hidden(['logo_path'])]
#[Appends(['logo_url'])]
class Organization extends Model
{
    use HasFactory;

    public function companies(): HasMany
    {
        return $this->hasMany(Company::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function branches(): HasManyThrough
    {
        return $this->hasManyThrough(Branch::class, Company::class);
    }

    /**
     * Public address of the organization logo, or null when it has none.
     *
     * @return Attribute<string|null, never>
     */
    protected function logoUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => MediaStorage::url($this->attributes['logo_path'] ?? null));
    }
}
