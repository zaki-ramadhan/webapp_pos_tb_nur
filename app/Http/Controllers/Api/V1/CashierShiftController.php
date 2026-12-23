<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Services\FcmNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class CashierShiftController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 100), 1), 200);
        $shifts = CashierShift::query()
            ->orderByDesc('opened_at')
            ->limit($perPage)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $shifts->map(fn (CashierShift $s) => $this->formatShift($s))->all(),
        ]);
    }

    public function upsert(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => ['required', 'string', 'max:64'],
            'cashier_id' => ['nullable', 'integer', 'min:0'],
            'cashier_name' => ['required', 'string', 'max:160'],
            'cashier_code' => ['nullable', 'string', 'max:60'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'branch_name' => ['nullable', 'string', 'max:160'],
            'warehouse_id' => ['nullable', 'integer', 'min:0'],
            'warehouse_name' => ['nullable', 'string', 'max:160'],
            'opened_at' => ['required', 'date'],
            'closed_at' => ['nullable', 'date'],
            'opening_cash' => ['nullable', 'numeric', 'min:0'],
            'closing_cash_actual' => ['nullable', 'numeric'],
            'total_cash_sales' => ['nullable', 'numeric'],
            'total_non_cash_sales' => ['nullable', 'numeric'],
            'total_cash_in' => ['nullable', 'numeric', 'min:0'],
            'total_cash_out' => ['nullable', 'numeric', 'min:0'],
            'status' => ['required', 'string', 'in:OPEN,CLOSED'],
            'closing_notes' => ['nullable', 'string'],
            'is_inspected' => ['sometimes', 'boolean'],
            'inspected_at' => ['nullable', 'date'],
            'inspected_by' => ['nullable', 'string', 'max:160'],
        ]);

        $previousStatus = CashierShift::query()
            ->where('id', $validated['id'])
            ->value('status');

        $shift = CashierShift::query()->updateOrCreate(
            ['id' => $validated['id']],
            [
                'cashier_id' => $validated['cashier_id'] ?? $request->user()->id,
                'cashier_name' => $validated['cashier_name'],
                'cashier_code' => $validated['cashier_code'] ?? null,
                'branch_id' => $validated['branch_id'] ?? 0,
                'branch_name' => $validated['branch_name'] ?? '',
                'warehouse_id' => $validated['warehouse_id'] ?? 0,
                'warehouse_name' => $validated['warehouse_name'] ?? '',
                'opened_at' => $validated['opened_at'],
                'closed_at' => $validated['closed_at'] ?? null,
                'opening_cash' => $validated['opening_cash'] ?? 0,
                'closing_cash_actual' => $validated['closing_cash_actual'] ?? null,
                'total_cash_sales' => $validated['total_cash_sales'] ?? 0,
                'total_non_cash_sales' => $validated['total_non_cash_sales'] ?? 0,
                'total_cash_in' => $validated['total_cash_in'] ?? 0,
                'total_cash_out' => $validated['total_cash_out'] ?? 0,
                'status' => $validated['status'],
                'closing_notes' => $validated['closing_notes'] ?? null,
                'is_inspected' => $validated['is_inspected'] ?? false,
                'inspected_at' => $validated['inspected_at'] ?? null,
                'inspected_by' => $validated['inspected_by'] ?? null,
            ],
        );

        $this->touchLiveUpdates('upsert', $shift->id);

        // Notify only on actual open/close transitions triggered by Mobile Kasir.
        if (! FcmNotificationService::isFromMobilePos($request)) {
            return response()->json([
                'success' => true,
                'data' => $this->formatShift($shift),
            ]);
        }

        $actorUserId = $request->user()?->id ? (int) $request->user()->id : null;
        $who = trim((string) $shift->cashier_name) !== '' ? $shift->cashier_name : 'Kasir';
        if ($previousStatus !== 'CLOSED' && $shift->status === 'CLOSED') {
            $actual = (float) ($shift->closing_cash_actual ?? 0);
            $expected = (float) $shift->opening_cash + (float) $shift->total_cash_sales + (float) $shift->total_cash_in - (float) $shift->total_cash_out;
            $variance = $actual - $expected;
            $varianceText = $variance == 0.0
                ? 'tanpa selisih'
                : 'dengan selisih '.($variance < 0 ? '-' : '').'Rp'.number_format(abs($variance), 0, ',', '.');
            $actualText = number_format($actual, 0, ',', '.');
            FcmNotificationService::sendToOwners(
                'Shift Telah Ditutup',
                static fn (string $subject): string => "{$subject} telah menutup shift. Laporan tunai Rp{$actualText} {$varianceText}.",
                $actorUserId,
                $who,
                ['type' => 'shift_closed', 'shift_id' => $shift->id],
            );
        } elseif ($previousStatus === null && $shift->status === 'OPEN') {
            $openingText = number_format((float) $shift->opening_cash, 0, ',', '.');
            FcmNotificationService::sendToOwners(
                'Shift Baru Dibuka',
                static fn (string $subject): string => "{$subject} telah membuka shift dengan modal awal Rp{$openingText}.",
                $actorUserId,
                $who,
                ['type' => 'shift_opened', 'shift_id' => $shift->id],
            );
        }

        return response()->json([
            'success' => true,
            'data' => $this->formatShift($shift),
        ]);
    }

    public function inspect(Request $request, string $id): JsonResponse
    {
        $shift = CashierShift::query()->findOrFail($id);
        $shift->update([
            'is_inspected' => true,
            'inspected_at' => now(),
            'inspected_by' => $request->user()->name,
        ]);

        $this->touchLiveUpdates('inspect', $shift->id);

        return response()->json([
            'success' => true,
            'data' => $this->formatShift($shift->fresh()),
        ]);
    }

    private function touchLiveUpdates(string $action, string $recordId): void
    {
        Cache::put('last_resource_change', [
            'resource' => 'cashier-shifts',
            'action' => $action,
            'record_id' => $recordId,
            'ts' => (int) (microtime(true) * 1000),
        ]);
    }

    private function formatShift(CashierShift $s): array
    {
        return [
            'id' => $s->id,
            'cashier_id' => (int) $s->cashier_id,
            'cashier_name' => $s->cashier_name,
            'cashier_code' => $s->cashier_code,
            'branch_id' => (int) $s->branch_id,
            'branch_name' => $s->branch_name,
            'warehouse_id' => (int) $s->warehouse_id,
            'warehouse_name' => $s->warehouse_name,
            'opened_at' => optional($s->opened_at)->toIso8601String(),
            'closed_at' => optional($s->closed_at)->toIso8601String(),
            'opening_cash' => (float) $s->opening_cash,
            'closing_cash_actual' => $s->closing_cash_actual !== null ? (float) $s->closing_cash_actual : null,
            'total_cash_sales' => (float) $s->total_cash_sales,
            'total_non_cash_sales' => (float) $s->total_non_cash_sales,
            'total_cash_in' => (float) $s->total_cash_in,
            'total_cash_out' => (float) $s->total_cash_out,
            'status' => $s->status,
            'closing_notes' => $s->closing_notes,
            'is_inspected' => (bool) $s->is_inspected,
            'inspected_at' => optional($s->inspected_at)->toIso8601String(),
            'inspected_by' => $s->inspected_by,
        ];
    }
}

