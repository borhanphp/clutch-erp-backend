<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasCompanySlug;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'company_id', 'category_id', 'unit_id', 'preferred_supplier_id', 'sku', 'barcode', 'name', 'slug', 'description',
    'online_description', 'cost_price', 'sell_price', 'compare_at_price', 'tax_rate', 'reorder_level', 'reorder_quantity',
    'lead_time_days', 'auto_reorder', 'allow_negative_stock', 'is_active', 'is_online', 'is_featured',
])]
class Product extends Model
{
    use BelongsToCompany, HasCompanySlug, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cost_price' => 'float',
            'sell_price' => 'float',
            'compare_at_price' => 'float',
            'tax_rate' => 'float',
            'reorder_level' => 'float',
            'reorder_quantity' => 'float',
            'lead_time_days' => 'integer',
            'auto_reorder' => 'boolean',
            'allow_negative_stock' => 'boolean',
            'is_active' => 'boolean',
            'is_online' => 'boolean',
            'is_featured' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function preferredSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'preferred_supplier_id');
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(BranchStock::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The price a shopper pays for one unit, tax included.
     */
    public function shopPrice(): float
    {
        return round($this->sell_price * (1 + $this->tax_rate / 100), 2);
    }
}
