<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'company_id', 'branch_id', 'supplier_id', 'number', 'status', 'source', 'order_date', 'expected_date',
    'supplier_reference', 'subtotal', 'tax_total', 'shipping', 'total', 'paid_total', 'notes', 'created_by',
    'ordered_at', 'received_at',
])]
class PurchaseOrder extends Model
{
    use BelongsToCompany;

    public const STATUSES = ['draft', 'ordered', 'partial', 'received', 'cancelled'];

    /** Statuses whose outstanding quantities count as stock on order. */
    public const OPEN_STATUSES = ['draft', 'ordered', 'partial'];

    /** manual: raised by a person · auto: raised by auto-reorder · planner: raised from the reorder planner. */
    public const SOURCES = ['manual', 'auto', 'planner'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_date' => 'date:Y-m-d',
            'expected_date' => 'date:Y-m-d',
            'subtotal' => 'float',
            'tax_total' => 'float',
            'shipping' => 'float',
            'total' => 'float',
            'paid_total' => 'float',
            'ordered_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function supplierPayments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class)->orderBy('paid_on')->orderBy('id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }
}
