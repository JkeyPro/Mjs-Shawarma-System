<?php

use App\Services\OrderLifecycleService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('orders:expire-gcash', function (OrderLifecycleService $lifecycle): void {
    $count = $lifecycle->expirePendingGcashOrders();
    $this->info("Expired {$count} GCash order(s).");
})->purpose('Expire pending GCash orders past their payment deadline');

Schedule::command('orders:expire-gcash')->everyMinute()->withoutOverlapping();
