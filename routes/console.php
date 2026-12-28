<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('vipayment:sync-products --scope=existing_only --overwrite-sell-price')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->when(fn (): bool => filled(config('services.vipayment.api_id')) && filled(config('services.vipayment.api_key')));

Schedule::command('vipayment:sync-order-status')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn (): bool => filled(config('services.vipayment.api_id')) && filled(config('services.vipayment.api_key')));

Schedule::command('transactions:expire-unpaid')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('chat-media:prune --days=30')
    ->dailyAt('03:00')
    ->withoutOverlapping();
