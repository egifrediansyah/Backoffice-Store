<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table): void {
                if (! Schema::hasColumn('products', 'service_type')) {
                    $table->string('service_type', 24)->default('game')->after('provider_code')->index();
                }
            });

            if (Schema::hasColumn('products', 'tokovoucher_category_id')) {
                Schema::table('products', function (Blueprint $table): void {
                    $table->dropColumn('tokovoucher_category_id');
                });
            }
        }

        if (Schema::hasTable('transactions')) {
            Schema::table('transactions', function (Blueprint $table): void {
                if (! Schema::hasColumn('transactions', 'supplier_provider')) {
                    $table->string('supplier_provider', 32)->nullable()->after('supplier_trx_id')->index();
                }
            });

            DB::table('transactions')
                ->whereNull('supplier_provider')
                ->whereNotNull('supplier_trx_id')
                ->update(['supplier_provider' => 'historical']);
        }

        if (Schema::hasTable('tokovoucher_deposits') && ! Schema::hasTable('supplier_deposits')) {
            Schema::rename('tokovoucher_deposits', 'supplier_deposits');
        }

        if (Schema::hasTable('supplier_deposits') && Schema::hasColumn('supplier_deposits', 'tokovoucher_created_at')) {
            Schema::table('supplier_deposits', function (Blueprint $table): void {
                $table->renameColumn('tokovoucher_created_at', 'provider_created_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('supplier_deposits') && Schema::hasColumn('supplier_deposits', 'provider_created_at')) {
            Schema::table('supplier_deposits', function (Blueprint $table): void {
                $table->renameColumn('provider_created_at', 'tokovoucher_created_at');
            });
        }

        if (Schema::hasTable('supplier_deposits') && ! Schema::hasTable('tokovoucher_deposits')) {
            Schema::rename('supplier_deposits', 'tokovoucher_deposits');
        }

        if (Schema::hasTable('transactions') && Schema::hasColumn('transactions', 'supplier_provider')) {
            Schema::table('transactions', function (Blueprint $table): void {
                $table->dropColumn('supplier_provider');
            });
        }

        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table): void {
                if (! Schema::hasColumn('products', 'tokovoucher_category_id')) {
                    $table->unsignedBigInteger('tokovoucher_category_id')->nullable()->after('jenis_name');
                }
            });

            if (Schema::hasColumn('products', 'service_type')) {
                Schema::table('products', function (Blueprint $table): void {
                    $table->dropColumn('service_type');
                });
            }
        }
    }
};
