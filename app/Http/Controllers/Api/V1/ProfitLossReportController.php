<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Organization\Models\Branch;
use App\Domain\Support\Models\OperationDocument;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProfitLossReportController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $dateFrom = trim((string) $request->input('date_from', now()->startOfMonth()->toDateString()));
        $dateTo = trim((string) $request->input('date_to', now()->toDateString()));

        $user = $request->user();
        $allowedBranchIds = null;
        if ($user && ! $user->isPrivileged() && ! $user->hasAnyRoleCodes(['super_admin', 'owner', 'admin'])) {
            if ($user->branches()->exists()) {
                $allowedBranchIds = $user->branches->pluck('id')->all();
            } else {
                $defaultBranchId = Branch::query()->where('is_active', true)->orderBy('id')->value('id');
                $allowedBranchIds = $defaultBranchId ? [$defaultBranchId] : [];
            }
        }

        $docQuery = function (string $docType) use ($dateFrom, $dateTo, $allowedBranchIds) {
            $q = OperationDocument::query()
                ->where('document_type', $docType)
                ->whereDate('entry_date', '>=', $dateFrom)
                ->whereDate('entry_date', '<=', $dateTo)
                ->where(function ($statusQ) {
                    $statusQ->whereNull('status')
                        ->orWhereNotIn(DB::raw('LOWER(status)'), ['draf', 'draft', 'batal']);
                });
            if ($allowedBranchIds !== null) {
                $q->whereIn('branch_id', $allowedBranchIds);
            }
            return $q;
        };

        $totals = OperationDocument::query()
            ->whereIn('document_type', ['sales_invoice', 'sales_return', 'purchase_invoice'])
            ->whereDate('entry_date', '>=', $dateFrom)
            ->whereDate('entry_date', '<=', $dateTo)
            ->where(function ($statusQ) {
                $statusQ->whereNull('status')
                    ->orWhereNotIn(DB::raw('LOWER(status)'), ['draf', 'draft', 'batal']);
            })
            ->when($allowedBranchIds !== null, fn ($q) => $q->whereIn('branch_id', $allowedBranchIds))
            ->groupBy('document_type')
            ->select(
                'document_type',
                DB::raw('COALESCE(SUM(COALESCE(total_amount, 0)), 0) as sum_total')
            )
            ->pluck('sum_total', 'document_type');

        $sales = (float) ($totals['sales_invoice'] ?? 0);
        $salesReturns = (float) ($totals['sales_return'] ?? 0);
        $cogs = (float) ($totals['purchase_invoice'] ?? 0);

        $expenseDocs = $docQuery('expense_entry')
            ->with(['lines.account:id,name'])
            ->get(['id', 'document_number', 'notes', 'total_amount', 'paid_amount']);

        $expenseGroups = [];
        foreach ($expenseDocs as $doc) {
            if ($doc->lines->isEmpty()) {
                $label = trim((string) ($doc->notes ?: $doc->document_number ?: 'Biaya Lainnya'));
                $amt = (float) ($doc->total_amount ?: $doc->paid_amount ?: 0);
                if ($amt > 0) {
                    $expenseGroups[$label] = ($expenseGroups[$label] ?? 0.0) + $amt;
                }
                continue;
            }
            foreach ($doc->lines as $line) {
                $label = trim((string) ($line->account?->name ?: $line->description ?: 'Biaya'));
                $amt = (float) ($line->total_amount ?? 0);
                if ($amt > 0) {
                    $expenseGroups[$label] = ($expenseGroups[$label] ?? 0.0) + $amt;
                }
            }
        }

        arsort($expenseGroups);
        $operatingExpenses = [];
        foreach ($expenseGroups as $label => $amount) {
            $operatingExpenses[] = [
                'label' => $label,
                'amount' => round($amount, 2),
            ];
        }

        return response()->json([
            'sales' => round($sales, 2),
            'sales_returns' => round($salesReturns, 2),
            'cogs' => round($cogs, 2),
            'operating_expenses' => $operatingExpenses,
        ]);
    }
}

