<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\DocumentSequence;
use App\Models\ServiceJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lifecycle of a device repair job:
 * received → in_progress → ready → delivered (or cancelled before it is ready).
 *
 * Parts used in the repair come out of branch stock when the job is completed.
 */
class ServiceJobService
{
    public function __construct(private InventoryService $inventory, private PaymentService $payments, private AccountBook $book) {}

    /**
     * Book a device in, or update a job that is still on the bench.
     *
     * @param  array{branch_id: int, received_date: string, customer_name: string, customer_phone: string, device_brand: string, device_model?: ?string, imei_1?: ?string, imei_2?: ?string, accessories?: ?list<string>, accessories_note?: ?string, problem: string, condition_notes?: ?string, estimated_delivery_date?: ?string, estimated_cost?: ?float, advance_paid?: ?float, work_done?: ?string, service_charge?: ?float, discount?: ?float, warranty_days?: ?int, notes?: ?string, items?: ?list<array{product_id: int, quantity: float, unit_price: float}>}  $data
     */
    public function save(?ServiceJob $job, array $data, int $companyId): ServiceJob
    {
        if ($job !== null && ! $job->isEditable()) {
            throw ValidationException::withMessages(['status' => 'Only jobs that are received or in repair can be edited.']);
        }

        return DB::transaction(function () use ($job, $data, $companyId): ServiceJob {
            $job ??= new ServiceJob([
                'company_id' => $companyId,
                'number' => DocumentSequence::next($companyId, 'JOB'),
                'status' => 'received',
                'created_by' => auth()->id(),
            ]);

            $previousAdvance = (float) $job->advance_paid;

            $lines = [];
            $partsTotal = 0.0;

            foreach ($data['items'] ?? [] as $item) {
                $lineTotal = round($item['quantity'] * $item['unit_price'], 2);
                $partsTotal += $lineTotal;

                $lines[] = [
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'line_total' => $lineTotal,
                ];
            }

            $serviceCharge = (float) ($data['service_charge'] ?? 0);
            $subtotal = round($partsTotal + $serviceCharge, 2);
            $discount = min((float) ($data['discount'] ?? 0), $subtotal);

            $job->fill([
                'branch_id' => $data['branch_id'],
                'customer_id' => $this->resolveCustomer($companyId, $data['customer_name'], $data['customer_phone']),
                'received_date' => $data['received_date'],
                'customer_name' => $data['customer_name'],
                'customer_phone' => $data['customer_phone'],
                'device_brand' => $data['device_brand'],
                'device_model' => $data['device_model'] ?? null,
                'imei_1' => $data['imei_1'] ?? null,
                'imei_2' => $data['imei_2'] ?? null,
                'accessories' => array_values(array_unique($data['accessories'] ?? [])),
                'accessories_note' => $data['accessories_note'] ?? null,
                'problem' => $data['problem'],
                'condition_notes' => $data['condition_notes'] ?? null,
                'estimated_delivery_date' => $data['estimated_delivery_date'] ?? null,
                'estimated_cost' => $data['estimated_cost'] ?? null,
                'advance_paid' => (float) ($data['advance_paid'] ?? 0),
                'work_done' => $data['work_done'] ?? null,
                'service_charge' => $serviceCharge,
                'parts_total' => round($partsTotal, 2),
                'discount' => $discount,
                'total' => round($subtotal - $discount, 2),
                'warranty_days' => $data['warranty_days'] ?? null,
                'notes' => $data['notes'] ?? null,
            ])->save();

            $job->items()->delete();
            $job->items()->createMany($lines);

            $this->postAdvance($job, round($job->advance_paid - $previousAdvance, 2));

            return $job->refresh();
        });
    }

    public function start(ServiceJob $job): ServiceJob
    {
        $this->assertStatus($job, ['received'], 'Only newly received jobs can be started.');

        $job->update(['status' => 'in_progress', 'started_at' => now()]);

        return $job;
    }

    /**
     * Finish the repair: deduct the parts used from branch stock and capture their cost. A job
     * with nothing billed is charged its estimated cost.
     */
    public function complete(ServiceJob $job): ServiceJob
    {
        $this->assertStatus($job, ServiceJob::EDITABLE_STATUSES, 'This job cannot be marked as ready.');

        return DB::transaction(function () use ($job): ServiceJob {
            $job->load('items.product');
            $costTotal = 0.0;

            foreach ($job->items as $item) {
                $movement = $this->inventory->post(
                    $job->branch_id,
                    $item->product,
                    'service',
                    -$item->quantity,
                    null,
                    $job,
                    $job->number,
                    "Used in repair of {$job->device_brand} {$job->device_model}",
                );

                $item->update(['unit_cost' => $movement->unit_cost]);
                $costTotal += $movement->unit_cost * $item->quantity;
            }

            $job->chargeEstimateIfUnbilled();
            $job->update([
                'status' => 'ready',
                'started_at' => $job->started_at ?? now(),
                'completed_at' => now(),
                'cost_total' => round($costTotal, 2),
            ]);

            return $job->refresh();
        });
    }

    /**
     * Hand the device back to the customer and record the final payment and how it was paid.
     */
    public function deliver(ServiceJob $job, float $payment, ?float $discount = null, string $method = 'cash', ?string $reference = null): ServiceJob
    {
        $this->assertStatus($job, ['ready'], 'Only jobs that are ready can be delivered.');

        return DB::transaction(function () use ($job, $payment, $discount, $method, $reference): ServiceJob {
            if ($discount !== null) {
                $subtotal = round($job->parts_total + $job->service_charge, 2);
                $discount = min($discount, $subtotal);
                $job->fill(['discount' => $discount, 'total' => round($subtotal - $discount, 2)]);
            }

            $owed = round($job->total - $job->advance_paid, 2);

            if (round($payment, 2) > max(0, $owed)) {
                throw ValidationException::withMessages([
                    'payment' => sprintf('Payment cannot exceed the balance due of %s.', number_format(max(0, $owed), 2)),
                ]);
            }

            $job->fill([
                'status' => 'delivered',
                'paid_on_delivery' => round($payment, 2),
                'delivered_at' => now(),
            ])->save();

            $this->payments->record($job, [['method' => $method, 'amount' => $payment, 'reference' => $reference]]);

            return $job->refresh();
        });
    }

    /**
     * The advance is taken in cash at the counter, so a new or raised advance goes into the
     * branch's cash drawer, and a lowered one comes back out of it.
     */
    private function postAdvance(ServiceJob $job, float $change): void
    {
        if ($change == 0.0) {
            return;
        }

        $this->book->post(
            $this->book->defaultAccount($job->company_id, $job->branch_id, 'cash'),
            'customer_payment',
            $change,
            now()->toDateString(),
            ($change > 0 ? 'Advance for repair ' : 'Advance returned for repair ')."{$job->number} ({$job->customer_name})",
            $job,
            $job->branch_id,
        );
    }

    public function cancel(ServiceJob $job): ServiceJob
    {
        $this->assertStatus($job, ServiceJob::EDITABLE_STATUSES, 'Jobs that are ready or delivered cannot be cancelled.');

        $job->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        return $job;
    }

    /**
     * Link the job to the company's customer with this phone number, creating one on first visit
     * so repeat customers build up a history.
     */
    private function resolveCustomer(int $companyId, string $name, string $phone): int
    {
        $customer = Customer::query()
            ->forCompany($companyId)
            ->where('phone', $phone)
            ->first();

        return ($customer ?? Customer::query()->create([
            'company_id' => $companyId,
            'name' => $name,
            'phone' => $phone,
            'payment_terms' => 0,
        ]))->id;
    }

    /**
     * @param  list<string>  $allowed
     */
    private function assertStatus(ServiceJob $job, array $allowed, string $message): void
    {
        if (! in_array($job->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }
}
