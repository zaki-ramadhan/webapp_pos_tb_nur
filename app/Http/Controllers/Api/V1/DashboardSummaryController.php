<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardSummaryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $now = Carbon::now('Asia/Jakarta');
        $todayStr = $now->toDateString();
        $weekStart = $now->copy()->subDays(6)->toDateString();
        $monthStart = $now->copy()->subDays(29)->toDateString();
        $quarterStart = $now->copy()->subDays(89)->toDateString();

        $receivables = DB::table('operation_documents')
            ->where('document_type', 'sales_invoice')
            ->where('is_closed', false)
            ->where(function ($q): void {
                $q->whereNull('status')
                    ->orWhereNotIn(DB::raw('LOWER(status)'), ['lunas', 'paid', 'void', 'cancelled', 'batal']);
            })
            ->selectRaw('COUNT(*) as due_count, COALESCE(SUM(CASE WHEN outstanding_amount > 0 THEN outstanding_amount ELSE total_amount END), 0) as total_amount')
            ->first();

        $payables = DB::table('operation_documents')
            ->where('document_type', 'purchase_invoice')
            ->where('is_closed', false)
            ->where(function ($q): void {
                $q->whereNull('status')
                    ->orWhereNotIn(DB::raw('LOWER(status)'), ['lunas', 'paid', 'void', 'cancelled', 'batal']);
            })
            ->selectRaw('COUNT(*) as due_count, COALESCE(SUM(CASE WHEN outstanding_amount > 0 THEN outstanding_amount ELSE total_amount END), 0) as total_amount')
            ->first();

        $todaySales = DB::table('operation_documents')
            ->where('document_type', 'sales_invoice')
            ->whereDate('entry_date', $todayStr)
            ->where(function ($q): void {
                $q->whereNull('status')
                    ->orWhereNotIn(DB::raw('LOWER(status)'), ['void', 'cancelled', 'batal']);
            })
            ->selectRaw('COUNT(*) as tx_count, COALESCE(SUM(total_amount), 0) as total_amount')
            ->first();

        $weeklyRows = DB::table('operation_documents')
            ->where('document_type', 'sales_invoice')
            ->whereDate('entry_date', '>=', $weekStart)
            ->where(function ($q): void {
                $q->whereNull('status')
                    ->orWhereNotIn(DB::raw('LOWER(status)'), ['void', 'cancelled', 'batal']);
            })
            ->groupBy(DB::raw('DATE(entry_date)'))
            ->selectRaw('DATE(entry_date) as day, COALESCE(SUM(total_amount), 0) as total')
            ->pluck('total', 'day')
            ->all();

        $weeklySales = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = $now->copy()->subDays($i)->toDateString();
            $weeklySales[] = (float) ($weeklyRows[$day] ?? 0);
        }

        $monthlySales = [];
        for ($i = 2; $i >= 0; $i--) {
            $m = $now->copy()->subMonthsNoOverflow($i);
            $total = DB::table('operation_documents')
                ->where('document_type', 'sales_invoice')
                ->whereYear('entry_date', $m->year)
                ->whereMonth('entry_date', $m->month)
                ->where(function ($q): void {
                    $q->whereNull('status')
                        ->orWhereNotIn(DB::raw('LOWER(status)'), ['void', 'cancelled', 'batal']);
                })
                ->sum('total_amount');
            $monthlySales[] = (float) $total;
        }

        $topProducts = [
            'Hari ini' => $this->queryTopProducts($todayStr),
            'Seminggu Terakhir' => $this->queryTopProducts($weekStart),
            'Sebulan Terakhir' => $this->queryTopProducts($monthStart),
            '3 Bulan Terakhir' => $this->queryTopProducts($quarterStart),
        ];

        return response()->json([
            'data' => [
                'total_receivables' => (float) ($receivables->total_amount ?? 0),
                'due_count' => (int) ($receivables->due_count ?? 0),
                'total_payables' => (float) ($payables->total_amount ?? 0),
                'payable_due_count' => (int) ($payables->due_count ?? 0),
                'today_sales' => (float) ($todaySales->total_amount ?? 0),
                'today_transactions' => (int) ($todaySales->tx_count ?? 0),
                'weekly_sales' => $weeklySales,
                'monthly_sales' => $monthlySales,
                'top_products_by_period' => $topProducts,
            ],
        ]);
    }

    /**
     * @return list<array{rank: int, name: string, sales: string, quantity: float}>
     */
    private function queryTopProducts(string $startDate): array
    {
        $rows = DB::table('operation_document_lines as odl')
            ->join('operation_documents as od', 'odl.operation_document_id', '=', 'od.id')
            ->leftJoin('products as p', 'odl.product_id', '=', 'p.id')
            ->where('od.document_type', 'sales_invoice')
            ->whereDate('od.entry_date', '>=', $startDate)
            ->where(function ($q): void {
                $q->whereNull('od.status')
                    ->orWhereNotIn(DB::raw('LOWER(od.status)'), ['void', 'cancelled', 'batal']);
            })
            ->selectRaw('COALESCE(p.name, odl.description) as product_name, COUNT(DISTINCT od.id) as tx_count')
            ->whereRaw("TRIM(COALESCE(p.name, odl.description, '')) <> ''")
            ->groupByRaw('COALESCE(p.name, odl.description)')
            ->orderByDesc('tx_count')
            ->orderBy('product_name')
            ->limit(10)
            ->get();

        $result = [];
        foreach ($rows as $index => $row) {
            $count = (int) $row->tx_count;
            $result[] = [
                'rank' => $index + 1,
                'name' => (string) $row->product_name,
                'sales' => (string) $count,
                'quantity' => (float) $count,
            ];
        }

        return $result;
    }
}

