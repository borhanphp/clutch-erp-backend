<?php

namespace App\Observers;

use App\Models\Company;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\AutoReorderService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Throwable;

/**
 * Checks the reorder point as soon as stock goes out, so a purchase order is raised
 * the moment a product falls to its limit rather than at the next scheduled sweep.
 *
 * Runs after the posting transaction commits: a sale that rolls back never orders stock,
 * and a reorder failure never undoes the sale that triggered it.
 */
class StockMovementObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(private AutoReorderService $autoReorder) {}

    public function created(StockMovement $movement): void
    {
        if ($movement->quantity >= 0) {
            return;
        }

        $product = Product::query()->find($movement->product_id, ['id', 'company_id', 'auto_reorder']);

        if ($product === null || ! $product->auto_reorder) {
            return;
        }

        try {
            $company = Company::query()->find($movement->company_id);

            if ($company !== null) {
                $this->autoReorder->run($company, [$movement->branch_id], [$product->id]);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
