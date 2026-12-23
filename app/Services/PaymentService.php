<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\ServiceJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records money taken against a sale or a repair, one row per method used,
 * so a bill split between cash and mobile banking keeps both parts. Each payment
 * is also posted into the money account it went into.
 */
class PaymentService
{
    public function __construct(private AccountBook $book) {}

    /**
     * @param  list<array{method: string, amount: float, reference?: ?string, money_account_id?: ?int}>  $payments
     */
    public function record(SalesOrder|ServiceJob $payable, array $payments, string $kind = 'sale'): float
    {
        $total = 0.0;

        foreach ($payments as $payment) {
            $amount = round((float) $payment['amount'], 2);

            if ($amount <= 0) {
                continue;
            }

            $accountId = isset($payment['money_account_id']) ? $this->book->account($payable->company_id, (int) $payment['money_account_id'])->id : null;

            $row = $payable->payments()->create([
                'company_id' => $payable->company_id,
                'branch_id' => $payable->branch_id,
                'kind' => $kind,
                'method' => $payment['method'],
                'money_account_id' => $accountId,
                'amount' => $amount,
                'reference' => $payment['reference'] ?? null,
                'received_by' => auth()->id(),
                'paid_at' => now(),
            ]);

            $this->book->recordPayment($row, $this->describe($payable, $kind));

            $total += $amount;
        }

        return round($total, 2);
    }

    /**
     * Collect part or all of what a customer still owes on a fulfilled sale or a delivered repair.
     *
     * @param  array{method: string, amount: float, reference?: ?string, money_account_id?: ?int}  $payment
     */
    public function collectDue(SalesOrder|ServiceJob $payable, array $payment): Payment
    {
        return DB::transaction(function () use ($payable, $payment): Payment {
            $payable = $payable::query()->lockForUpdate()->findOrFail($payable->getKey());
            $due = $this->due($payable);
            $amount = round((float) $payment['amount'], 2);

            if ($due <= 0) {
                throw ValidationException::withMessages(['amount' => 'Nothing is owed on this bill.']);
            }
            if ($amount > $due) {
                throw ValidationException::withMessages(['amount' => sprintf('The amount is more than the %s still owed.', number_format($due, 2))]);
            }

            $this->record($payable, [$payment], 'due');

            $payable instanceof SalesOrder
                ? $payable->update(['paid_total' => round($payable->paid_total + $amount, 2)])
                : $payable->update(['paid_later' => round($payable->paid_later + $amount, 2)]);

            return $payable->payments()->reorder('id', 'desc')->firstOrFail();
        });
    }

    /**
     * What is still owed: only on fulfilled sales and delivered repairs, since anything else is not billed yet.
     */
    public function due(SalesOrder|ServiceJob $payable): float
    {
        if ($payable instanceof SalesOrder) {
            return $payable->status === 'fulfilled' ? max(0, round($payable->total - $payable->paid_total, 2)) : 0.0;
        }

        return $payable->status === 'delivered' ? max(0, $payable->balance_due) : 0.0;
    }

    /**
     * @param  list<array{method: string, amount: float, reference?: ?string}>  $payments
     */
    public static function sum(array $payments): float
    {
        return round(array_sum(array_map(fn (array $payment): float => max(0, (float) $payment['amount']), $payments)), 2);
    }

    private function describe(SalesOrder|ServiceJob $payable, string $kind): string
    {
        $what = $payable instanceof SalesOrder ? "sale {$payable->number}" : "repair {$payable->number}";
        $who = $payable instanceof SalesOrder ? $payable->customer?->name : $payable->customer_name;

        return ($kind === 'due' ? 'Due collected for ' : 'Payment for ').$what.($who ? " ({$who})" : '');
    }
}
