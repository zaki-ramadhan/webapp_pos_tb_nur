<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Catalog\Models\Product;
use App\Domain\Organization\Models\Branch;
use App\Domain\Support\Models\OperationDocumentLine;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductMovementsController extends Controller
{
    public function __invoke(Request $request, Product $product): JsonResponse
    {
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

        $baseQuery = OperationDocumentLine::query()
            ->where('product_id', $product->id)
            ->whereHas('document', function ($q) use ($allowedBranchIds) {
                $q->whereIn('document_type', [
                    'inventory_adjustment',
                    'sales_invoice',
                    'purchase_invoice',
                ]);
                if ($allowedBranchIds !== null) {
                    $q->whereIn('branch_id', $allowedBranchIds);
                }
            });

        $lines = (clone $baseQuery)
            ->with([
                'document:id,document_type,document_number,entry_date,created_at,warehouse_id,customer_id,supplier_id,branch_id',
                'document.warehouse:id,name',
                'document.customer:id,name',
                'document.supplier:id,name',
            ])
            ->join('operation_documents', 'operation_documents.id', '=', 'operation_document_lines.operation_document_id')
            ->orderByDesc('operation_documents.entry_date')
            ->orderByDesc('operation_document_lines.id')
            ->select('operation_document_lines.*')
            ->limit($limit)
            ->get();

        $now = now();
        $monthStart = $now->copy()->startOfMonth()->toDateString();
        $todayStr = $now->toDateString();

        $salesLines = (clone $baseQuery)
            ->whereHas('document', function ($q) use ($monthStart) {
                $q->where('document_type', 'sales_invoice')
                  ->whereDate('entry_date', '>=', $monthStart);
            })
            ->join('operation_documents', 'operation_documents.id', '=', 'operation_document_lines.operation_document_id')
            ->select('operation_document_lines.quantity', 'operation_documents.entry_date')
            ->get();

        $soldToday = 0.0;
        $soldThisMonth = 0.0;
        foreach ($salesLines as $sl) {
            $qty = abs((float) $sl->quantity);
            $soldThisMonth += $qty;
            if (substr((string) $sl->entry_date, 0, 10) === $todayStr) {
                $soldToday += $qty;
            }
        }

        $movements = [];
        $purchases = [];
        foreach ($lines as $line) {
            $doc = $line->document;
            if (! $doc) {
                continue;
            }
            $type = (string) $doc->document_type;
            $isAdjustment = $type === 'inventory_adjustment';
            $negate = $type === 'sales_invoice';
            $typeLabel = match ($type) {
                'inventory_adjustment' => 'Penyesuaian Persediaan',
                'sales_invoice' => 'Penjualan',
                'purchase_invoice' => 'Pembelian',
                default => $type,
            };

            $attrs = is_array($line->attributes) ? $line->attributes : [];
            $qty = (float) $line->quantity;
            $isReduction = $isAdjustment && str_contains(strtolower((string) ($attrs['adjustment_type'] ?? '')), 'kurang');
            $delta = ($negate || $isReduction) ? -abs($qty) : abs($qty);

            $item = [
                'type_label' => $typeLabel,
                'document_number' => (string) ($doc->document_number ?? '-'),
                'date' => (string) ($doc->entry_date?->toDateString() ?? $doc->created_at?->toIso8601String() ?? ''),
                'subtitle' => $isAdjustment
                    ? 'Penyesuaian Produk'
                    : ($negate ? ($doc->customer?->name ?? 'Pelanggan Umum') : ($doc->supplier?->name ?? 'Pemasok')),
                'warehouse_name' => (string) ($doc->warehouse?->name ?? 'Utama'),
                'delta_qty' => $delta,
                'unit' => (string) ($attrs['unit'] ?? ''),
                'is_adjustment' => $isAdjustment,
            ];

            $movements[] = $item;
            if ($type === 'purchase_invoice') {
                $purchases[] = $item;
            }
        }

        return response()->json([
            'movements' => $movements,
            'purchases' => $purchases,
            'sold_today' => $soldToday,
            'sold_this_month' => $soldThisMonth,
        ]);
    }
}

