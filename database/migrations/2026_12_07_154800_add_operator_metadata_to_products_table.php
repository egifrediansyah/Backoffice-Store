<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('operator_id')->nullable()->after('provider_code');
            $table->string('operator_name', 120)->default('Mobile Legends')->after('operator_id')->index();
            $table->unsignedBigInteger('jenis_id')->nullable()->after('operator_name');
            $table->string('jenis_name', 160)->nullable()->after('jenis_id');
            $table->unsignedBigInteger('tokovoucher_category_id')->nullable()->after('jenis_name');
            $table->boolean('show_in_bot')->default(true)->after('supplier_active')->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn([
                'operator_id',
                'operator_name',
                'jenis_id',
                'jenis_name',
                'tokovoucher_category_id',
                'show_in_bot',
            ]);
        });
    }
};
