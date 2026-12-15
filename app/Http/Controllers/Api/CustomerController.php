<?php

namespace App\Http\Controllers\Api;

use App\Models\Customer;

class CustomerController extends PartnerController
{
    protected function model(): string
    {
        return Customer::class;
    }

    protected function documents(): array
    {
        return ['relation' => 'salesOrders', 'label' => 'sales orders'];
    }
}
