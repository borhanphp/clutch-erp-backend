<?php

namespace App\Services;

use App\Models\DocumentSequence;
use App\Models\SalesOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesOrderService
{
    public function __construct(private InventoryService $inventory) {}

    /**
     * Create or update a draft sales order. Till sales (channel "pos") and web shop orders
     * (channel "online") are numbered in their own series, POS-000001 and WEB-000001.
     * A delivery charge, when given, is added to the total; editing an order keeps its existing charge.
     *
     * @param  array{branch_id: int, customer_id?: ?int, order_date: string, customer_reference?: ?string, notes?: ?string, delivery_charge?: ?float, items: list<array{product_id: int, quantity: float, unit_price: float, discount?: ?float, tax_rate?: ?float}>}  $data
     */
    public function save(?SalesOrder $order, array $data, int $companyId, string $channel = 'order'): SalesOrder
    {
        if ($order !== null && $order->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Only draft sales orders can be edited.']);
        }

        return DB::transaction(function () use ($order, $data, $companyId, $channel): SalesOrder {
            $order ??= new SalesOrder([
                'company_id' => $companyId,
                'number' => DocumentSequence::next($companyId, SalesOrder::NUMBER_PREFIXES[$channel] ?? 'SO'),
                'status' => 'draft',
                'channel' => $channel,
                'created_by' => auth()->id(),
            ]);

            $lines = [];
            $subtotal = 0.0;
            $discountTotal = 0.0;
            $taxTotal = 0.0;

            foreach ($data['items'] as $item) {
                $gross = round($item['quantity'] * $item['unit_price'], 2);
                $discount = min((float) ($item['discount'] ?? 0), $gross);
                $lineTotal = round($gross - $discount, 2);
                $taxRate = (float) ($item['tax_rate'] ?? 0);

                $subtotal += $gross;
                $discountTotal += $discount;
                $taxTotal += $lineTotal * $taxRate / 100;

                $lines[] = [
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'discount' => $discount,
                    'tax_rate' => $taxRate,
                    'line_total' => $lineTotal,
                ];
            }

            $deliveryCharge = round((float) ($data['delivery_charge'] ?? $order->delivery_charge ?? 0), 2);

            $order->fill([
                'branch_id' => $data['branch_id'],
                'customer_id' => $data['customer_id'] ?? null,
                'order_date' => $data['order_date'],
                'customer_reference' => $data['customer_reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'subtotal' => round($subtotal, 2),
                'discount_total' => round($discountTotal, 2),
                'tax_total' => round($taxTotal, 2),
                'delivery_charge' => $deliveryCharge,
                'total' => round($subtotal - $discountTotal + $taxTotal + $deliveryCharge, 2),
            ])->save();

            $order->items()->delete();
            $order->items()->createMany($lines);

            return $order->refresh();
        });
    }

    /**
     * Confirm the order and hold its stock at the branch until it ships or is cancelled.
     */
    public function confirm(SalesOrder $order): SalesOrder
    {
        $this->assertStatus($order, ['draft'], 'Only draft orders can be confirmed.');

        return DB::transaction(function () use ($order): SalesOrder {
            $order->load('items.product');

            foreach ($this->requiredQuantities($order) as $productId => $quantity) {
                $this->inventory->reserve($order->branch_id, $order->items->firstWhere('product_id', $productId)->product, $quantity);
            }

            $order->update(['status' => 'confirmed', 'confirmed_at' => now()]);

            return $order;
        });
    }

    /**
     * Ship the order: deduct stock at the branch and capture cost of goods sold.
     */
    public function fulfil(SalesOrder $order, ?string $note = null): SalesOrder
    {
        $this->assertStatus($order, ['draft', 'confirmed'], 'This order cannot be fulfilled.');

        return DB::transaction(function () use ($order, $note): SalesOrder {
            $order->load('items.product');
            $costTotal = 0.0;

            if ($order->status === 'confirmed') {
                $this->releaseReservations($order);
            } else {
                $this->assertAvailability($order);
            }

            foreach ($order->items as $item) {
                $movement = $this->inventory->post(
                    $order->branch_id,
                    $item->product,
                    'sale',
                    -$item->quantity,
                    null,
                    $order,
                    $order->number,
                    $note,
                );

                $item->update(['unit_cost' => $movement->unit_cost]);
                $costTotal += $movement->unit_cost * $item->quantity;
            }

            $order->update([
                'status' => 'fulfilled',
                'confirmed_at' => $order->confirmed_at ?? now(),
                'fulfilled_at' => now(),
                'cost_total' => round($costTotal, 2),
            ]);

            return $order->refresh();
        });
    }

    public function cancel(SalesOrder $order): SalesOrder
    {
        $this->assertStatus($order, ['draft', 'confirmed'], 'Fulfilled orders cannot be cancelled.');

        return DB::transaction(function () use ($order): SalesOrder {
            if ($order->status === 'confirmed') {
                $order->load('items');
                $this->releaseReservations($order);
            }

            $order->update(['status' => 'cancelled']);

            return $order;
        });
    }

    /**
     * Total quantity ordered per product.
     *
     * @return array<int, float>
     */
    private function requiredQuantities(SalesOrder $order): array
    {
        $required = [];

        foreach ($order->items as $item) {
            $required[$item->product_id] = round(($required[$item->product_id] ?? 0) + $item->quantity, 3);
        }

        return $required;
    }

    private function releaseReservations(SalesOrder $order): void
    {
        foreach ($this->requiredQuantities($order) as $productId => $quantity) {
            $this->inventory->release($order->branch_id, $productId, $quantity);
        }
    }

    private function assertAvailability(SalesOrder $order): void
    {
        $order->loadMissing('items.product');
        $required = $this->requiredQuantities($order);

        foreach ($order->items->unique('product_id') as $item) {
            if ($item->product->allow_negative_stock) {
                continue;
            }

            $available = $this->inventory->availableQuantity($order->branch_id, $item->product_id);

            if ($available < $required[$item->product_id]) {
                throw ValidationException::withMessages([
                    'items' => "Insufficient stock for {$item->product->name}: {$available} available, {$required[$item->product_id]} required.",
                ]);
            }
        }
    }

    /**
     * @param  list<string>  $allowed
     */
    private function assertStatus(SalesOrder $order, array $allowed, string $message): void
    {
        if (! in_array($order->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }
}
