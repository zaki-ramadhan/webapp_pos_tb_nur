<?php

namespace App\Support\Backend;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class BackendResourceWriter
{
    use \App\Support\Backend\Traits\InventoryCostingWriterTrait;

    public function __construct(
        protected BackendActivityLogger $activityLogger,
    ) {
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(BackendResourceBlueprint $blueprint, array $payload): Model
    {
        if (in_array($blueprint->key, ['units', 'customers', 'suppliers', 'product-categories'], true) && !empty($payload['name'])) {
            $trimmedName = trim($payload['name']);
            $modelClass = $blueprint->modelClass();
            $existing = $modelClass::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($trimmedName)])->first();
            if ($existing) {
                return $existing;
            }
            $payload['name'] = $trimmedName;
        }

        $modelClass = $blueprint->modelClass();

        /** @var Model $record */
        $record = new $modelClass();

        $saved = $this->persist($blueprint, $record, $payload);
        $this->notifyResourceChanged($blueprint->key, 'created', $saved->id ?? null);

        return $saved;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(BackendResourceBlueprint $blueprint, Model $record, array $payload): Model
    {
        if ($blueprint->key === 'access-groups' && array_key_exists('name', $payload)) {
            $currentName = strtolower(trim((string) ($record->name ?? '')));
            $nextName = strtolower(trim((string) ($payload['name'] ?? '')));
            if (in_array($currentName, ['kasir', 'owner'], true) && $nextName !== $currentName) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'name' => ['Nama grup akses bawaan (Kasir/Owner) tidak dapat diubah.'],
                ]);
            }
        }

        if ($record instanceof \App\Domain\Finance\Models\Account) {
            $origBal = (float) ($record->opening_balance ?? 0);
            $newBal = array_key_exists('opening_balance', $payload) ? (float) ($payload['opening_balance'] ?? 0) : $origBal;
            $origDate = $record->opening_balance_date ? \Carbon\Carbon::parse($record->opening_balance_date)->format('Y-m-d') : null;
            $newDate = array_key_exists('opening_balance_date', $payload) && !empty($payload['opening_balance_date']) ? \Carbon\Carbon::parse($payload['opening_balance_date'])->format('Y-m-d') : $origDate;

            if (abs($origBal - $newBal) > 0.001 || $origDate !== $newDate) {
                $journal = \App\Support\Backend\Definitions\FinanceBackendResources::findOpeningBalanceJournal($record);
                if ($journal && $journal->is_closed) {
                    $docNumber = $journal->document_number ?: 'Saldo Awal';
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'opening_balance' => ["Jurnal Umum {$docNumber} Tidak dapat diubah/dihapus, karena sudah dicocokkan dengan rekening koran!"]
                    ]);
                }
            }
        }

        $saved = $this->persist($blueprint, $record, $payload);
        $this->notifyResourceChanged($blueprint->key, 'updated', $saved->id ?? null);

        return $saved;
    }

    public function delete(BackendResourceBlueprint $blueprint, Model $record): void
    {
        DB::transaction(function () use ($blueprint, $record): void {
            if ($blueprint->key === 'access-groups') {
                $groupName = strtolower(trim((string) ($record->name ?? '')));
                if (in_array($groupName, ['kasir', 'owner'], true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'name' => ['Grup akses bawaan (Kasir/Owner) tidak dapat dihapus.'],
                    ]);
                }
            }

            if ($record instanceof \App\Domain\Finance\Models\Account) {
                $journal = \App\Support\Backend\Definitions\FinanceBackendResources::findOpeningBalanceJournal($record);
                if ($journal && $journal->is_closed) {
                    $docNumber = $journal->document_number ?: 'Saldo Awal';
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'opening_balance' => ["Jurnal Umum {$docNumber} Tidak dapat diubah/dihapus, karena sudah dicocokkan dengan rekening koran!"]
                    ]);
                }
            }

            if ($blueprint->key !== 'period-ends' && $record instanceof \App\Domain\Support\Models\OperationDocument) {
                if ($record->is_closed) {
                    $docNumber = $record->document_number ?: '-';
                    $label = $record->document_type === 'general_journal' ? 'Jurnal Umum' : 'Transaksi';
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'document_number' => ["{$label} {$docNumber} Tidak dapat diubah/dihapus, karena sudah dicocokkan dengan rekening koran!"]
                    ]);
                }

                if ($record->entry_date && $this->isPeriodClosed($record->entry_date)) {
                    $formattedDate = \Carbon\Carbon::parse($record->entry_date)->format('d/m/Y');
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'entry_date' => ["Transaksi tidak dapat dihapus karena periode tanggal tersebut ({$formattedDate}) sudah ditutup oleh Proses Akhir Bulan."]
                    ]);
                }
            }

            $costingKeys = [
                'goods-receipts',
                'sales-deliveries',
                'sales-returns',
                'purchase-returns',
                'inventory-adjustments',
                'work-completions',
                'material-additions',
                'stock-transfers',
                'stock-opname-results',
            ];
            if (in_array($blueprint->key, $costingKeys)) {
                $this->revertCosting($record);
            }

            $before = $this->activityLogger->snapshot($record);

            $deletedRelatedDocId = null;
            if ($blueprint->key === 'cash-payments' && $record->related_document_id) {
                $deletedRelatedDocId = (int) $record->related_document_id;
            }

          // Hapus jurnal otomatis terkait jika ada

            \App\Domain\Support\Models\OperationDocument::where('document_type', 'general_journal')
                ->where('related_document_id', $record->id)
                ->delete();

            $oldDocs = [];
            if (in_array($blueprint->key, ['sales-receipts', 'purchase-payments']) && method_exists($record, 'lines')) {
                $oldDocs = $record->lines()->pluck('reference_code')->filter()->unique()->toArray();
            }

            $oldDepositIds = [];
            if ($blueprint->key === 'sales-invoices' && $record->metadata && isset($record->metadata['advance_payments'])) {
                foreach ($record->metadata['advance_payments'] as $adv) {
                    if (isset($adv['__depositId'])) {
                        $oldDepositIds[] = (int) $adv['__depositId'];
                    }
                }
            }

            $record->delete();

            if ($blueprint->key === 'sales-invoices' && !empty($oldDepositIds)) {
                $this->reconcileSalesDeposits($record, $oldDepositIds);
            }

            $this->activityLogger->logMutation(
                $blueprint,
                'delete',
                $record,
                $before,
                null,
            );

            if ($deletedRelatedDocId) {
                $this->reconcileExpenseOrPayrollPayment($deletedRelatedDocId);
            }

            // Reconcile payment status on delete
            $this->reconcilePayments($blueprint, $record, $oldDocs);

            // Invalidate dashboard caches on mutation
            $this->invalidateDashboardCache();

            $this->notifyResourceChanged($blueprint->key, 'deleted', $record->id ?? null);
        }, 3);
    }

    protected function persist(BackendResourceBlueprint $blueprint, Model $record, array $payload): Model
    {
        return DB::transaction(function () use ($blueprint, $record, $payload): Model {
            // 0a. Optimistic Concurrency Check (Mencegah Lost Update Problem)
            if ($record->exists && !empty($payload['expected_updated_at']) && method_exists($record, 'usesTimestamps') && $record->usesTimestamps()) {
                $freshRecord = DB::table($record->getTable())->where($record->getKeyName(), $record->getKey())->lockForUpdate()->first();
                if ($freshRecord && !empty($freshRecord->updated_at)) {
                    $freshTimestamp = \Carbon\Carbon::parse($freshRecord->updated_at)->timestamp;
                    $expectedTimestamp = \Carbon\Carbon::parse($payload['expected_updated_at'])->timestamp;
                    if ($freshTimestamp > $expectedTimestamp && ($freshTimestamp - $expectedTimestamp) >= 1) {
                        $docLabel = $record->document_number ?? $record->name ?? $record->code ?? $blueprint->label;
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'concurrency' => [
                                "Data '{$docLabel}' telah diperbarui oleh pengguna lain sejak Anda membuka formulir ini. Silakan muat ulang (refresh) halaman untuk melihat versi terbaru sebelum menyimpan perubahan."
                            ],
                        ]);
                    }
                }
            }

            // 0. Auto-numbering sequential generation
            if (!$record->exists) {
                if (is_subclass_of($blueprint->modelClass(), \App\Domain\Support\Models\OperationDocument::class)) {
                    $docNumber = $payload['document_number'] ?? '';
                    if (empty($docNumber) || $this->isAutoGeneratedNumber($docNumber, $blueprint->key)) {
                        $payload['document_number'] = $this->generateNextSequentialNumber($blueprint->key, $payload['entry_date'] ?? null);
                    }
                    if (empty($payload['status'])) {
                        $payload['status'] = 'Selesai';
                    }
                    if ($blueprint->key === 'general-journals') {
                        $isDirect = empty($payload['reference_number'])
                            || ($payload['process_type'] ?? '') === 'general-journal'
                            || (($payload['metadata']['transaction_type_value'] ?? '') === 'general-journal');
                        if ($isDirect) {
                            $payload['reference_number'] = $payload['document_number'];
                            if (!isset($payload['metadata']) || !is_array($payload['metadata'])) {
                                $payload['metadata'] = [];
                            }
                            $payload['metadata']['transaction_number'] = $payload['document_number'];
                        }
                    }
                } elseif (in_array($blueprint->key, ['products', 'customers', 'suppliers', 'product-categories'], true)) {
                    $code = $payload['code'] ?? '';
                    if (empty($code) || $this->isAutoGeneratedNumber($code, $blueprint->key)) {
                        $payload['code'] = $this->generateNextSequentialNumber($blueprint->key);
                    }
                } elseif ($blueprint->key === 'employees') {
                    $code = $payload['employee_code'] ?? '';
                    if (empty($code) || $this->isAutoGeneratedNumber($code, $blueprint->key)) {
                        $payload['employee_code'] = $this->generateNextSequentialNumber($blueprint->key);
                    }
                }
            }

          // 1. Validasi Periode Ditutup (Period Lock)

            if ($blueprint->key !== 'period-ends' && is_subclass_of($blueprint->modelClass(), \App\Domain\Support\Models\OperationDocument::class)) {
                $targetDate = $payload['entry_date'] ?? ($record->exists ? $record->entry_date : null);
                if ($targetDate && $this->isPeriodClosed($targetDate)) {
                    $formattedDate = \Carbon\Carbon::parse($targetDate)->format('d/m/Y');
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'entry_date' => ["Transaksi tidak dapat disimpan karena periode untuk tanggal tersebut ({$formattedDate}) sudah ditutup oleh Proses Akhir Bulan."]
                    ]);
                }
            }

            // 1b. Validasi Dokumen Terekonsiliasi (Reconciliation Lock)
            if ($record->exists && $blueprint->key !== 'period-ends' && $record instanceof \App\Domain\Support\Models\OperationDocument && $record->is_closed) {
                $docNumber = $record->document_number ?: '-';
                $label = $record->document_type === 'general_journal' ? 'Jurnal Umum' : 'Transaksi';
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'document_number' => ["{$label} {$docNumber} Tidak dapat diubah/dihapus, karena sudah dicocokkan dengan rekening koran!"]
                ]);
            }

          // 2. Rekalkulasi & Validasi Total di Sisi Backend (Price/Total Manipulation Protection)

            if ($blueprint->key !== 'period-ends' && is_subclass_of($blueprint->modelClass(), \App\Domain\Support\Models\OperationDocument::class)) {
                $itemKeys = [
                    'sales-invoices', 'sales-orders', 'sales-quotes', 'sales-deliveries', 'sales-returns',
                    'purchase-invoices', 'purchase-orders', 'purchase-returns', 'goods-receipts',
                    'inventory-adjustments', 'work-orders', 'material-additions', 'work-completions',
                    'stock-transfers', 'delivery-orders', 'asset-changes', 'asset-disposals', 'asset-moves',
                    'item-requests', 'price-adjustments',
                ];
                if (isset($payload['lines']) && is_array($payload['lines'])) {
                    foreach ($payload['lines'] as &$line) {
                        if (isset($line['payment_amount']) && (!isset($line['total_amount']) || (float)$line['total_amount'] === 0.0)) {
                            $line['total_amount'] = (float) $line['payment_amount'];
                        }
                    }
                    unset($line);
                }

                if (in_array($blueprint->key, $itemKeys) && isset($payload['lines']) && is_array($payload['lines'])) {
                    $grossSubtotal = 0.0;
                    $discountTotal = 0.0;
                    $taxTotal = 0.0;
                    $priceWarnings = [];

                    foreach ($payload['lines'] as &$line) {
                        if (empty($line['product_id']) && !empty($line['reference_code'])) {
                            $line['product_id'] = \App\Domain\Catalog\Models\Product::where('code', $line['reference_code'])->value('id');
                        }
                        if (empty($line['product_id']) && !empty($line['description'])) {
                            $line['product_id'] = \App\Domain\Catalog\Models\Product::where('name', $line['description'])->value('id');
                        }
                        if (empty($line['unit_id']) && !empty($line['product_id'])) {
                            $prod = \App\Domain\Catalog\Models\Product::find($line['product_id']);
                            if ($prod) {
                                $line['unit_id'] = $prod->purchase_unit_id ?? $prod->base_unit_id;
                            }
                        }

                        $qty = (float)($line['quantity'] ?? 0.0);
                        $price = (float)($line['unit_price'] ?? 0.0);
                        $discount = (float)($line['discount_amount'] ?? 0.0);

                        $lineGross = max(0.0, $qty * $price);
                        $lineTotal = max(0.0, $lineGross - $discount);
                        $line['total_amount'] = $lineTotal;

                        $grossSubtotal += $lineGross;
                        $discountTotal += $discount;

                        if (in_array($blueprint->key, ['sales-invoices', 'sales-orders'], true) && !empty($line['product_id'])) {
                            $checkProd = isset($prod) && $prod?->id === (int) $line['product_id']
                                ? $prod
                                : \App\Domain\Catalog\Models\Product::find($line['product_id']);
                            if ($checkProd && (float) ($checkProd->default_purchase_price ?? 0) > 0 && $price < (float) $checkProd->default_purchase_price) {
                                $priceWarnings[] = [
                                    'product_id' => $checkProd->id,
                                    'product_name' => $checkProd->name,
                                    'unit_price' => $price,
                                    'cost_price' => (float) $checkProd->default_purchase_price,
                                ];
                            }
                        }
                    }
                    unset($line);

                    if (!empty($priceWarnings)) {
                        $meta = (array) ($payload['metadata'] ?? []);
                        $meta['price_warnings'] = $priceWarnings;
                        $payload['metadata'] = $meta;
                        \Illuminate\Support\Facades\Log::warning("Peringatan Harga Jual di Bawah HPP pada {$blueprint->key} oleh user ID " . (auth()->id() ?? 'system'));
                    }

                    $taxId = $payload['tax_id'] ?? null;
                    $taxRate = 0.0;
                    if ($taxId) {
                        $taxRecord = \App\Domain\Finance\Models\Tax::find($taxId);
                        $taxRate = $taxRecord ? ((float) $taxRecord->rate / 100.0) : 0.11;
                    }

                    $netTaxable = max(0.0, $grossSubtotal - $discountTotal);
                    $taxTotal = $taxId ? round($netTaxable * $taxRate, 2) : 0.0;
                    $totalAmount = max(0.0, $netTaxable + $taxTotal);

                    $payload['subtotal'] = $grossSubtotal;
                    $payload['discount_total'] = $discountTotal;
                    $payload['tax_total'] = $taxTotal;
                    $payload['total_amount'] = $totalAmount;
                }

                if (in_array($blueprint->key, ['sales-invoices', 'purchase-invoices'], true)) {
                    $totalVal = (float) ($payload['total_amount'] ?? 0.0);
                    $paidVal = (float) ($record->paid_amount ?? 0.0);
                    $outstandingVal = max(0.0, $totalVal - $paidVal);
                    $payload['paid_amount'] = $paidVal;
                    $payload['outstanding_amount'] = $outstandingVal;
                    $payload['status'] = $outstandingVal <= 0.01 ? 'Lunas' : 'Belum Lunas';
                }
            }

          // Validasi logika bisnis

            if ($blueprint->key === 'general-journals') {
                $lines = $payload['lines'] ?? [];
                $totalDebit = 0;
                $totalCredit = 0;
                foreach ($lines as $line) {
                    $totalDebit += (float) ($line['debit_amount'] ?? 0);
                    $totalCredit += (float) ($line['credit_amount'] ?? 0);
                }
                if (abs($totalDebit - $totalCredit) > 0.001) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'lines' => ['Total Debet harus sama dengan Total Kredit (Jurnal Umum harus seimbang / balance).']
                    ]);
                }
            }

            // Validasi Anti-Overpayment (Nilai bayar tidak boleh melebihi sisa tagihan faktur)
            if (in_array($blueprint->key, ['sales-receipts', 'purchase-payments'], true) && !empty($payload['lines'])) {
                foreach ($payload['lines'] as $line) {
                    $refCode = trim($line['reference_code'] ?? '');
                    $payAmt = (float) ($line['total_amount'] ?? $line['payment_amount'] ?? 0);
                    if ($refCode !== '' && $payAmt > 0) {
                        $invDoc = \App\Domain\Support\Models\OperationDocument::where('document_number', $refCode)->lockForUpdate()->first();
                        if ($invDoc) {
                            $existingPaidQuery = DB::table('operation_document_lines')
                                ->join('operation_documents', 'operation_document_lines.operation_document_id', '=', 'operation_documents.id')
                                ->where('operation_document_lines.reference_code', $refCode)
                                ->whereIn('operation_documents.document_type', ['sales_receipt', 'purchase_payment', 'sales_return', 'purchase_return'])
                                ->whereNotIn('operation_documents.status', ['Void', 'Cancelled', 'void', 'cancelled']);

                            if ($record->exists) {
                                $existingPaidQuery->where('operation_documents.id', '!=', $record->id);
                            }
                            $otherPaid = (float) $existingPaidQuery->sum('operation_document_lines.total_amount');

                            $advanceTotal = 0.0;
                            if ($invDoc->metadata && isset($invDoc->metadata['advance_payments']) && is_array($invDoc->metadata['advance_payments'])) {
                                foreach ($invDoc->metadata['advance_payments'] as $adv) {
                                    $amt = $adv['amount'] ?? 0;
                                    if (is_string($amt)) {
                                        $amt = (float) preg_replace('/[^\d]/', '', $amt);
                                    }
                                    $advanceTotal += (float) $amt;
                                }
                            }

                            $maxPayable = max(0.0, (float) $invDoc->total_amount - ($otherPaid + $advanceTotal));
                            if ($payAmt > ($maxPayable + 1.0)) {
                                $docLabel = $blueprint->key === 'sales-receipts' ? 'Faktur Penjualan' : 'Faktur Pembelian';
                                throw \Illuminate\Validation\ValidationException::withMessages([
                                    'lines' => ["Nilai pembayaran untuk {$docLabel} [{$refCode}] (Rp " . number_format($payAmt, 0, ',', '.') . ") melebihi sisa tagihan yang belum lunas (Rp " . number_format($maxPayable, 0, ',', '.') . ")."]
                                ]);
                            }
                        }
                    }
                }
            }

            // Validasi Gudang Transfer Antar Gudang
            if ($blueprint->key === 'stock-transfers') {
                $fromWarehouseId = $payload['warehouse_id'] ?? null;
                $toWarehouseId = $payload['counterpart_warehouse_id'] ?? null;
                if ($fromWarehouseId && $toWarehouseId && (int) $fromWarehouseId === (int) $toWarehouseId) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'counterpart_warehouse_id' => ['Gudang tujuan transfer tidak boleh sama dengan gudang asal.']
                    ]);
                }
            }

            // Validasi & Kalkulasi Penyesuaian Persediaan (Inventory Adjustment)
            if ($blueprint->key === 'inventory-adjustments' && !empty($payload['lines'])) {
                // Kunci baris produk yang terlibat secara konsisten untuk mencegah race condition & stok negatif
                $productIdsToLock = collect($payload['lines'])
                    ->map(function ($l) {
                        $pId = $l['product_id'] ?? null;
                        if (!$pId && !empty($l['reference_code'])) {
                            $pId = \App\Domain\Catalog\Models\Product::where('code', $l['reference_code'])->value('id');
                        }
                        if (!$pId && !empty($l['description'])) {
                            $pId = \App\Domain\Catalog\Models\Product::where('name', $l['description'])->value('id');
                        }
                        return $pId ? (int) $pId : null;
                    })
                    ->filter()
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                if (!empty($productIdsToLock)) {
                    DB::table('products')->whereIn('id', $productIdsToLock)->lockForUpdate()->get();
                }

                $docWarehouseId = $payload['warehouse_id'] ?? null;
                foreach ($payload['lines'] as &$adjLine) {
                    $productId = $adjLine['product_id'] ?? null;
                    if (!$productId && !empty($adjLine['reference_code'])) {
                        $productId = \App\Domain\Catalog\Models\Product::where('code', $adjLine['reference_code'])->value('id');
                    }
                    if (!$productId && !empty($adjLine['description'])) {
                        $productId = \App\Domain\Catalog\Models\Product::where('name', $adjLine['description'])->value('id');
                    }

                    if (!$productId) {
                        continue;
                    }

                    $lineWarehouseId = $adjLine['warehouse_id'] ?? $docWarehouseId ?? null;
                    if (!$lineWarehouseId) {
                        $lineWarehouseId = \App\Domain\Catalog\Models\Warehouse::first()?->id ?? 1;
                    }
                    $adjLine['warehouse_id'] = $lineWarehouseId;

                    $attrs = is_array($adjLine['attributes'] ?? null)
                        ? $adjLine['attributes']
                        : (is_string($adjLine['attributes'] ?? null) ? json_decode($adjLine['attributes'], true) : []);
                    $adjType = $attrs['adjustment_type'] ?? 'Penambahan';
                    $qty = (float) ($adjLine['quantity'] ?? 0);

                    // Ambil stok saat ini untuk kombinasi product & warehouse
                    $stockMap = app(\App\Support\Backend\Queries\InventoryInquiryQueryService::class)->buildStockMap([
                        'product_id' => $productId,
                        'warehouse_id' => $lineWarehouseId,
                        'exclude_document_id' => $record->exists ? $record->id : null,
                    ]);

                    $compositeKey = sprintf('%d:%d', $productId, $lineWarehouseId);
                    $currentStock = (float) ($stockMap[$compositeKey] ?? 0.0);

                    $product = \App\Domain\Catalog\Models\Product::find($productId);
                    $productName = $product?->name ?? 'Barang';
                    $warehouse = \App\Domain\Catalog\Models\Warehouse::find($lineWarehouseId);
                    $warehouseName = $warehouse?->name ?? 'Gudang';

                    if ($adjType === 'Penambahan') {
                        if ($qty <= 0) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'lines' => ["Kuantitas penambahan barang '{$productName}' harus lebih besar dari 0."]
                            ]);
                        }
                        $attrs['system_quantity'] = $currentStock;
                        $attrs['delta_quantity'] = $qty;
                    } elseif ($adjType === 'Pengurangan') {
                        if ($qty <= 0) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'lines' => ["Kuantitas pengurangan barang '{$productName}' harus lebih besar dari 0."]
                            ]);
                        }
                        if ($currentStock <= 0) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'lines' => ["Stok barang '{$productName}' di gudang '{$warehouseName}' saat ini 0. Pengurangan stok tidak dapat dilakukan."]
                            ]);
                        }
                        if ($qty > $currentStock) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'lines' => ["Kuantitas pengurangan ({$qty}) untuk barang '{$productName}' melebihi stok yang tersedia ({$currentStock}) di gudang '{$warehouseName}'."]
                            ]);
                        }
                        $attrs['system_quantity'] = $currentStock;
                        $attrs['delta_quantity'] = -$qty;
                    } elseif ($adjType === 'Atur Stok') {
                        if ($qty < 0) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'lines' => ["Kuantitas fisik untuk atur stok barang '{$productName}' tidak boleh bernilai negatif."]
                            ]);
                        }
                        $delta = $qty - $currentStock;
                        $attrs['system_quantity'] = $currentStock;
                        $attrs['physical_quantity'] = $qty;
                        $attrs['delta_quantity'] = $delta;
                    }

                    $adjLine['attributes'] = $attrs;
                }
                unset($adjLine);
            }

            if ($blueprint->key === 'sales-invoices') {
                $advancePayments = $payload['metadata']['advance_payments'] ?? [];
                $totalAdvance = 0.0;
                foreach ($advancePayments as $adv) {
                    $amt = $adv['amount'] ?? 0;
                    if (is_string($amt)) {
                        $amt = (float) preg_replace('/[^\d]/', '', $amt);
                    }
                    $totalAdvance += (float) $amt;
                }

                $totalInvoice = (float) ($payload['total_amount'] ?? 0.0);
                if ($totalAdvance > $totalInvoice) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'advance_payments' => ["Total alokasi Uang Muka tidak boleh melebihi Total Faktur Penjualan (Total Uang Muka: Rp " . number_format($totalAdvance, 0, ',', '.') . ", Total Faktur: Rp " . number_format($totalInvoice, 0, ',', '.') . ")."]
                    ]);
                }

                $invoiceTaxId = $payload['tax_id'] ?? null;
                foreach ($advancePayments as $adv) {
                    $depositId = $adv['__depositId'] ?? null;
                    if ($depositId) {
                        $deposit = DB::table('operation_documents')->where('id', $depositId)->lockForUpdate()->first();
                        if ($deposit && !empty($deposit->tax_id ?? null) && !$invoiceTaxId) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'tax_id' => ["Uang Muka [{$deposit->document_number}] menggunakan PPN. Faktur Penjualan ini juga wajib menggunakan PPN."]
                            ]);
                        }
                    }
                }

                $ignoreStockWarning = filter_var($payload['metadata']['ignore_stock_warning'] ?? false, FILTER_VALIDATE_BOOLEAN);

                if (!$ignoreStockWarning) {
                    $warehouseId = $payload['warehouse_id'] ?? null;
                    if ($warehouseId) {
                        $lines = $payload['lines'] ?? [];
                        foreach ($lines as $index => $line) {
                            $productId = $line['product_id'] ?? null;
                            $qtyRequested = (float) ($line['quantity'] ?? 0);
                            if ($productId && $qtyRequested > 0) {
                                DB::table('products')->where('id', $productId)->lockForUpdate()->first();

                                $stockMap = app(\App\Support\Backend\Queries\InventoryInquiryQueryService::class)->paginateItemLocations([
                                    'product_id' => $productId,
                                    'warehouse_id' => $warehouseId,
                                    'per_page' => 1,
                                ]);
                                
                                $qtyAvailable = 0.0;
                                if (count($stockMap->items()) > 0) {
                                    $item = $stockMap->items()[0];
                                    $qtyAvailable = (float) ($item['saleable_stock'] ?? 0.0);
                                }
                                
                                if ($qtyRequested > $qtyAvailable) {
                                    $productName = DB::table('products')->where('id', $productId)->value('name') ?? 'Barang';
                                    $warehouseName = DB::table('warehouses')->where('id', $warehouseId)->value('name') ?? 'Utama';
                                    throw \Illuminate\Validation\ValidationException::withMessages([
                                        'stock_warning' => [
                                            'product_name' => $productName,
                                            'warehouse_name' => $warehouseName,
                                        ]
                                    ]);
                                }
                            }
                        }
                    }
                }
            }

          // Validasi lampiran wajib

            $blueprintToPreferenceMap = [
                'sales-quotes' => 'attachments-sales-quote',
                'sales-orders' => 'attachments-sales-order',
                'sales-deliveries' => 'attachments-sales-delivery',
                'sales-invoices' => 'attachments-sales-invoice',
                'sales-receipts' => 'attachments-sales-receipt',
                'sales-returns' => 'attachments-sales-return',
                'price-adjustments' => 'attachments-sales-discount',
                'purchase-orders' => 'attachments-purchase-order',
                'goods-receipts' => 'attachments-purchase-receipt',
                'purchase-invoices' => 'attachments-purchase-invoice',
                'purchase-payments' => 'attachments-purchase-payment',
                'purchase-returns' => 'attachments-purchase-return',
                'supplier-prices' => 'attachments-purchase-price',
                'item-requests' => 'attachments-inventory-request',
                'stock-transfers' => 'attachments-inventory-transfer',
                'inventory-adjustments' => 'attachments-inventory-adjustment',
                'work-orders' => 'attachments-inventory-job-order',
                'material-additions' => 'attachments-inventory-material-addition',
                'work-completions' => 'attachments-inventory-job-completion',
                'stock-opname-orders' => 'attachments-inventory-stock-opname-request',
                'stock-opname-results' => 'attachments-inventory-stock-opname-result',
                'expense-entries' => 'attachments-other-expense-record',
                'payroll-entries' => 'attachments-other-salary-record',
                'general-journals' => 'attachments-other-general-journal',
                'cash-payments' => 'attachments-other-payment',
                'cash-receipts' => 'attachments-other-receipt',
                'bank-transfers' => 'attachments-other-bank-transfer',
                'fixed-assets' => 'attachments-other-fixed-asset',
                'asset-changes' => 'attachments-other-fixed-asset-change',
                'asset-disposals' => 'attachments-other-fixed-asset-disposal',
                'asset-moves' => 'attachments-other-fixed-asset-transfer',
            ];

            $prefKey = $blueprintToPreferenceMap[$blueprint->key] ?? null;
            if ($prefKey && \Illuminate\Support\Facades\Schema::hasTable('preference_settings')) {
                $setting = DB::table('preference_settings')
                    ->where('setting_key', $prefKey)
                    ->first();

                $isEnabled = false;
                if ($setting !== null) {
                    $decoded = json_decode($setting->value, true);
                    $isEnabled = $decoded === 'true' || $decoded === true || $decoded === '1' || $decoded === 1;
                }

                if ($isEnabled) {
                    $hasAttachmentsInPayload = !empty($payload['attachment_ids']);
                    $hasExistingAttachments = false;
                    if ($record->exists) {
                        $hasExistingAttachments = DB::table('attachments')
                            ->where('attachable_type', get_class($record))
                            ->where('attachable_id', $record->getKey())
                            ->exists();
                    }
                    if (!$hasAttachmentsInPayload && !$hasExistingAttachments) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'attachments' => ["Lampiran wajib disertakan untuk transaksi {$blueprint->label} sesuai pengaturan preferensi."]
                        ]);
                    }
                }
            }

            $before = $record->exists ? $this->activityLogger->snapshot($record) : null;

          // Kembalikan costing lama

            $costingKeys = [
                'goods-receipts',
                'sales-deliveries',
                'sales-returns',
                'purchase-returns',
                'inventory-adjustments',
                'work-completions',
                'material-additions',
                'stock-transfers',
                'stock-opname-results',
            ];
            $wasExisting = $record->exists;
            if ($wasExisting && in_array($blueprint->key, $costingKeys)) {
                $this->revertCosting($record);
            }

            if ($blueprint->key === 'accounts') {
                $autoCode = filter_var($payload['auto_code'] ?? true, FILTER_VALIDATE_BOOLEAN);
                $payload['auto_code'] = $autoCode;
                if ($autoCode) {
                    if (!empty($payload['parent_id'])) {
                        $parent = \App\Domain\Finance\Models\Account::find($payload['parent_id']);
                        if ($parent) {
                            $needsGeneration = !$record->exists 
                                || $record->parent_id != $payload['parent_id'] 
                                || empty($record->code);

                            if ($needsGeneration) {
                                if (preg_match('/^(\d{3}\.\d{3})-00$/', $parent->code, $matches)) {
                                    // Parent is a sub-header ending in -00 (e.g. 111.101-00) -> children 111.101-01, 02...
                                    $prefix = $matches[1];
                                    $children = \App\Domain\Finance\Models\Account::where('parent_id', $parent->id)->pluck('code')->all();
                                    $maxSeq = 0;
                                    foreach ($children as $cCode) {
                                        if (preg_match('/^' . preg_quote($prefix, '/') . '-(\d{2})$/', $cCode, $cm)) {
                                            $maxSeq = max($maxSeq, (int) $cm[1]);
                                        }
                                    }
                                    $nextSeq = str_pad($maxSeq + 1, 2, '0', STR_PAD_LEFT);
                                    $generatedCode = "{$prefix}-{$nextSeq}";
                                } elseif (preg_match('/^(\d{3})\.000-00$/', $parent->code, $matches)) {
                                    // Parent is a root header like 111.000-00 -> next sub-header 111.101-00...
                                    $prefix = $matches[1];
                                    $children = \App\Domain\Finance\Models\Account::where('parent_id', $parent->id)->pluck('code')->all();
                                    $maxSub = 100;
                                    foreach ($children as $cCode) {
                                        if (preg_match('/^' . preg_quote($prefix, '/') . '\.(\d{3})-00$/', $cCode, $cm)) {
                                            $maxSub = max($maxSub, (int) $cm[1]);
                                        }
                                    }
                                    $nextSub = str_pad($maxSub + 1, 3, '0', STR_PAD_LEFT);
                                    $generatedCode = "{$prefix}.{$nextSub}-00";
                                } else {
                                    // Numeric fallback
                                    $parentCode = (string) preg_replace('/[^0-9]/', '', $parent->code);
                                    $existingChildren = \App\Domain\Finance\Models\Account::where('parent_id', $parent->id)
                                        ->when($record->exists, fn ($q) => $q->where('id', '!=', $record->id))
                                        ->get();
                                    $index = count($existingChildren) + 1;
                                    do {
                                        $suffix = str_pad($index, 2, '0', STR_PAD_LEFT);
                                        $generatedCode = $parentCode . $suffix;
                                        $index++;
                                    } while (\App\Domain\Finance\Models\Account::where('code', $generatedCode)->where('id', '!=', $record->id ?? 0)->exists());
                                }

                                $payload['code'] = $generatedCode;
                            } else {
                                $payload['code'] = $record->code;
                            }
                        }
                    } else {
                        $needsGeneration = !$record->exists 
                            || empty($record->code)
                            || !empty($record->parent_id)
                            || (isset($payload['account_type']) && $record->account_type != $payload['account_type']);

                        if ($needsGeneration) {
                            $type = $payload['account_type'] ?? 'Cash/Bank';
                            $typePrefixMap = [
                                'Cash/Bank' => '111',
                                'Receivable' => '112',
                                'Inventory' => '115',
                                'Other Current Asset' => '116',
                                'Fixed Asset' => '121',
                                'Accumulated Depreciation' => '122',
                                'Other Asset' => '123',
                                'Payable' => '211',
                                'Other Current Liability' => '213',
                                'Long Term Liability' => '221',
                                'Equity' => '311',
                                'Revenue' => '411',
                                'Cost of Sales' => '511',
                                'Expense' => '611',
                                'Other Expense' => '711',
                                'Other Revenue' => '811',
                            ];
                            $prefix = $typePrefixMap[$type] ?? '999';
                            
                            $index = 1;
                            do {
                                $seqNum = str_pad($index, 3, '0', STR_PAD_LEFT);
                                $generatedCode = "{$prefix}.{$seqNum}-00";
                                $index++;
                            } while (\App\Domain\Finance\Models\Account::where('code', $generatedCode)->where('id', '!=', $record->id ?? 0)->exists());

                            $payload['code'] = $generatedCode;
                        } else {
                            $payload['code'] = $record->code;
                        }
                    }
                }
            }

            if (isset($payload['lines']) && is_array($payload['lines'])) {
                foreach ($payload['lines'] as &$line) {
                    if (empty($line['account_id']) && !empty($line['reference_code'])) {
                        $code = trim($line['reference_code']);
                        $accId = \App\Domain\Finance\Models\Account::where('code', $code)->value('id');
                        if ($accId) {
                            $line['account_id'] = $accId;
                        }
                    }
                }
                unset($line);
            }

            if ($blueprint->key === 'general-journals') {
                $docNum = $payload['document_number'] ?? $record->document_number ?? '';
                $isDirect = empty($payload['reference_number'])
                    || ($payload['process_type'] ?? '') === 'general-journal'
                    || (($payload['metadata']['transaction_type_value'] ?? '') === 'general-journal');

                if ($isDirect) {
                    if (empty($payload['reference_number'])) {
                        $payload['reference_number'] = $docNum;
                    }
                    if (!isset($payload['metadata']) || !is_array($payload['metadata'])) {
                        $payload['metadata'] = $record->metadata ?? [];
                    }
                    if (empty($payload['metadata']['transaction_number'])) {
                        $payload['metadata']['transaction_number'] = $payload['reference_number'];
                    }
                }
            }

            $record->fill(Arr::only($payload, $record->getFillable()));
            $record->save();

            if ($blueprint->key === 'accounts' && $record instanceof \App\Domain\Finance\Models\Account && $record->wasChanged('code')) {
                $this->syncChildAccountCodes($record);
            }

            $oldDocs = [];
            if ($record->exists && in_array($blueprint->key, ['sales-receipts', 'purchase-payments']) && method_exists($record, 'lines')) {
                $oldDocs = $record->lines()->pluck('reference_code')->filter()->unique()->toArray();
            }

            $blueprint->sync($record, $payload);

            if ($blueprint->key === 'sales-invoices') {
                $rawMetadata = $record->getOriginal('metadata');
                $oldMetadata = is_string($rawMetadata) ? json_decode($rawMetadata, true) : ($rawMetadata ?? []);
                $oldDepositIds = [];
                if (isset($oldMetadata['advance_payments'])) {
                    foreach ($oldMetadata['advance_payments'] as $adv) {
                        if (isset($adv['__depositId'])) {
                            $oldDepositIds[] = (int) $adv['__depositId'];
                        }
                    }
                }
                $this->reconcileSalesDeposits($record, $oldDepositIds);
            }

            if ($blueprint->key === 'cash-payments') {
                $originalRelatedId = $wasExisting ? $record->getOriginal('related_document_id') : null;
                $currentRelatedId = $record->related_document_id;

                if ($originalRelatedId && $originalRelatedId != $currentRelatedId) {
                    $this->reconcileExpenseOrPayrollPayment((int) $originalRelatedId);
                }
                if ($currentRelatedId) {
                    $this->reconcileExpenseOrPayrollPayment((int) $currentRelatedId);
                }
            }

          // Terapkan costing baru

            if (in_array($blueprint->key, $costingKeys)) {
                $this->applyCosting($record);
            }

            if (array_key_exists('attachment_ids', $payload) && method_exists($record, 'attachments')) {
                $attachmentIds = $payload['attachment_ids'] ?? [];

                \App\Domain\Support\Models\Attachment::whereIn('id', $attachmentIds)
                    ->where(function ($q) use ($record) {
                        $q->whereNull('attachable_id')
                          ->orWhere(function ($sub) use ($record) {
                              $sub->where('attachable_type', get_class($record))
                                  ->where('attachable_id', $record->getKey());
                          });
                    })
                    ->update([
                        'attachable_type' => get_class($record),
                        'attachable_id' => $record->getKey(),
                    ]);

                $record->attachments()
                    ->whereNotIn('id', $attachmentIds)
                    ->get()
                    ->each(function ($attachment): void {
                        if (\Illuminate\Support\Facades\Storage::disk('public')->exists($attachment->file_path)) {
                            \Illuminate\Support\Facades\Storage::disk('public')->delete($attachment->file_path);
                        }
                        $attachment->delete();
                    });
            }

            $freshRecord = $record->fresh($blueprint->with) ?? $record;

            $this->activityLogger->logMutation(
                $blueprint,
                $record->wasRecentlyCreated ? 'create' : 'update',
                $freshRecord,
                $before,
                $this->activityLogger->snapshot($freshRecord),
            );

            // Post to Jurnal Umum
            $this->postToGeneralJournal($freshRecord);

            // Auto-create sales receipt atomically for paid invoices (e.g. POS mobile)
            if ($blueprint->key === 'sales-invoices' && !$wasExisting && $freshRecord instanceof \App\Domain\Support\Models\OperationDocument) {
                $this->autoCreateSalesReceiptForPaidInvoice($freshRecord);
            }

            // Reconcile payment status
            $this->reconcilePayments($blueprint, $freshRecord, $oldDocs);

            // Invalidate dashboard caches on mutation
            $this->invalidateDashboardCache();

            return $freshRecord;
        }, 3);
    }

    /**
     * Memeriksa apakah periode tanggal yang diberikan sudah ditutup.
     */
    protected function isPeriodClosed(mixed $date): bool
    {
        if (empty($date)) {
            return false;
        }

        try {
            $dt = \Carbon\Carbon::parse($date);
            $year = (string) $dt->format('Y');
            $monthNum = (int) $dt->format('n');

            $monthsMap = [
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

            $monthName = $monthsMap[$monthNum] ?? '';
            if (empty($monthName)) {
                return false;
            }

            return DB::table('operation_documents')
                ->where('document_type', 'period_end')
                ->where('metadata->month', $monthName)
                ->where('metadata->year', $year)
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Hapus seluruh cache widget dashboard.
     */
    protected function invalidateDashboardCache(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
    }

    /**
     * Cek apakah nomor dokumen adalah nomor otomatis (generated/draft/placeholder).
     */
    protected function isAutoGeneratedNumber(string $number, string $resourceKey): bool
    {
        $number = trim($number);
        if ($number === '' || in_array(strtolower($number), ['auto', 'draft', 'default', 'trx-default', 'undefined', 'null'], true)) {
            return true;
        }

        // Teks placeholder nama modul form (misal: "Penyesuaian Persediaan", "Faktur Penjualan")
        if (preg_match('/penyesuaian|faktur|pembayaran|pesanan|penawaran|pengeluaran|penerimaan|transfer|jurnal|retur|beban|gaji|permintaan|perintah|formula/i', $number)) {
            return true;
        }

        // Format epoch timestamp: PREFIX.YYYY.MM.DD.1786797889961 atau PREFIX.YYYY.MM.1786797889961
        if (preg_match('/^[A-Z]+(\.[A-Z]+)?\.\d{4}(\.\d{2}){1,2}\.\d{9,}$/', $number)) {
            return true;
        }

        // Format titik lama: PREFIX.YYYY.MM.DD.HHMMSS (dengan DD)
        if (preg_match('/^[A-Z]+(\.[A-Z]+)?\.\d{4}\.\d{2}\.\d{2}\.\d{6,}$/', $number)) {
            return true;
        }

        // Format titik frontend: PREFIX.YYYY.MM.HHMMSS (6+ digit waktu/timestamp)
        if (preg_match('/^[A-Z]+(\.[A-Z]+)?\.\d{4}\.\d{2}\.\d{6,}$/', $number)) {
            return true;
        }

        // Format strip baru: PREFIX-YYYYMMDD-HHMMSS atau PREFIX-YYYYMMDDHHMMSS
        if (preg_match('/^[A-Z]+(\.[A-Z]+)?-\d{8}-\d+$/', $number) || preg_match('/^[A-Z]+-\d{14}$/', $number)) {
            return true;
        }

        if (in_array($resourceKey, ['customers', 'suppliers', 'employees', 'products', 'product-categories'], true)) {
            return empty($number) || strtolower($number) === 'auto';
        }

        return false;
    }

    /**
     * Generate nomor dokumen sekuensial urut ala Accurate (PREFIX.YYYY.MM.0001).
     */
    public function generateNextSequentialNumber(string $resourceKey, ?string $entryDate = null): string
    {
        $prefixes = [
            'sales-quotes' => 'PN',        // Penawaran Penjualan
            'sales-orders' => 'SO',        // Pesanan Penjualan
            'sales-deliveries' => 'SJ',    // Surat Jalan
            'sales-invoices' => 'FP',      // Faktur Penjualan
            'sales-returns' => 'RJ',       // Retur Penjualan
            'purchase-orders' => 'PO',     // Pesanan Pembelian
            'goods-receipts' => 'PB',      // Penerimaan Barang Supplier
            'purchase-invoices' => 'FB',   // Faktur Pembelian
            'purchase-returns' => 'RB',    // Retur Pembelian
            'payroll-entries' => 'GJ',     // Penggajian / Gaji
            'expense-entries' => 'BB',     // Beban Operasional
            'general-journals' => 'JU',    // Jurnal Umum
            'cash-payments' => 'KK',       // Kas Keluar
            'cash-receipts' => 'KM',       // Kas Masuk
            'bank-transfers' => 'TB',      // Transfer Bank
            'stock-transfers' => 'TP',     // Transfer Persediaan
            'sales-deposits' => 'UM',      // Uang Muka Penjualan
            'purchase-payments' => 'BYB',  // Bayar Pembelian Supplier
            'purchase-deposits' => 'UMP',  // Uang Muka Pembelian
            'sales-receipts' => 'KW',      // Kuitansi / Terima Penjualan
            'item-requests' => 'PBG',      // Permintaan Barang
            'inventory-adjustments' => 'PS', // Penyesuaian Stok
            'price-adjustments' => 'PH',   // Penyesuaian Harga
            'work-orders' => 'SPK',        // Surat Perintah Kerja
            'material-additions' => 'FPB', // Formula / Penambahan Bahan
            'work-completions' => 'SPP',   // Penyelesaian Pesanan
            'asset-changes' => 'PAA',      // Perubahan Aset
            'asset-disposals' => 'PDA',    // Penghentian Aset
            'asset-moves' => 'PMA',        // Pemindahan Aset
            'products' => 'BRG',           // Kode Barang
            'product-categories' => 'CAT', // Kode Kategori Barang
            'customers' => 'CUST',         // Kode Pelanggan
            'suppliers' => 'SUPP',         // Kode Pemasok
            'employees' => 'EMP',          // Kode Karyawan
        ];

        $prefix = $prefixes[$resourceKey] ?? 'DOC';
        
        $date = $entryDate ? \Carbon\Carbon::parse($entryDate) : now();
        $year = $date->format('Y');
        $month = $date->format('m');
        
        $targetTable = match ($resourceKey) {
            'products' => 'products',
            'product-categories' => 'product_categories',
            'customers' => 'customers',
            'suppliers' => 'suppliers',
            'employees' => 'employees',
            default => 'operation_documents',
        };
        $targetColumn = match ($resourceKey) {
            'products', 'product-categories', 'customers', 'suppliers' => 'code',
            'employees' => 'employee_code',
            default => 'document_number',
        };

        $shortMasterResources = ['customers', 'suppliers', 'employees', 'products', 'product-categories'];
        if (in_array($resourceKey, $shortMasterResources, true)) {
            $digits = $resourceKey === 'products' ? 4 : 3;
            $latest = DB::table($targetTable)
                ->where($targetColumn, 'like', "{$prefix}-%")
                ->lockForUpdate()
                ->orderBy('id', 'desc')
                ->get()
                ->first(function ($doc) use ($targetColumn) {
                    $val = $doc->{$targetColumn} ?? '';
                    $parts = explode('-', $val);
                    return count($parts) === 2 && is_numeric(end($parts));
                });

            $nextSeq = 1;
            if ($latest) {
                $parts = explode('-', $latest->{$targetColumn});
                $nextSeq = ((int) end($parts)) + 1;
            }

            do {
                $candidateNumber = sprintf('%s-%0'.$digits.'d', $prefix, $nextSeq);
                $exists = DB::table($targetTable)->where($targetColumn, $candidateNumber)->exists();
                if ($exists) {
                    $nextSeq++;
                }
            } while ($exists);

            return $candidateNumber;
        }

        // Cari nomor terakhir di bulan dan tahun yang sama dengan lockForUpdate untuk mencegah bentrokan concurrency
        $latest = DB::table($targetTable)
            ->where($targetColumn, 'like', "{$prefix}.{$year}.{$month}.%")
            ->lockForUpdate()
            ->orderBy('id', 'desc')
            ->get()
            ->first(function ($doc) use ($targetColumn) {
                // Hanya ambil yang berformat PREFIX.YYYY.MM.0001 (4 bagian)
                $val = $doc->{$targetColumn} ?? '';
                $parts = explode('.', $val);
                return count($parts) === 4 && is_numeric(end($parts)) && strlen(end($parts)) <= 5;
            });

        $nextSeq = 1;
        if ($latest) {
            $val = $latest->{$targetColumn} ?? '';
            $parts = explode('.', $val);
            $lastPart = end($parts);
            if (is_numeric($lastPart)) {
                $nextSeq = ((int) $lastPart) + 1;
            }
        }

        do {
            $seqString = str_pad($nextSeq, 4, '0', STR_PAD_LEFT);
            $candidateNumber = "{$prefix}.{$year}.{$month}.{$seqString}";
            $exists = DB::table($targetTable)->where($targetColumn, $candidateNumber)->exists();
            if ($exists) {
                $nextSeq++;
            }
        } while ($exists);

        return $candidateNumber;
    }

    /**
     * Dapatkan tipe dokumen berdasarkan key resource.
     */
    protected function getDocumentTypeFromResource(string $resourceKey): string
    {
        $map = [
            'sales-quotes' => 'sales_quote',
            'sales-orders' => 'sales_order',
            'sales-deliveries' => 'sales_delivery',
            'sales-invoices' => 'sales_invoice',
            'sales-returns' => 'sales_return',
            'purchase-orders' => 'purchase_order',
            'goods-receipts' => 'goods_receipt',
            'purchase-invoices' => 'purchase_invoice',
            'purchase-returns' => 'purchase_return',
            'payroll-entries' => 'payroll_entry',
            'expense-entries' => 'expense_entry',
            'general-journals' => 'general_journal',
            'cash-payments' => 'cash_payment',
            'cash-receipts' => 'cash_receipt',
            'bank-transfers' => 'bank_transfer',
            'sales-deposits' => 'sales_deposit',
            'purchase-deposits' => 'purchase_deposit',
            'purchase-payments' => 'purchase_payment',
            'sales-receipts' => 'sales_receipt',
            'item-requests' => 'item_request',
        ];
        return $map[$resourceKey] ?? str_replace('-', '_', rtrim($resourceKey, 's'));
    }

    /**
     * Posting otomatis transaksi ke Jurnal Umum.
     */
    public function postToGeneralJournal(Model $record): void
    {
        if (!($record instanceof \App\Domain\Support\Models\OperationDocument)) {
            return;
        }

        $postableTypes = [
            'expense_entry',
            'payroll_entry',
            'cash_payment',
            'cash_receipt',
            'bank_transfer',
            'sales_invoice',
            'purchase_invoice',
            'sales_receipt',
            'purchase_payment',
            'sales_return',
            'purchase_return',
            'sales_deposit',
            'purchase_deposit',
        ];
        if (!in_array($record->document_type, $postableTypes)) {
            return;
        }

        $journal = \App\Domain\Support\Models\OperationDocument::where('document_type', 'general_journal')
            ->where('related_document_id', $record->id)
            ->first();

        if (!$journal) {
            $journal = new \App\Domain\Support\Models\OperationDocument();
            $journal->document_type = 'general_journal';
            $journal->related_document_id = $record->id;
        }

        $transactionLabels = [
            'expense_entry'    => 'Pencatatan Beban',
            'payroll_entry'    => 'Penggajian Karyawan',
            'cash_payment'     => 'Pembayaran Kas',
            'cash_receipt'     => 'Penerimaan Kas',
            'bank_transfer'    => 'Transfer Bank',
            'sales_invoice'    => 'Faktur Penjualan',
            'purchase_invoice' => 'Faktur Pembelian',
            'sales_receipt'    => 'Kuitansi Penjualan',
            'purchase_payment' => 'Bayar Pembelian',
            'sales_return'     => 'Retur Penjualan',
            'purchase_return'  => 'Retur Pembelian',
            'sales_deposit'    => 'Uang Muka Penjualan',
            'purchase_deposit' => 'Uang Muka Pembelian',
        ];

        $transactionValues = [
            'expense_entry'    => 'expense-entry',
            'payroll_entry'    => 'payroll-entry',
            'cash_payment'     => 'cash-payment',
            'cash_receipt'     => 'cash-receipt',
            'bank_transfer'    => 'bank-transfer',
            'sales_invoice'    => 'sales-invoice',
            'purchase_invoice' => 'purchase-invoice',
            'sales_receipt'    => 'sales-receipt',
            'purchase_payment' => 'purchase-payment',
            'sales_return'     => 'sales-return',
            'purchase_return'  => 'purchase-return',
            'sales_deposit'    => 'sales-deposit',
            'purchase_deposit' => 'purchase-deposit',
        ];

        $cleanNotes = trim((string) $record->notes);
        $cleanNotes = preg_replace('/^Posting otomatis dari\s*/i', '', $cleanNotes);
        if ($cleanNotes === '') {
            $label = $transactionLabels[$record->document_type] ?? 'Transaksi';
            $cleanNotes = $label . ' ' . $record->document_number;
        }

        $journal->branch_id       = $record->branch_id;
        if (!$journal->document_number) {
            $journal->document_number = $this->generateNextSequentialNumber('general-journals', $record->entry_date);
        }
        $journal->entry_date      = $record->entry_date;
        $journal->status          = 'Posted';
        $journal->notes           = $cleanNotes;
        $journal->total_amount    = $record->total_amount;

        $meta = is_array($journal->metadata) ? $journal->metadata : (json_decode($journal->metadata ?? '[]', true) ?: []);
        $meta['transaction_number'] = $record->document_number;
        $meta['transaction_type_label'] = $transactionLabels[$record->document_type] ?? 'Jurnal Umum';
        $meta['transaction_type_value'] = $transactionValues[$record->document_type] ?? 'general-journal';
        $journal->metadata = $meta;

        $journal->save();

        $lines      = [];
        $sortOrder  = 0;
        $docType    = $record->document_type;
        $recordLines = $record->lines ?? collect();

        if ($docType === 'expense_entry' || $docType === 'payroll_entry') {
            $defaultDebitAcc = ($docType === 'payroll_entry')
                ? (DB::table('accounts')->where('code', '611.001-01')->value('id') ?? DB::table('accounts')->where('code', '610101')->value('id') ?? DB::table('accounts')->where('code', 'like', '611%')->value('id'))
                : null;
            foreach ($recordLines as $line) {
                $lineAcc = $line->account_id ?: $defaultDebitAcc;
                if ($lineAcc && $line->total_amount > 0) {
                    $lines[] = ['account_id' => $lineAcc, 'description' => $line->description ?? ($docType === 'payroll_entry' ? 'Beban Gaji Karyawan' : 'Beban Operasional'), 'debit_amount' => $line->total_amount, 'credit_amount' => 0.00, 'total_amount' => $line->total_amount, 'sort_order' => $sortOrder++];
                }
            }
            $creditAcc = $record->primary_account_id
                ?? ($docType === 'payroll_entry' ? (DB::table('accounts')->where('code', '214.100-01')->value('id') ?? DB::table('accounts')->where('code', '210201')->value('id') ?? DB::table('accounts')->where('code', 'like', '214%')->value('id')) : null);
            if ($creditAcc && $record->total_amount > 0) {
                $lines[] = ['account_id' => $creditAcc, 'description' => 'Utang / Kewajiban', 'debit_amount' => 0.00, 'credit_amount' => $record->total_amount, 'total_amount' => $record->total_amount, 'sort_order' => $sortOrder++];
            }
        } elseif ($docType === 'cash_payment') {
            foreach ($recordLines as $line) {
                if ($line->account_id && $line->total_amount > 0) {
                    $lines[] = ['account_id' => $line->account_id, 'description' => $line->description ?? 'Pembayaran', 'debit_amount' => $line->total_amount, 'credit_amount' => 0.00, 'total_amount' => $line->total_amount, 'sort_order' => $sortOrder++];
                }
            }
            if ($record->primary_account_id) {
                $lines[] = ['account_id' => $record->primary_account_id, 'description' => 'Kas / Bank', 'debit_amount' => 0.00, 'credit_amount' => $record->total_amount, 'total_amount' => $record->total_amount, 'sort_order' => $sortOrder++];
            }
        } elseif ($docType === 'cash_receipt') {
            if ($record->primary_account_id) {
                $lines[] = ['account_id' => $record->primary_account_id, 'description' => 'Kas / Bank', 'debit_amount' => $record->total_amount, 'credit_amount' => 0.00, 'total_amount' => $record->total_amount, 'sort_order' => $sortOrder++];
            }
            foreach ($recordLines as $line) {
                if ($line->account_id && $line->total_amount > 0) {
                    $lines[] = ['account_id' => $line->account_id, 'description' => $line->description ?? 'Penerimaan', 'debit_amount' => 0.00, 'credit_amount' => $line->total_amount, 'total_amount' => $line->total_amount, 'sort_order' => $sortOrder++];
                }
            }
        } elseif ($docType === 'bank_transfer') {
            $transferFeeTotal = 0.0;
            foreach ($recordLines as $line) {
                if (($line->attributes['kind'] ?? '') === 'fee' && $line->account_id && $line->total_amount > 0) {
                    $feeAmt = (float) $line->total_amount;
                    $transferFeeTotal += $feeAmt;
                    $lines[] = [
                        'account_id' => $line->account_id,
                        'description' => $line->description ?? 'Biaya Transfer',
                        'debit_amount' => $feeAmt,
                        'credit_amount' => 0.00,
                        'total_amount' => $feeAmt,
                        'sort_order' => $sortOrder++
                    ];
                }
            }
            if ($record->secondary_account_id) {
                $lines[] = ['account_id' => $record->secondary_account_id, 'description' => 'Kas/Bank Penerima', 'debit_amount' => $record->total_amount, 'credit_amount' => 0.00, 'total_amount' => $record->total_amount, 'sort_order' => $sortOrder++];
            }
            if ($record->primary_account_id) {
                $totalSenderCredit = $record->total_amount + $transferFeeTotal;
                $lines[] = ['account_id' => $record->primary_account_id, 'description' => 'Kas/Bank Pengirim', 'debit_amount' => 0.00, 'credit_amount' => $totalSenderCredit, 'total_amount' => $totalSenderCredit, 'sort_order' => $sortOrder++];
            }
        } elseif ($docType === 'sales_invoice') {
            $piutangAcc = $record->primary_account_id
                ?? DB::table('accounts')->where('code', '112.101-00')->value('id')
                ?? DB::table('accounts')->where('code', '110201')->value('id')
                ?? DB::table('accounts')->where('code', 'like', '112%')->value('id');
            if ($piutangAcc && $record->total_amount > 0) {
                $lines[] = ['account_id' => $piutangAcc, 'description' => 'Piutang Penjualan', 'debit_amount' => $record->total_amount, 'credit_amount' => 0.00, 'total_amount' => $record->total_amount, 'sort_order' => $sortOrder++];
            }
            foreach ($recordLines as $line) {
                if ($line->total_amount > 0) {
                    $accId = optional($line->product)->sales_account_id
                        ?? optional(optional($line->product)->category)->sales_account_id
                        ?? DB::table('accounts')->where('code', 'like', '41%')->value('id');
                    if ($accId) {
                        $lines[] = ['account_id' => $accId, 'description' => 'Pendapatan - ' . (optional($line->product)->name ?? $line->description ?? 'Barang'), 'debit_amount' => 0.00, 'credit_amount' => $line->total_amount, 'total_amount' => $line->total_amount, 'sort_order' => $sortOrder++];
                    }
                }
            }
        } elseif ($docType === 'purchase_invoice') {
            $hutangAcc = $record->primary_account_id
                ?? DB::table('accounts')->where('code', '211.101-00')->value('id')
                ?? DB::table('accounts')->where('code', '210101')->value('id')
                ?? DB::table('accounts')->where('code', 'like', '211%')->value('id');
            if ($hutangAcc && $record->total_amount > 0) {
                $lines[] = ['account_id' => $hutangAcc, 'description' => 'Hutang Usaha', 'debit_amount' => 0.00, 'credit_amount' => $record->total_amount, 'total_amount' => $record->total_amount, 'sort_order' => $sortOrder++];
            }
            foreach ($recordLines as $line) {
                if ($line->total_amount > 0) {
                    $accId = optional($line->product)->inventory_account_id
                        ?? optional(optional($line->product)->category)->inventory_account_id
                        ?? DB::table('accounts')->where('code', '115.000-00')->value('id')
                        ?? DB::table('accounts')->where('code', 'like', '115%')->value('id')
                        ?? DB::table('accounts')->where('code', 'like', '11%')->value('id');
                    if ($accId) {
                        $lines[] = ['account_id' => $accId, 'description' => 'Persediaan - ' . (optional($line->product)->name ?? $line->description ?? 'Barang'), 'debit_amount' => $line->total_amount, 'credit_amount' => 0.00, 'total_amount' => $line->total_amount, 'sort_order' => $sortOrder++];
                    }
                }
            }
        } elseif ($docType === 'sales_deposit') {
            $totalAmount = (float) $record->total_amount;
            $taxAmount = (float) ($record->tax_total ?? 0);
            $netAmount = round($totalAmount - $taxAmount, 2);

            $meta = is_array($record->metadata) ? $record->metadata : (json_decode($record->metadata ?? '[]', true) ?: []);
            $pphAmount = (float) ($meta['pph_amount'] ?? 0);
            $pphTaxId = $meta['pph_tax_id'] ?? null;
            $pphName = !empty($meta['pph_name']) ? $meta['pph_name'] : 'PPh 23';

            $kasBankAcc = $record->primary_account_id
                ?? DB::table('accounts')->where('code', '111.101-02')->value('id')
                ?? DB::table('accounts')->where('code', '111.101-01')->value('id')
                ?? DB::table('accounts')->where('account_type', 'Cash/Bank')->value('id');

            $umJualAcc = DB::table('accounts')->where('code', '212.101-00')->value('id')
                ?? DB::table('accounts')->where('code', 'like', '212%')->value('id');

            $ppnKeluaranAcc = ($record->tax_id ? DB::table('taxes')->where('id', $record->tax_id)->value('output_account_id') : null)
                ?? DB::table('accounts')->where('code', '215.000-01')->value('id')
                ?? DB::table('accounts')->where('code', 'like', '215%')->value('id');

            $pphPrepaidAcc = null;
            if ($pphAmount > 0) {
                $pphPrepaidAcc = ($pphTaxId ? DB::table('taxes')->where('id', $pphTaxId)->value('input_account_id') : null)
                    ?? DB::table('accounts')->where('code', '117.000-02')->value('id')
                    ?? DB::table('accounts')->where('code', 'like', '117%')->value('id');
            }

            $kasBankDebit = $pphAmount > 0 ? round($totalAmount - $pphAmount, 2) : $totalAmount;

            if ($kasBankAcc && $kasBankDebit > 0) {
                $lines[] = [
                    'account_id' => $kasBankAcc,
                    'description' => 'Penerimaan Kas/Bank - ' . $record->document_number,
                    'debit_amount' => $kasBankDebit,
                    'credit_amount' => 0.00,
                    'total_amount' => $kasBankDebit,
                    'sort_order' => $sortOrder++,
                ];
            }

            if ($pphAmount > 0 && $pphPrepaidAcc) {
                $lines[] = [
                    'account_id' => $pphPrepaidAcc,
                    'description' => $pphName . ' Dibayar Di Muka - ' . $record->document_number,
                    'debit_amount' => $pphAmount,
                    'credit_amount' => 0.00,
                    'total_amount' => $pphAmount,
                    'sort_order' => $sortOrder++,
                ];
            }

            if ($umJualAcc && ($taxAmount > 0 ? $netAmount > 0 : $totalAmount > 0)) {
                $creditAmt = $taxAmount > 0 ? $netAmount : $totalAmount;
                $lines[] = [
                    'account_id' => $umJualAcc,
                    'description' => 'Uang Muka Penjualan - ' . $record->document_number,
                    'debit_amount' => 0.00,
                    'credit_amount' => $creditAmt,
                    'total_amount' => $creditAmt,
                    'sort_order' => $sortOrder++,
                ];
            }

            if ($taxAmount > 0 && $ppnKeluaranAcc) {
                $lines[] = [
                    'account_id' => $ppnKeluaranAcc,
                    'description' => 'PPN Keluaran - ' . $record->document_number,
                    'debit_amount' => 0.00,
                    'credit_amount' => $taxAmount,
                    'total_amount' => $taxAmount,
                    'sort_order' => $sortOrder++,
                ];
            }
        } elseif ($docType === 'purchase_deposit') {
            $totalAmount = (float) $record->total_amount;
            $taxAmount = (float) ($record->tax_total ?? 0);
            $netAmount = round($totalAmount - $taxAmount, 2);

            $meta = is_array($record->metadata) ? $record->metadata : (json_decode($record->metadata ?? '[]', true) ?: []);
            $pphAmount = (float) ($meta['pph_amount'] ?? 0);
            $pphTaxId = $meta['pph_tax_id'] ?? null;
            $pphName = !empty($meta['pph_name']) ? $meta['pph_name'] : 'PPh 23';

            $kasBankAcc = $record->primary_account_id
                ?? DB::table('accounts')->where('code', '111.101-02')->value('id')
                ?? DB::table('accounts')->where('code', '111.101-01')->value('id')
                ?? DB::table('accounts')->where('account_type', 'Cash/Bank')->value('id');

            $umBeliAcc = DB::table('accounts')->where('code', '113.101-00')->value('id')
                ?? DB::table('accounts')->where('code', 'like', '113%')->value('id');

            $ppnMasukanAcc = ($record->tax_id ? DB::table('taxes')->where('id', $record->tax_id)->value('input_account_id') : null)
                ?? DB::table('accounts')->where('code', '117.000-01')->value('id')
                ?? DB::table('accounts')->where('code', 'like', '117%')->value('id');

            $pphHutangAcc = null;
            if ($pphAmount > 0) {
                $pphHutangAcc = ($pphTaxId ? DB::table('taxes')->where('id', $pphTaxId)->value('output_account_id') : null)
                    ?? DB::table('accounts')->where('code', '215.000-03')->value('id')
                    ?? DB::table('accounts')->where('code', 'like', '215%')->value('id');
            }

            if ($umBeliAcc && ($taxAmount > 0 ? $netAmount > 0 : $totalAmount > 0)) {
                $debitAmt = $taxAmount > 0 ? $netAmount : $totalAmount;
                $lines[] = [
                    'account_id' => $umBeliAcc,
                    'description' => 'Uang Muka Pembelian - ' . $record->document_number,
                    'debit_amount' => $debitAmt,
                    'credit_amount' => 0.00,
                    'total_amount' => $debitAmt,
                    'sort_order' => $sortOrder++,
                ];
            }

            if ($taxAmount > 0 && $ppnMasukanAcc) {
                $lines[] = [
                    'account_id' => $ppnMasukanAcc,
                    'description' => 'PPN Masukan - ' . $record->document_number,
                    'debit_amount' => $taxAmount,
                    'credit_amount' => 0.00,
                    'total_amount' => $taxAmount,
                    'sort_order' => $sortOrder++,
                ];
            }

            if ($pphAmount > 0 && $pphHutangAcc) {
                $lines[] = [
                    'account_id' => $pphHutangAcc,
                    'description' => 'Hutang ' . $pphName . ' - ' . $record->document_number,
                    'debit_amount' => 0.00,
                    'credit_amount' => $pphAmount,
                    'total_amount' => $pphAmount,
                    'sort_order' => $sortOrder++,
                ];
            }

            $kasBankCredit = $pphAmount > 0 ? round($totalAmount - $pphAmount, 2) : $totalAmount;

            if ($kasBankAcc && $kasBankCredit > 0) {
                $lines[] = [
                    'account_id' => $kasBankAcc,
                    'description' => 'Pengeluaran Kas/Bank - ' . $record->document_number,
                    'debit_amount' => 0.00,
                    'credit_amount' => $kasBankCredit,
                    'total_amount' => $kasBankCredit,
                    'sort_order' => $sortOrder++,
                ];
            }
        }

        $journal->lines()->delete();
        foreach ($lines as $line) {
            $journal->lines()->create($line);
        }
    }

    /**
     * Atomically creates a SalesReceipt when a new sales invoice arrives with paid_amount > 0.
     * Skips invoices already covered by advance payments or existing receipts (idempotent).
     */
    protected function autoCreateSalesReceiptForPaidInvoice(\App\Domain\Support\Models\OperationDocument $invoice): void
    {
        $meta = is_array($invoice->metadata) ? $invoice->metadata : [];
        // Restrict auto-receipt strictly to paid mobile POS checkouts (never credit/tempo or web flows).
        $method = strtolower(trim((string) ($invoice->payment_method ?? '')));
        if (($meta['source'] ?? null) !== 'mobile_pos' || in_array($method, ['credit', 'tempo'], true)) {
            return;
        }

        $totalAmount = round((float) ($invoice->total_amount ?? 0), 2);
        $rawPaid = round((float) ($invoice->paid_amount ?? 0), 2);
        if ($totalAmount <= 0 || $rawPaid <= 0 || blank($invoice->document_number)) {
            return;
        }

        $advanceTotal = 0.0;
        if (!empty($meta['advance_payments']) && is_array($meta['advance_payments'])) {
            foreach ($meta['advance_payments'] as $adv) {
                $amt = $adv['amount'] ?? 0;
                if (is_string($amt)) {
                    $amt = (float) preg_replace('/[^\d.]/', '', $amt);
                }
                $advanceTotal += (float) $amt;
            }
        }

        $receiptAmount = round(min($rawPaid, $totalAmount) - $advanceTotal, 2);
        if ($receiptAmount <= 0) {
            return;
        }

        $alreadyExists = DB::table('operation_documents')
            ->where('document_type', 'sales_receipt')
            ->whereNotIn('status', ['Void', 'Cancelled', 'void', 'cancelled'])
            ->where(function ($q) use ($invoice) {
                $q->where('related_document_id', $invoice->id)
                    ->orWhere('reference_number', $invoice->document_number)
                    ->orWhereExists(function ($sub) use ($invoice) {
                        $sub->select(DB::raw(1))
                            ->from('operation_document_lines')
                            ->whereColumn('operation_document_lines.operation_document_id', 'operation_documents.id')
                            ->where('operation_document_lines.reference_code', $invoice->document_number);
                    });
            })
            ->exists();

        if ($alreadyExists) {
            return;
        }

        $entryDate = $invoice->entry_date
            ? \Carbon\Carbon::parse($invoice->entry_date)->toDateString()
            : now()->toDateString();
        $receiptNumber = $this->generateNextSequentialNumber('sales-receipts', $entryDate);
        $paidTotal = round(min($totalAmount, $receiptAmount + $advanceTotal), 2);
        $outstanding = max(0.0, round($totalAmount - $paidTotal, 2));
        $status = $outstanding <= 0.01 ? 'Lunas' : 'Belum Lunas';

        $receipt = \App\Domain\Sales\Models\SalesReceipt::create([
            'document_type' => 'sales_receipt',
            'branch_id' => $invoice->branch_id,
            'warehouse_id' => $invoice->warehouse_id,
            'customer_id' => $invoice->customer_id,
            'currency_id' => $invoice->currency_id,
            'primary_account_id' => $invoice->primary_account_id,
            'related_document_id' => $invoice->id,
            'responsible_user_id' => $invoice->responsible_user_id,
            'document_number' => $receiptNumber,
            'reference_number' => $invoice->document_number,
            'status' => 'Lunas',
            'payment_method' => $invoice->payment_method ?: 'cash',
            'entry_date' => $entryDate,
            'subtotal' => $receiptAmount,
            'discount_total' => 0,
            'tax_total' => 0,
            'total_amount' => $receiptAmount,
            'paid_amount' => $receiptAmount,
            'outstanding_amount' => 0,
            'notes' => $invoice->notes,
            'metadata' => [
                'auto_from_invoice' => true,
                'bank_name' => $meta['bank_name'] ?? null,
                'change_amount' => max(0.0, round($rawPaid - $totalAmount, 2)),
            ],
        ]);

        $receipt->lines()->create([
            'line_type' => 'payment',
            'customer_id' => $invoice->customer_id,
            'reference_code' => $invoice->document_number,
            'description' => 'Pembayaran Faktur ' . $invoice->document_number,
            'quantity' => 1,
            'unit_price' => $receiptAmount,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'total_amount' => $receiptAmount,
            'line_date' => $entryDate,
            'sort_order' => 1,
        ]);

        $invoice->update([
            'paid_amount' => $paidTotal,
            'outstanding_amount' => $outstanding,
            'status' => $status,
        ]);
    }

    /**
     * Reconcile payment statuses of source documents.
     */
    protected function reconcilePayments(BackendResourceBlueprint $blueprint, Model $record, ?array $oldDocs = null): void
    {
        if (!in_array($blueprint->key, ['sales-receipts', 'purchase-payments', 'sales-returns', 'purchase-returns'], true)) {
            return;
        }

        $currentDocs = DB::table('operation_document_lines')
            ->where('operation_document_id', $record->id)
            ->pluck('reference_code')
            ->filter()
            ->unique()
            ->toArray();

        $allDocs = array_unique(array_merge($currentDocs, $oldDocs ?? []));
        if (empty($allDocs)) {
            return;
        }

        foreach ($allDocs as $docNum) {
            $sourceDoc = \App\Domain\Support\Models\OperationDocument::where('document_number', $docNum)->first();
            if (!$sourceDoc) {
                continue;
            }

            $totalPaid = (float) DB::table('operation_document_lines')
                ->join('operation_documents', 'operation_document_lines.operation_document_id', '=', 'operation_documents.id')
                ->where('operation_document_lines.reference_code', $docNum)
                ->whereIn('operation_documents.document_type', ['sales_receipt', 'purchase_payment', 'sales_return', 'purchase_return'])
                ->whereNotIn('operation_documents.status', ['Void', 'Cancelled', 'void', 'cancelled'])
                ->sum('operation_document_lines.total_amount');

            $advanceTotal = 0.0;
            if ($sourceDoc->metadata && isset($sourceDoc->metadata['advance_payments']) && is_array($sourceDoc->metadata['advance_payments'])) {
                foreach ($sourceDoc->metadata['advance_payments'] as $adv) {
                    $amt = $adv['amount'] ?? 0;
                    if (is_string($amt)) {
                        $amt = (float) preg_replace('/[^\d]/', '', $amt);
                    }
                    $advanceTotal += (float) $amt;
                }
            }

            $totalPaidCombined = $totalPaid + $advanceTotal;
            $totalAmount = (float) $sourceDoc->total_amount;
            $outstanding = max(0.00, $totalAmount - $totalPaidCombined);
            $outstanding = round($outstanding, 2);

            $status = $outstanding <= 0.01 ? 'Lunas' : 'Belum Lunas';

            $sourceDoc->update([
                'paid_amount' => $totalPaidCombined,
                'outstanding_amount' => $outstanding,
                'status' => $status,
            ]);
        }
    }

    /**
     * Reconcile outstanding amount of used sales deposits.
     */
    protected function reconcileSalesDeposits(Model $record, ?array $oldDepositIds = null): void
    {
        $currentIds = [];
        if ($record->metadata && isset($record->metadata['advance_payments'])) {
            foreach ($record->metadata['advance_payments'] as $adv) {
                if (isset($adv['__depositId'])) {
                    $currentIds[] = (int) $adv['__depositId'];
                }
            }
        }
        
        $allIds = array_unique(array_merge($currentIds, $oldDepositIds ?? []));
        if (empty($allIds)) {
            return;
        }

        foreach ($allIds as $depositId) {
            $deposit = \App\Domain\Support\Models\OperationDocument::find($depositId);
            if (!$deposit) {
                continue;
            }

            $totalAllocated = 0.0;
            
          // Search all operation_documents of type 'sales_invoice' that are active

            $invoices = \App\Domain\Support\Models\OperationDocument::where('document_type', 'sales_invoice')
                ->where(function ($q) {
                    $q->whereNull('status')
                      ->orWhereNotIn('status', ['Void', 'Cancelled']);
                })
                ->get();

            foreach ($invoices as $invoice) {
                if ($invoice->metadata && isset($invoice->metadata['advance_payments'])) {
                    foreach ($invoice->metadata['advance_payments'] as $adv) {
                        if (isset($adv['__depositId']) && (int) $adv['__depositId'] === (int) $depositId) {
                            $amt = $adv['amount'] ?? 0;
                            if (is_string($amt)) {
                                $amt = (float) preg_replace('/[^\d]/', '', $amt);
                            }
                            $totalAllocated += (float) $amt;
                        }
                    }
                }
            }

            $totalAmount = (float) $deposit->total_amount;
            $outstanding = max(0.00, $totalAmount - $totalAllocated);
            $outstanding = round($outstanding, 2);

            $deposit->update([
                'paid_amount' => $totalAllocated,
                'outstanding_amount' => $outstanding,
            ]);
        }
    }

    /**
     * Reconcile payment status and outstanding amount for payroll entries and expense entries.
     */
    protected function reconcileExpenseOrPayrollPayment(?int $relatedDocumentId): void
    {
        if (!$relatedDocumentId) {
            return;
        }

        $relatedDoc = \App\Domain\Support\Models\OperationDocument::find($relatedDocumentId);
        if (!$relatedDoc || !in_array($relatedDoc->document_type, ['expense_entry', 'payroll_entry'], true)) {
            return;
        }

        $totalPaid = (float) \App\Domain\Support\Models\OperationDocument::query()
            ->where('document_type', 'cash_payment')
            ->where('related_document_id', $relatedDocumentId)
            ->whereNotIn('status', ['Void', 'Cancelled', 'void', 'cancelled'])
            ->sum('total_amount');

        $docTotal = (float) $relatedDoc->total_amount;
        $outstanding = max(0.00, round($docTotal - $totalPaid, 2));

        if ($totalPaid <= 0.00) {
            $status = 'Sedang diproses';
        } elseif ($outstanding <= 0.01) {
            $status = 'Terbayar';
        } else {
            $status = 'Sebagian dibayar';
        }

        $relatedDoc->update([
            'paid_amount' => $totalPaid,
            'outstanding_amount' => $outstanding,
            'status' => $status,
        ]);
    }

    protected function notifyResourceChanged(string $resourceKey, string $action, mixed $recordId): void
    {
        try {
            $timestamp = (int) (microtime(true) * 1000);
            \Illuminate\Support\Facades\Cache::put('last_resource_change', [
                'resource' => $resourceKey,
                'action' => $action,
                'record_id' => $recordId,
                'timestamp' => $timestamp,
            ], 60);

            event(new \App\Events\ResourceUpdatedEvent($resourceKey, $action, $recordId));
        } catch (\Throwable $e) {
          // Silently swallow broadcast errors

        }
    }

    protected function syncChildAccountCodes(\App\Domain\Finance\Models\Account $account): void
    {
        $children = \App\Domain\Finance\Models\Account::where('parent_id', $account->id)->orderBy('id')->get();
        if ($children->isEmpty()) {
            return;
        }

        if (preg_match('/^(\d{3}\.\d{3})-00$/', $account->code, $matches)) {
            $prefix = $matches[1];
            $seq = 1;
            foreach ($children as $child) {
                do {
                    $suffix = str_pad($seq, 2, '0', STR_PAD_LEFT);
                    $newCode = "{$prefix}-{$suffix}";
                    $seq++;
                } while (\App\Domain\Finance\Models\Account::where('code', $newCode)->where('id', '!=', $child->id)->exists());

                if ($child->code !== $newCode) {
                    $child->code = $newCode;
                    $child->saveQuietly();
                    $this->syncChildAccountCodes($child);
                }
            }
        } elseif (preg_match('/^(\d{3})\.000-00$/', $account->code, $matches)) {
            $prefix = $matches[1];
            $sub = 101;
            foreach ($children as $child) {
                do {
                    $subNum = str_pad($sub, 3, '0', STR_PAD_LEFT);
                    $newCode = "{$prefix}.{$subNum}-00";
                    $sub++;
                } while (\App\Domain\Finance\Models\Account::where('code', $newCode)->where('id', '!=', $child->id)->exists());

                if ($child->code !== $newCode) {
                    $child->code = $newCode;
                    $child->saveQuietly();
                    $this->syncChildAccountCodes($child);
                }
            }
        } else {
            $parentClean = (string) preg_replace('/[^0-9]/', '', $account->code);
            $index = 1;
            foreach ($children as $child) {
                do {
                    $suffix = str_pad($index, 2, '0', STR_PAD_LEFT);
                    $newCode = $parentClean . $suffix;
                    $index++;
                } while (\App\Domain\Finance\Models\Account::where('code', $newCode)->where('id', '!=', $child->id)->exists());

                if ($child->code !== $newCode) {
                    $child->code = $newCode;
                    $child->saveQuietly();
                    $this->syncChildAccountCodes($child);
                }
            }
        }
    }
}

