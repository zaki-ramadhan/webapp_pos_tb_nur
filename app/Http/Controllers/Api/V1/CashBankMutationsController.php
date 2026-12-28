<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Organization\Models\Branch;
use App\Domain\Support\Models\OperationDocument;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CashBankMutationsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $accountId = (int) $request->input('account_id', 0);
        if ($accountId <= 0) {
            return response()->json(['data' => []]);
        }

        $dateFrom = trim((string) $request->input('date_from', $request->input('start_date', '')));
        $dateTo = trim((string) $request->input('date_to', $request->input('end_date', '')));
        $limit = max(1, min((int) $request->input('limit', 200), 500));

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

        $query = OperationDocument::query()
            ->whereIn('document_type', [
                'sales_receipt',
                'sales_deposit',
                'purchase_payment',
                'purchase_deposit',
                'bank_transfer',
                'expense_entry',
                'payroll_entry',
                'cash_receipt',
                'cash_payment',
            ])
            ->where(function ($q) use ($accountId) {
                $q->where('primary_account_id', $accountId)
                  ->orWhere(function ($sub) use ($accountId) {
                      $sub->where('document_type', 'bank_transfer')
                          ->where('secondary_account_id', $accountId);
                  });
            })
            ->with([
                'customer:id,name',
                'supplier:id,name',
                'branch:id,name',
                'responsibleUser:id,name',
                'primaryAccount:id,name',
                'secondaryAccount:id,name',
                'lines.account:id,name',
            ]);

        if ($allowedBranchIds !== null) {
            $query->whereIn('branch_id', $allowedBranchIds);
        }
        if ($dateFrom !== '') {
            $query->whereDate('entry_date', '>=', $dateFrom);
        }
        if ($dateTo !== '') {
            $query->whereDate('entry_date', '<=', $dateTo);
        }

        $rows = $query
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get([
                'id',
                'document_type',
                'document_number',
                'entry_date',
                'created_at',
                'total_amount',
                'paid_amount',
                'primary_account_id',
                'secondary_account_id',
                'payment_method',
                'notes',
                'customer_id',
                'supplier_id',
                'branch_id',
                'responsible_user_id',
            ]);

        return response()->json([
            'data' => $rows,
        ]);
    }
}

