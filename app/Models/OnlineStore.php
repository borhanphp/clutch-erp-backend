<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Database\Factories\OnlineStoreFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A company's public web shop: its address, the branch that ships online orders and delivery terms.
 */
#[Fillable([
    'company_id', 'is_enabled', 'slug', 'domain', 'name', 'tagline', 'fulfilment_branch_id', 'contact_phone',
    'contact_email', 'address', 'delivery_charge_inside', 'delivery_charge_outside', 'free_delivery_over',
    'cash_on_delivery', 'low_stock_threshold',
])]
class OnlineStore extends Model
{
    /** @use HasFactory<OnlineStoreFactory> */
    use BelongsToCompany, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'delivery_charge_inside' => 'float',
            'delivery_charge_outside' => 'float',
            'free_delivery_over' => 'float',
            'cash_on_delivery' => 'boolean',
            'low_stock_threshold' => 'integer',
        ];
    }

    public function fulfilmentBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'fulfilment_branch_id');
    }

    /**
     * The company's shop, created disabled with sensible defaults the first time it is asked for.
     */
    public static function forCompany(Company $company): self
    {
        $store = self::query()->firstOrCreate(['company_id' => $company->id], [
            'name' => $company->name,
            'slug' => self::availableSlug($company->name),
            'contact_phone' => $company->phone,
            'contact_email' => $company->email,
            'address' => $company->address,
            'fulfilment_branch_id' => $company->branches()->where('is_active', true)->orderBy('id')->value('id'),
        ]);

        // Pick up the column defaults (disabled, delivery charges) for a shop created just now.
        return $store->wasRecentlyCreated ? $store->refresh() : $store;
    }

    /**
     * Find an enabled shop by its slug or custom domain.
     */
    public static function findLive(string $key): ?self
    {
        $key = Str::lower(trim($key));

        return self::query()
            ->where('is_enabled', true)
            ->where(fn (Builder $query) => $query->where('slug', $key)->orWhere('domain', $key))
            ->whereHas('company', fn (Builder $query) => $query->where('is_active', true))
            ->first();
    }

    private static function availableSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 50, '') ?: 'shop';
        $slug = $base;

        for ($suffix = 2; self::query()->where('slug', $slug)->exists(); $suffix++) {
            $slug = "{$base}-{$suffix}";
        }

        return $slug;
    }
}
