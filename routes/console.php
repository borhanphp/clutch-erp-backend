<?php

use App\Models\Company;
use App\Services\AutoReorderService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('inventory:auto-reorder {--company= : Only this company id}', function (AutoReorderService $autoReorder) {
    $companies = Company::query()
        ->where('is_active', true)
        ->where('auto_reorder_enabled', true)
        ->when($this->option('company'), fn ($query, $id) => $query->whereKey($id))
        ->get();

    foreach ($companies as $company) {
        $orders = $autoReorder->run($company);
        $this->info(sprintf('%s: %d purchase order(s) raised or topped up.', $company->name, $orders->count()));

        foreach ($orders as $order) {
            $this->line("  {$order->number} · {$order->status} · ".$order->items()->count().' line(s)');
        }
    }
})->purpose('Raise purchase orders for auto-reorder products at or below their reorder point');

// Catches reorder points that rose with demand even when no stock moved. Needs `php artisan schedule:work` (or cron).
Schedule::command('inventory:auto-reorder')->hourly()->withoutOverlapping();
