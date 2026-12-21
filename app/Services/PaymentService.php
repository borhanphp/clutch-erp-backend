<?php

namespace App\Services;

use App\Models\SalesOrder;
use App\Models\ServiceJob;

/**
 * Records money taken against a sale or a repair, one row per method used,
 * so a bill split between cash and mobile banking keeps both parts.
 */
class PaymentService
{
    /**
     * @param  list<array{method: string, amount: float, reference?: ?string}>  $payments
     */
    public function record(SalesOrder|ServiceJob $payable, array $payments): float
    {
        $total = 0.0;

        foreach ($payments as $payment) {
            $amount = round((float) $payment['amount'], 2);

            if ($amount <= 0) {
                continue;
            }

            $payable->payments()->create([
                'company_id' => $payable->company_id,
                'branch_id' => $payable->branch_id,
                'method' => $payment['method'],
                'amount' => $amount,
                'reference' => $payment['reference'] ?? null,
                'received_by' => auth()->id(),
                'paid_at' => now(),
            ]);

            $total += $amount;
        }

        return round($total, 2);
    }

    /**
     * @param  list<array{method: string, amount: float, reference?: ?string}>  $payments
     */
    public static function sum(array $payments): float
    {
        return round(array_sum(array_map(fn (array $payment): float => max(0, (float) $payment['amount']), $payments)), 2);
    }
}
