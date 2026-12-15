<?php

namespace App\Services;

use App\Models\DocumentSequence;
use App\Models\PurchaseOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseOrderService
{
    public function __construct(private InventoryService $inventory) {}

    /**
     * Create or update a draft purchase order.
     *
     * New orders record their source: `manual` (default), `auto` (raised by auto-reorder,
     * with no creator) or `planner` (raised from the reorder planner).
     *
     * @param  array{branch_id: int, supplier_id: int, order_date: string, expected_date?: ?string, supplier_reference?: ?string, shipping?: ?float, notes?: ?string, source?: string, items: list<array{product_id: int, quantity: float, unit_cost: float, tax_rate?: ?float}>}  $data
     */
    public function save(?PurchaseOrder $order, array $data, int $companyId): PurchaseOrder
    {
        if ($order !== null && $order->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Only draft purchase orders can be edited.']);
        }

        return DB::transaction(function () use ($order, $data, $companyId): PurchaseOrder {
            $source = $data['source'] ?? 'manual';

            $order ??= new PurchaseOrder([
                'company_id' => $companyId,
                'number' => DocumentSequence::next($companyId, 'PO'),
                'status' => 'draft',
                'source' => $source,
                'created_by' => $source === 'auto' ? null : auth()->id(),
            ]);

            $lines = [];
            $subtotal = 0.0;
            $taxTotal = 0.0;

            foreach ($data['items'] as $item) {
                $lineTotal = round($item['quantity'] * $item['unit_cost'], 2);
                $taxRate = (float) ($item['tax_rate'] ?? 0);
                $subtotal += $lineTotal;
                $taxTotal += $lineTotal * $taxRate / 100;
                $lines[] = [
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'unit_cost' => $item['unit_cost'],
                    'tax_rate' => $taxRate,
                    'line_total' => $lineTotal,
                ];
            }

            $shipping = (float) ($data['shipping'] ?? 0);

            $order->fill([
                'branch_id' => $data['branch_id'],
                'supplier_id' => $data['supplier_id'],
                'order_date' => $data['order_date'],
                'expected_date' => $data['expected_date'] ?? null,
                'supplier_reference' => $data['supplier_reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'shipping' => $shipping,
                'subtotal' => round($subtotal, 2),
                'tax_total' => round($taxTotal, 2),
                'total' => round($subtotal + $taxTotal + $shipping, 2),
            ])->save();

            $order->items()->delete();
            $order->items()->createMany($lines);

            return $order->refresh();
        });
    }

    public function markOrdered(PurchaseOrder $order): PurchaseOrder
    {
        $this->assertStatus($order, ['draft'], 'Only draft orders can be sent to the supplier.');

        $order->update(['status' => 'ordered', 'ordered_at' => now()]);

        return $order;
    }

    /**
     * Receive goods against an order. Quantities are keyed by purchase order item id.
     *
     * @param  array<int, float>  $quantities
     */
    public function receive(PurchaseOrder $order, array $quantities, ?string $note = null): PurchaseOrder
    {
        $this->assertStatus($order, ['ordered', 'partial'], 'Only ordered purchase orders can be received.');

        return DB::transaction(function () use ($order, $quantities, $note): PurchaseOrder {
            $order->load('items.product');
            $received = false;

            foreach ($order->items as $item) {
                $quantity = round((float) ($quantities[$item->id] ?? 0), 3);

                if ($quantity <= 0) {
                    continue;
                }

                $outstanding = round($item->quantity - $item->received_quantity, 3);

                if ($quantity > $outstanding) {
                    throw ValidationException::withMessages([
                        'items' => "Cannot receive {$quantity} of {$item->product->name}: only {$outstanding} outstanding.",
                    ]);
                }

                $this->inventory->post(
                    $order->branch_id,
                    $item->product,
                    'purchase',
                    $quantity,
                    $item->unit_cost,
                    $order,
                    $order->number,
                    $note,
                );

                $item->increment('received_quantity', $quantity);
                $received = true;
            }

            if (! $received) {
                throw ValidationException::withMessages(['items' => 'Enter a quantity to receive for at least one line.']);
            }

            $complete = $order->items()->get()->every(fn ($item): bool => $item->received_quantity >= $item->quantity);

            $order->update([
                'status' => $complete ? 'received' : 'partial',
                'received_at' => $complete ? now() : $order->received_at,
            ]);

            return $order->refresh();
        });
    }

    /**
     * Receive every outstanding quantity in one step.
     */
    public function receiveAll(PurchaseOrder $order, ?string $note = null): PurchaseOrder
    {
        $quantities = $order->items()->get()
            ->mapWithKeys(fn ($item): array => [$item->id => max(0, $item->quantity - $item->received_quantity)])
            ->all();

        return $this->receive($order, $quantities, $note);
    }

    public function cancel(PurchaseOrder $order): PurchaseOrder
    {
        $this->assertStatus($order, ['draft', 'ordered'], 'Orders with received goods cannot be cancelled.');

        $order->update(['status' => 'cancelled']);

        return $order;
    }

    /**
     * @param  list<string>  $allowed
     */
    private function assertStatus(PurchaseOrder $order, array $allowed, string $message): void
    {
        if (! in_array($order->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }
}
