<?php

namespace App\Support\Backend\Services;

use App\Domain\Partner\Models\PartnerOpeningBalance;
use App\Domain\Support\Models\OperationDocument;
use App\Domain\Support\Models\OperationDocumentLine;
use App\Support\Backend\Definitions\FinanceBackendResources;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Syncs partner opening balance rows and their counterpart opening invoice documents atomically.
 */
class PartnerOpeningBalanceService
{
    public static function sync(Model $record, string $partnerType, array $payload): void
    {
        if (!array_key_exists('opening_balance_rows', $payload)) {
            return;
        }

        $rows = is_array($payload['opening_balance_rows']) ? $payload['opening_balance_rows'] : [];
        $isSupplier = $partnerType === 'supplier';
        $prefix = $isSupplier ? 'SAU' : 'SAP';
        $docType = $isSupplier ? 'purchase_invoice' : 'sales_invoice';
        $partnerFk = $isSupplier ? 'supplier_id' : 'customer_id';
        $equityAccount = FinanceBackendResources::getOrCreateEquitasSaldoAwalAccount();
        $branchId = $record->branches()->value('branches.id');

        DB::transaction(function () use (
            $record,
            $partnerType,
            $rows,
            $isSupplier,
            $prefix,
            $docType,
            $partnerFk,
            $equityAccount,
            $branchId
        ): void {
            $existingRows = PartnerOpeningBalance::where('partner_type', $partnerType)
                ->where('partner_id', $record->getKey())
                ->get()
                ->keyBy('reference_number');

            $keptRefs = [];

            foreach (array_values($rows) as $idx => $row) {
                $amount = (float) ($row['amount'] ?? 0);
                if ($amount <= 0) {
                    continue;
                }

                $rawDate = (string) ($row['entry_date'] ?? now()->toDateString());
                $ym = date('Ym', strtotime($rawDate) ?: time());
                $rawCurrency = trim((string) ($row['currency'] ?? 'IDR'));
                $currency = (strcasecmp($rawCurrency, 'Indonesian Rupiah') === 0 || $rawCurrency === '')
                    ? 'IDR'
                    : substr($rawCurrency, 0, 10);
                $ref = trim((string) ($row['reference_number'] ?? ''));
                if ($ref === '') {
                    $ref = sprintf('%s.%s.%04d', $prefix, $ym, $idx + 1);
                }
                $notes = isset($row['notes']) && trim((string) $row['notes']) !== ''
                    ? trim((string) $row['notes'])
                    : null;

                $keptRefs[] = $ref;

                $opening = PartnerOpeningBalance::updateOrCreate(
                    [
                        'partner_type' => $partnerType,
                        'partner_id' => $record->getKey(),
                        'reference_number' => $ref,
                    ],
                    [
                        'entry_date' => $rawDate,
                        'amount' => $amount,
                        'currency' => $currency,
                        'notes' => $notes,
                    ]
                );

                self::syncOpeningInvoice(
                    opening: $opening,
                    partnerId: (int) $record->getKey(),
                    partnerFk: $partnerFk,
                    docType: $docType,
                    isSupplier: $isSupplier,
                    equityAccountId: (int) $equityAccount->id,
                    equityAccountCode: (string) ($equityAccount->code ?? ''),
                    branchId: $branchId ? (int) $branchId : null,
                );
            }

            $removed = $existingRows->reject(
                fn (PartnerOpeningBalance $item) => in_array($item->reference_number, $keptRefs, true)
            );

            foreach ($removed as $old) {
                $doc = OperationDocument::where('document_type', $docType)
                    ->where($partnerFk, $record->getKey())
                    ->where('document_number', $old->reference_number)
                    ->first();

                if ($doc && (float) ($doc->paid_amount ?? 0) > 0) {
                    // Preserve opening invoices that already have recorded payments.
                    continue;
                }

                if ($doc) {
                    OperationDocumentLine::where('operation_document_id', $doc->id)->delete();
                    $doc->delete();
                }

                $old->delete();
            }
        });
    }

    private static function syncOpeningInvoice(
        PartnerOpeningBalance $opening,
        int $partnerId,
        string $partnerFk,
        string $docType,
        bool $isSupplier,
        int $equityAccountId,
        string $equityAccountCode,
        ?int $branchId,
    ): void {
        $amount = (float) $opening->amount;
        $label = $isSupplier ? 'Saldo Awal Utang' : 'Saldo Awal Piutang';

        $doc = OperationDocument::where('document_type', $docType)
            ->where($partnerFk, $partnerId)
            ->where('document_number', $opening->reference_number)
            ->first();

        $paid = $doc ? (float) ($doc->paid_amount ?? 0) : 0.0;
        $outstanding = max(0.0, $amount - $paid);
        $status = $outstanding <= 0.001 ? 'Lunas' : 'Belum Lunas';

        $docAttributes = [
            'document_type' => $docType,
            'branch_id' => $branchId,
            $partnerFk => $partnerId,
            'document_number' => $opening->reference_number,
            'reference_number' => $opening->reference_number,
            'status' => $status,
            'entry_date' => $opening->entry_date,
            'subtotal' => 0,
            'discount_total' => 0,
            'tax_total' => 0,
            'total_amount' => $amount,
            'paid_amount' => $paid,
            'outstanding_amount' => $outstanding,
            'notes' => $opening->notes ?? $label,
            'metadata' => [
                'is_opening_balance' => true,
                'opening_balance_id' => $opening->id,
                'source' => 'partner_opening_balance',
            ],
        ];

        if ($doc) {
            $doc->update($docAttributes);
        } else {
            $doc = OperationDocument::create($docAttributes);
        }

        OperationDocumentLine::updateOrCreate(
            [
                'operation_document_id' => $doc->id,
                'sort_order' => 0,
            ],
            [
                'line_type' => 'expense',
                'account_id' => $equityAccountId,
                'reference_code' => $equityAccountCode,
                $partnerFk => $partnerId,
                'description' => $opening->notes ? "$label - {$opening->notes}" : $label,
                'quantity' => 1,
                'unit_price' => $amount,
                'discount_amount' => 0,
                'tax_amount' => 0,
                'debit_amount' => $isSupplier ? $amount : 0,
                'credit_amount' => $isSupplier ? 0 : $amount,
                'total_amount' => $amount,
                'line_date' => $opening->entry_date,
                'attributes' => [
                    'is_opening_balance' => true,
                    'opening_balance_id' => $opening->id,
                ],
            ]
        );
    }
}

