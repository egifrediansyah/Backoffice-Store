<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        Schema::table('products', function (Blueprint $table): void {
            if (! Schema::hasColumn('products', 'has_custom_name')) {
                $table->boolean('has_custom_name')->default(false)->after('name');
            }
            if (! Schema::hasColumn('products', 'image_url')) {
                $table->string('image_url')->nullable()->after('jenis_name');
            }
            if (! Schema::hasColumn('products', 'has_manual_price')) {
                $table->boolean('has_manual_price')->default(false)->after('sell_price');
            }
            if (! Schema::hasColumn('products', 'show_in_web')) {
                $table->boolean('show_in_web')->default(true)->after('show_in_bot')->index();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        Schema::table('products', function (Blueprint $table): void {
            foreach (['show_in_web', 'has_manual_price', 'image_url', 'has_custom_name'] as $column) {
                if (Schema::hasColumn('products', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
