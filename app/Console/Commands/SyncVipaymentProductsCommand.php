<?php

namespace App\Console\Commands;

use App\Services\VipaymentProductSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Signature('vipayment:sync-products {--scope=best_seller : Scope sync (best_seller, multi_region, popular, all_id, existing_only, operator, all_catalog)} {--operator= : ID atau nama game/brand VIPayment untuk scope=operator} {--only-popular : Hanya aktifkan item populer atau yang biasa dibeli user} {--margin= : Margin flat Rp (kosongkan untuk margin bertingkat otomatis)} {--overwrite-sell-price : Timpa harga jual produk yang sudah ada} {--deactivate-dummy : Nonaktifkan produk dummy seeder (MLBB-*)} {--deactivate-unmatched : Nonaktifkan produk aktif yang tidak ada di katalog VIPayment}')]
#[Description('Sinkronisasi produk dari katalog VIPayment ke database lokal')]
class SyncVipaymentProductsCommand extends Command
{
    public function handle(VipaymentProductSyncService $syncService): int
    {
        $scope = (string) $this->option('scope');
        $rawMargin = $this->option('margin');
        $margin = $rawMargin !== null && $rawMargin !== '' ? (int) $rawMargin : null;
        $rawOp = $this->option('operator');
        $operatorId = $rawOp !== null && $rawOp !== '' && is_numeric($rawOp) ? (int) $rawOp : null;
        $operatorName = $rawOp !== null && $rawOp !== '' && ! is_numeric($rawOp) ? (string) $rawOp : null;
        $overwriteSellPrice = (bool) $this->option('overwrite-sell-price');
        $deactivateDummy = (bool) $this->option('deactivate-dummy');
        $deactivateUnmatched = (bool) $this->option('deactivate-unmatched');

        if (! in_array($scope, [
            VipaymentProductSyncService::SCOPE_BEST_SELLER,
            VipaymentProductSyncService::SCOPE_MULTI_REGION,
            VipaymentProductSyncService::SCOPE_POPULAR,
            VipaymentProductSyncService::SCOPE_ALL_ID,
            VipaymentProductSyncService::SCOPE_EXISTING_ONLY,
            VipaymentProductSyncService::SCOPE_OPERATOR,
            VipaymentProductSyncService::SCOPE_ALL_CATALOG,
        ], true)) {
            $this->error("Scope tidak valid: {$scope}.");

            return self::FAILURE;
        }

        $onlyActivatePopular = (bool) $this->option('only-popular');

        $result = $syncService->sync(
            scope: $scope,
            margin: $margin,
            overwriteSellPrice: $overwriteSellPrice,
            deactivateDummySeeds: $deactivateDummy,
            operatorId: $operatorId,
            onlyActivatePopular: $onlyActivatePopular,
            operatorNameFilter: $operatorName,
            deactivateUnmatched: $deactivateUnmatched,
        );

        if (! $result['ok']) {
            $this->error($result['message']);

            return self::FAILURE;
        }

        Cache::forget('vipayment_balance');
        $this->info($result['message']);

        return self::SUCCESS;
    }
}
