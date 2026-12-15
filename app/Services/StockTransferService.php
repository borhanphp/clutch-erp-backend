<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\DocumentSequence;
use App\Models\StockTransfer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockTransferService
{
    public function __construct(private InventoryService $inventory) {}

    /**
     * @param  array{from_branch_id: int, to_branch_id: int, transfer_date: string, notes?: ?string, items: list<array{product_id: int, quantity: float}>}  $data
     */
    public function save(?StockTransfer $transfer, array $data, int $companyId): StockTransfer
    {
        if ($transfer !== null && $transfer->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Only draft transfers can be edited.']);
        }

        if ((int) $data['from_branch_id'] === (int) $data['to_branch_id']) {
            throw ValidationException::withMessages(['to_branch_id' => 'Source and destination must be different branches.']);
        }

        $sameCompany = Branch::query()
            ->whereIn('id', [$data['from_branch_id'], $data['to_branch_id']])
            ->where('company_id', $companyId)
            ->count() === 2;

        if (! $sameCompany) {
            throw ValidationException::withMessages(['to_branch_id' => 'Both branches must belong to the same company.']);
        }

        return DB::transaction(function () use ($transfer, $data, $companyId): StockTransfer {
            $transfer ??= new StockTransfer([
                'company_id' => $companyId,
                'number' => DocumentSequence::next($companyId, 'TR'),
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]);

            $transfer->fill([
                'from_branch_id' => $data['from_branch_id'],
                'to_branch_id' => $data['to_branch_id'],
                'transfer_date' => $data['transfer_date'],
                'notes' => $data['notes'] ?? null,
            ])->save();

            $transfer->items()->delete();
            $transfer->items()->createMany(array_map(fn (array $item): array => [
                'product_id' => $item['product_id'],
                'quantity' => $item['quantity'],
            ], $data['items']));

            return $transfer->refresh();
        });
    }

    /**
     * Take stock out of the source branch; it is in transit until received.
     */
    public function dispatch(StockTransfer $transfer): StockTransfer
    {
        $this->assertStatus($transfer, ['draft'], 'Only draft transfers can be dispatched.');

        return DB::transaction(function () use ($transfer): StockTransfer {
            $transfer->load('items.product', 'toBranch');

            foreach ($transfer->items as $item) {
                $movement = $this->inventory->post(
                    $transfer->from_branch_id,
                    $item->product,
                    'transfer_out',
                    -$item->quantity,
                    null,
                    $transfer,
                    $transfer->number,
                    'To '.$transfer->toBranch->name,
                );

                $item->update(['unit_cost' => $movement->unit_cost]);
            }

            $transfer->update(['status' => 'in_transit', 'dispatched_at' => now()]);

            return $transfer->refresh();
        });
    }

    /**
     * Book the goods into the destination branch at the cost they left the source with.
     */
    public function receive(StockTransfer $transfer): StockTransfer
    {
        $this->assertStatus($transfer, ['in_transit'], 'Only transfers in transit can be received.');

        return DB::transaction(function () use ($transfer): StockTransfer {
            $transfer->load('items.product', 'fromBranch');

            foreach ($transfer->items as $item) {
                $this->inventory->post(
                    $transfer->to_branch_id,
                    $item->product,
                    'transfer_in',
                    $item->quantity,
                    $item->unit_cost,
                    $transfer,
                    $transfer->number,
                    'From '.$transfer->fromBranch->name,
                );
            }

            $transfer->update(['status' => 'received', 'received_at' => now(), 'received_by' => auth()->id()]);

            return $transfer->refresh();
        });
    }

    /**
     * Cancel a draft, or return in-transit goods to the source branch.
     */
    public function cancel(StockTransfer $transfer): StockTransfer
    {
        $this->assertStatus($transfer, ['draft', 'in_transit'], 'Received transfers cannot be cancelled.');

        return DB::transaction(function () use ($transfer): StockTransfer {
            if ($transfer->status === 'in_transit') {
                $transfer->load('items.product');

                foreach ($transfer->items as $item) {
                    $this->inventory->post(
                        $transfer->from_branch_id,
                        $item->product,
                        'transfer_in',
                        $item->quantity,
                        $item->unit_cost,
                        $transfer,
                        $transfer->number,
                        'Transfer cancelled — returned to source',
                    );
                }
            }

            $transfer->update(['status' => 'cancelled']);

            return $transfer->refresh();
        });
    }

    /**
     * @param  list<string>  $allowed
     */
    private function assertStatus(StockTransfer $transfer, array $allowed, string $message): void
    {
        if (! in_array($transfer->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }
}
