<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(Request $request): View
    {
        $selectedYear = (int) $request->input('year', now()->year);
        $selectedMonth = $request->string('month')->trim()->toString();

        $availableYears = $this->resolveAvailableYears($selectedYear);
        $yearTransactions = $this->fetchYearTransactions($selectedYear);
        $monthlyRows = $this->buildMonthlyRows($selectedYear, $yearTransactions);

        if ($selectedMonth === '' || ! str_starts_with($selectedMonth, (string) $selectedYear)) {
            $selectedMonth = sprintf('%04d-%02d', $selectedYear, $selectedYear === now()->year ? now()->month : 12);
        }

        $yearSummary = [
            'total_orders' => $monthlyRows->sum('total_orders'),
            'paid_orders' => $monthlyRows->sum('paid_orders'),
            'success_orders' => $monthlyRows->sum('success_orders'),
            'failed_orders' => $monthlyRows->sum('failed_orders'),
            'refunded_orders' => $monthlyRows->sum('refunded_orders'),
            'expired_orders' => $monthlyRows->sum('expired_orders'),
            'gross_revenue' => $monthlyRows->sum('gross_revenue'),
            'total_cost' => $monthlyRows->sum('total_cost'),
            'total_fee' => $monthlyRows->sum('total_fee'),
            'net_profit' => $monthlyRows->sum('net_profit'),
        ];
        $yearSummary['margin_percent'] = $yearSummary['gross_revenue'] > 0
            ? round(($yearSummary['net_profit'] / $yearSummary['gross_revenue']) * 100, 1)
            : 0.0;

        $allTimeSummary = [
            'success_count' => Transaction::query()->where('order_status', Transaction::ORDER_SUCCESS)->count(),
            'total_revenue' => (int) Transaction::query()->where('payment_status', Transaction::PAY_PAID)->where('order_status', Transaction::ORDER_SUCCESS)->sum('sell_price'),
            'total_cost' => (int) Transaction::query()->where('payment_status', Transaction::PAY_PAID)->where('order_status', Transaction::ORDER_SUCCESS)->sum('cost_price'),
            'total_profit' => (int) Transaction::query()->where('payment_status', Transaction::PAY_PAID)->where('order_status', Transaction::ORDER_SUCCESS)->sum('net_profit'),
        ];

        $monthTransactions = $yearTransactions->filter(
            fn (Transaction $trx): bool => $trx->created_at?->format('Y-m') === $selectedMonth
        );

        $brandBreakdown = $monthTransactions
            ->where('order_status', Transaction::ORDER_SUCCESS)
            ->groupBy(fn (Transaction $trx): string => $trx->product?->operator_name ?: 'Mobile Legends')
            ->map(function (Collection $group, string $brand): array {
                $revenue = (int) $group->sum('sell_price');
                $profit = (int) $group->sum('net_profit');

                return [
                    'brand' => $brand,
                    'count' => $group->count(),
                    'revenue' => $revenue,
                    'cost' => (int) $group->sum('cost_price'),
                    'profit' => $profit,
                ];
            })
            ->sortByDesc('revenue')
            ->values();

        $topProducts = $monthTransactions
            ->where('order_status', Transaction::ORDER_SUCCESS)
            ->groupBy('product_code')
            ->map(function (Collection $group, string $code): array {
                /** @var Transaction $first */
                $first = $group->first();

                return [
                    'code' => $code,
                    'name' => $first->product_name,
                    'brand' => $first->product?->operator_name ?: 'Mobile Legends',
                    'count' => $group->count(),
                    'units' => (int) $group->sum(fn (Transaction $t): int => $t->effectiveQuantity()),
                    'revenue' => (int) $group->sum('sell_price'),
                    'profit' => (int) $group->sum('net_profit'),
                ];
            })
            ->sortByDesc('count')
            ->take(10)
            ->values();

        return view('admin.reports.index', compact(
            'selectedYear',
            'selectedMonth',
            'availableYears',
            'monthlyRows',
            'yearSummary',
            'allTimeSummary',
            'brandBreakdown',
            'topProducts',
        ));
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $selectedYear = (int) $request->input('year', now()->year);
        $yearTransactions = $this->fetchYearTransactions($selectedYear);
        $monthlyRows = $this->buildMonthlyRows($selectedYear, $yearTransactions);

        $filename = "laporan-transaksi-bulanan-{$selectedYear}.csv";

        return response()->streamDownload(function () use ($monthlyRows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Bulan',
                'Total Order',
                'PAID',
                'Sukses',
                'Gagal (PAID)',
                'Refund',
                'Expired',
                'Omzet Sukses (Rp)',
                'Modal Supplier (Rp)',
                'Payment Fee (Rp)',
                'Profit Bersih (Rp)',
                'Margin (%)',
            ]);

            foreach ($monthlyRows as $row) {
                fputcsv($out, [
                    $row['month_label'],
                    $row['total_orders'],
                    $row['paid_orders'],
                    $row['success_orders'],
                    $row['failed_orders'],
                    $row['refunded_orders'],
                    $row['expired_orders'],
                    $row['gross_revenue'],
                    $row['total_cost'],
                    $row['total_fee'],
                    $row['net_profit'],
                    $row['margin_percent'],
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array<int, int>
     */
    private function resolveAvailableYears(int $selectedYear): array
    {
        $years = Transaction::query()
            ->get(['created_at'])
            ->map(fn (Transaction $t): ?int => $t->created_at?->year)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $years[] = now()->year;
        $years[] = $selectedYear;

        $unique = array_values(array_unique($years));
        rsort($unique);

        return $unique;
    }

    /**
     * @return Collection<int, Transaction>
     */
    private function fetchYearTransactions(int $year): Collection
    {
        $start = Carbon::create($year, 1, 1, 0, 0, 0)->startOfYear();
        $end = $start->copy()->endOfYear();

        return Transaction::query()
            ->with('product:id,operator_name,region')
            ->whereBetween('created_at', [$start, $end])
            ->get([
                'id',
                'product_id',
                'product_code',
                'product_name',
                'quantity',
                'sell_price',
                'cost_price',
                'payment_fee',
                'net_profit',
                'payment_status',
                'order_status',
                'created_at',
            ]);
    }

    /**
     * @param  Collection<int, Transaction>  $yearTransactions
     * @return Collection<int, array<string, mixed>>
     */
    private function buildMonthlyRows(int $year, Collection $yearTransactions): Collection
    {
        $monthNames = [
            1 => 'Januari',
            2 => 'Februari',
            3 => 'Maret',
            4 => 'April',
            5 => 'Mei',
            6 => 'Juni',
            7 => 'Juli',
            8 => 'Agustus',
            9 => 'September',
            10 => 'Oktober',
            11 => 'November',
            12 => 'Desember',
        ];

        $grouped = $yearTransactions->groupBy(fn (Transaction $t): int => (int) $t->created_at?->month);

        $rows = collect();
        for ($month = 12; $month >= 1; $month--) {
            /** @var Collection<int, Transaction> $items */
            $items = $grouped->get($month, collect());
            $successItems = $items
                ->where('payment_status', Transaction::PAY_PAID)
                ->where('order_status', Transaction::ORDER_SUCCESS);

            $grossRevenue = (int) $successItems->sum('sell_price');
            $totalCost = (int) $successItems->sum('cost_price');
            $totalFee = (int) $successItems->sum('payment_fee');
            $netProfit = (int) $successItems->sum('net_profit');

            $rows->push([
                'month' => $month,
                'month_key' => sprintf('%04d-%02d', $year, $month),
                'month_label' => "{$monthNames[$month]} {$year}",
                'total_orders' => $items->count(),
                'paid_orders' => $items->where('payment_status', Transaction::PAY_PAID)->count(),
                'success_orders' => $successItems->count(),
                'failed_orders' => $items->where('payment_status', Transaction::PAY_PAID)->where('order_status', Transaction::ORDER_FAILED)->count(),
                'refunded_orders' => $items->where('payment_status', Transaction::PAY_REFUNDED)->count(),
                'expired_orders' => $items->where('payment_status', Transaction::PAY_EXPIRED)->count(),
                'gross_revenue' => $grossRevenue,
                'total_cost' => $totalCost,
                'total_fee' => $totalFee,
                'net_profit' => $netProfit,
                'margin_percent' => $grossRevenue > 0 ? round(($netProfit / $grossRevenue) * 100, 1) : 0.0,
            ]);
        }

        return $rows;
    }
}
