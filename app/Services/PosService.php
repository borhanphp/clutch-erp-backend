<?php

namespace App\Services;

use App\Models\SalesOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A sale at the till: the goods leave stock and the money is taken in one step.
 *
 * Each sale is an ordinary sales order (channel "pos") that is fulfilled straight away, so
 * stock movements, cost of goods and the sales reports work exactly as for back-office orders.
 */
class PosService
{
    public function __construct(private SalesOrderService $orders, private PaymentService $payments) {}

    /**
     * @param  array{branch_id: int, customer_id?: ?int, discount?: ?float, notes?: ?string, items: list<array{product_id: int, quantity: float, unit_price: float, discount?: ?float, tax_rate?: ?float}>, payments?: ?list<array{method: string, amount: float, reference?: ?string}>}  $data
     */
    public function sell(array $data, int $companyId): SalesOrder
    {
        return DB::transaction(function () use ($data, $companyId): SalesOrder {
            $order = $this->orders->save(null, [
                'branch_id' => $data['branch_id'],
                'customer_id' => $data['customer_id'] ?? null,
                'order_date' => now()->toDateString(),
                'notes' => $data['notes'] ?? null,
                'items' => $this->spreadDiscount($data['items'], (float) ($data['discount'] ?? 0)),
            ], $companyId, 'pos');

            $payments = $data['payments'] ?? [];
            $paid = PaymentService::sum($payments);

            if ($paid > $order->total) {
                throw ValidationException::withMessages([
                    'payments' => sprintf('Payments of %s are more than the total of %s.', number_format($paid, 2), number_format($order->total, 2)),
                ]);
            }

            if ($paid < $order->total && $order->customer_id === null) {
                throw ValidationException::withMessages([
                    'customer_id' => 'Choose the customer to leave a balance due; walk-in sales must be paid in full.',
                ]);
            }

            $order = $this->orders->fulfil($order, 'POS sale');
            $order->update(['paid_total' => $this->payments->record($order, $payments)]);

            return $order;
        });
    }

    /**
     * Share a discount on the whole bill across the lines in proportion to their value,
     * so tax and line totals stay right. The last line absorbs any rounding.
     *
     * @param  list<array{product_id: int, quantity: float, unit_price: float, discount?: ?float, tax_rate?: ?float}>  $items
     * @return list<array{product_id: int, quantity: float, unit_price: float, discount: float, tax_rate?: ?float}>
     */
    private function spreadDiscount(array $items, float $billDiscount): array
    {
        $nets = array_map(
            fn (array $item): float => max(0, round($item['quantity'] * $item['unit_price'], 2) - (float) ($item['discount'] ?? 0)),
            $items,
        );
        $netTotal = array_sum($nets);
        $remaining = round(min(max(0, $billDiscount), $netTotal), 2);
        $lastIndex = array_key_last($items);

        foreach ($items as $index => $item) {
            $share = $index === $lastIndex || $netTotal <= 0
                ? $remaining
                : min($remaining, round($billDiscount * $nets[$index] / $netTotal, 2));
            $share = min($share, $nets[$index]);
            $remaining = round($remaining - $share, 2);

            $items[$index]['discount'] = round((float) ($item['discount'] ?? 0) + $share, 2);
        }

        return $items;
    }
}
