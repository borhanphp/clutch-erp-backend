<?php

namespace App\Http\Controllers\Api;

use App\Models\Supplier;

class SupplierController extends PartnerController
{
    protected function model(): string
    {
        return Supplier::class;
    }

    protected function documents(): array
    {
        return ['relation' => 'purchaseOrders', 'label' => 'purchase orders'];
    }

    protected function extraRules(): array
    {
        return ['lead_time_days' => ['nullable', 'integer', 'min:1', 'max:365']];
    }
}
