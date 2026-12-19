<?php

namespace App\Models;

use App\Support\MediaStorage;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

#[Fillable([
    'organization_id', 'name', 'code', 'legal_name', 'tax_number', 'email', 'phone', 'address', 'currency', 'color', 'is_active',
    'auto_reorder_enabled', 'reorder_service_level', 'reorder_cover_days', 'auto_po_status',
])]
#[Hidden(['logo_path'])]
#[Appends(['logo_url'])]
class Company extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::deleted(fn (Company $company) => MediaStorage::delete($company->logo_path));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'auto_reorder_enabled' => 'boolean',
            'reorder_service_level' => 'float',
            'reorder_cover_days' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function onlineStore(): HasOne
    {
        return $this->hasOne(OnlineStore::class);
    }

    /**
     * Public address of the logo, or null when the company has none (or the column was not selected).
     *
     * @return Attribute<string|null, never>
     */
    protected function logoUrl(): Attribute
    {
        return Attribute::get(function (): ?string {
            $path = $this->attributes['logo_path'] ?? null;

            return $path ? Storage::disk(config('filesystems.media_disk'))->url($path) : null;
        });
    }
}
