<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('tokovoucher:sync-products --scope=existing_only --overwrite-sell-price')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->when(fn (): bool => filled(config('services.tokovoucher.member_code')) && filled(config('services.tokovoucher.signature_default')));

Schedule::command('tokovoucher:sync-order-status')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn (): bool => filled(config('services.tokovoucher.member_code')) && filled(config('services.tokovoucher.secret')));

Schedule::command('transactions:expire-unpaid')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('chat-media:prune --days=30')
    ->dailyAt('03:00')
    ->withoutOverlapping();
