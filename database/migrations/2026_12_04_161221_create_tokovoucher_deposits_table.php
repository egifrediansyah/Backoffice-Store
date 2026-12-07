<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('tokovoucher_deposits', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 32)->index();
            $table->string('metode', 64)->nullable();
            $table->string('status', 32)->default('pending');
            $table->unsignedBigInteger('nominal');
            $table->unsignedInteger('kode_unik')->default(0);
            $table->unsignedInteger('biaya_admin')->default(0);
            $table->unsignedBigInteger('total_transfer');
            $table->text('pay')->nullable();
            $table->string('pay_name')->nullable();
            $table->string('tokovoucher_created_at', 64)->nullable();
            $table->string('expired_at', 64)->nullable();
            $table->json('raw_response')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tokovoucher_deposits');
    }
};
