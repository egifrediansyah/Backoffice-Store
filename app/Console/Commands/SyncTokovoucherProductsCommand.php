<?php

namespace App\Console\Commands;

use App\Services\TokovoucherProductSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Signature('tokovoucher:sync-products {--scope=best_seller : Scope sync (best_seller, multi_region, popular, all_id, existing_only, operator, all_catalog)} {--operator= : ID operator TokoVoucher untuk scope=operator} {--only-popular : Hanya aktifkan item populer atau yang biasa dibeli user} {--margin= : Margin flat Rp (kosongkan untuk margin bertingkat otomatis)} {--overwrite-sell-price : Timpa harga jual produk yang sudah ada} {--deactivate-dummy : Nonaktifkan produk dummy seeder (MLBB-*)}')]
#[Description('Sinkronisasi produk dari katalog TokoVoucher ke database lokal')]
class SyncTokovoucherProductsCommand extends Command
{
    public function handle(TokovoucherProductSyncService $syncService): int
    {
        $scope = (string) $this->option('scope');
        $rawMargin = $this->option('margin');
        $margin = $rawMargin !== null && $rawMargin !== '' ? (int) $rawMargin : null;
        $rawOp = $this->option('operator');
        $operatorId = $rawOp !== null && $rawOp !== '' ? (int) $rawOp : null;
        $overwriteSellPrice = (bool) $this->option('overwrite-sell-price');
        $deactivateDummy = (bool) $this->option('deactivate-dummy');

        if (! in_array($scope, [
            TokovoucherProductSyncService::SCOPE_BEST_SELLER,
            TokovoucherProductSyncService::SCOPE_MULTI_REGION,
            TokovoucherProductSyncService::SCOPE_POPULAR,
            TokovoucherProductSyncService::SCOPE_ALL_ID,
            TokovoucherProductSyncService::SCOPE_EXISTING_ONLY,
            TokovoucherProductSyncService::SCOPE_OPERATOR,
            TokovoucherProductSyncService::SCOPE_ALL_CATALOG,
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
        );

        if (! $result['ok']) {
            $this->error($result['message']);

            return self::FAILURE;
        }

        Cache::forget('tokovoucher_balance');
        $this->info($result['message']);

        return self::SUCCESS;
    }
}
