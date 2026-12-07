<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_no', 64)->unique();
            $table->string('customer_phone', 32)->index();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product_code', 32);
            $table->string('product_name');
            $table->string('game_id', 64);
            $table->string('server_id', 32);
            $table->string('nickname')->nullable();

            $table->unsignedBigInteger('sell_price');
            $table->unsignedBigInteger('cost_price');
            $table->unsignedBigInteger('payment_fee')->default(0);
            $table->bigInteger('net_profit')->default(0);

            $table->string('payment_status', 24)->default('UNPAID')->index();
            $table->string('order_status', 24)->default('PENDING')->index();

            $table->string('tripay_reference', 64)->nullable()->index();
            $table->string('tripay_qr_url')->nullable();
            $table->string('tripay_checkout_url')->nullable();
            $table->timestamp('payment_expired_at')->nullable();
            $table->timestamp('paid_at')->nullable();

            $table->string('bangjeff_trx_id', 64)->nullable()->index();
            $table->string('serial_number')->nullable();
            $table->text('fail_reason')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
