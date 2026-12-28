<?php

use App\Http\Controllers\Api\BackendResourceController;
use Illuminate\Support\Facades\Route;

$banksHandler = static function (): \Illuminate\Http\JsonResponse {
    $cacheKey = 'indonesian_banks_list';
    $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
    if (is_array($cached) && !empty($cached)) {
        return response()->json($cached);
    }

    $defaultBanks = [
        ['name' => 'Bank Central Asia (BCA)', 'code' => '014'],
        ['name' => 'Bank Mandiri', 'code' => '008'],
        ['name' => 'Bank Rakyat Indonesia (BRI)', 'code' => '002'],
        ['name' => 'Bank Negara Indonesia (BNI)', 'code' => '009'],
        ['name' => 'Bank Syariah Indonesia (BSI)', 'code' => '451'],
        ['name' => 'Bank Tabungan Negara (BTN)', 'code' => '200'],
        ['name' => 'Bank CIMB Niaga', 'code' => '022'],
        ['name' => 'Bank Danamon', 'code' => '011'],
        ['name' => 'Bank Permata', 'code' => '013'],
        ['name' => 'Bank Maybank Indonesia', 'code' => '016'],
        ['name' => 'Bank Mega', 'code' => '426'],
        ['name' => 'Bank OCBC NISP', 'code' => '028'],
        ['name' => 'Bank Panin', 'code' => '019'],
        ['name' => 'Bank BTPN', 'code' => '213'],
        ['name' => 'Bank Jago', 'code' => '542'],
        ['name' => 'Bank Neo Commerce', 'code' => '490'],
        ['name' => 'Bank Seabank Indonesia', 'code' => '535'],
    ];

    try {
        $response = \Illuminate\Support\Facades\Http::timeout(1.5)
            ->get('https://raw.githubusercontent.com/riod94/list-bank-indonesia/master/bank.json');

        if ($response->successful() && is_array($response->json())) {
            $remoteBanks = array_map(static fn (array $item): array => [
                'name' => $item['name'] ?? '',
                'code' => $item['code'] ?? '',
            ], $response->json());

            if (!empty($remoteBanks)) {
                \Illuminate\Support\Facades\Cache::put($cacheKey, $remoteBanks, now()->addDays(7));
                return response()->json($remoteBanks);
            }
        }
    } catch (\Throwable $e) {
        // Ignore external network errors so UI never blocks.
    }

    \Illuminate\Support\Facades\Cache::put($cacheKey, $defaultBanks, now()->addDays(1));
    return response()->json($defaultBanks);
};

Route::prefix('backend')->middleware(['web', 'auth', 'throttle:api', \App\Http\Middleware\EnsureUserHasStoreAccess::class])->group(function () use ($banksHandler): void {
    Route::post('/attachments/upload', [\App\Http\Controllers\Api\AttachmentUploadController::class, 'upload'])->middleware('throttle:30,1');
    Route::post('/currencies/sync', [BackendResourceController::class, 'syncCurrencies']);
    Route::get('/system/data-maintenance/status', [\App\Http\Controllers\Api\DataMaintenanceController::class, 'status']);
    Route::post('/system/data-maintenance/purge', [\App\Http\Controllers\Api\DataMaintenanceController::class, 'purgeDemoData']);
    Route::post('/system/data-maintenance/reset-transactions', [\App\Http\Controllers\Api\DataMaintenanceController::class, 'resetTransactionsOnly']);
    Route::post('/system/data-maintenance/reseed', [\App\Http\Controllers\Api\DataMaintenanceController::class, 'reseedDemoData']);
    Route::get('/banks', $banksHandler);
    Route::get('/live-updates', [BackendResourceController::class, 'liveUpdates']);
    Route::get('/resources', [BackendResourceController::class, 'resources']);
    Route::get('/employees/last-payroll-lines', function (\Illuminate\Http\Request $request) {
        $blueprint = \App\Support\Backend\BackendResourceRegistry::find('payroll-entries');
        if ($blueprint) {
            app(\App\Support\Backend\BackendResourceAccessService::class)->authorize($request->user(), $blueprint, 'view');
        }

        $user = $request->user();
        $excludeDocId = $request->query('exclude_document_id');

        $query = \App\Domain\Support\Models\OperationDocumentLine::query()
            ->whereHas('document', function ($query) use ($user, $excludeDocId) {
                $query->where('document_type', 'payroll_entry')
                    ->whereNotIn('status', ['Void', 'Cancelled', 'void', 'cancelled']);

                if ($excludeDocId) {
                    $query->where('id', '!=', (int) $excludeDocId);
                }

                if ($user && ! $user->isPrivileged() && ! $user->hasAnyRoleCodes(['super_admin', 'owner', 'admin'])) {
                    if ($user->branches()->exists()) {
                        $query->whereIn('branch_id', $user->branches->pluck('id')->all());
                    }
                }
            })
            ->latest('id');

        $lines = $query->get();

        $map = [];
        foreach ($lines as $line) {
            $attr = (array) ($line->attributes ?? []);
            $empId = $attr['employee_id'] ?? $attr['employeeId'] ?? null;
            $empCode = (string) ($attr['employee_code'] ?? $attr['employeeCode'] ?? '');
            $empName = (string) ($attr['employee_name'] ?? $attr['employeeName'] ?? $line->description ?? '');

            if (! $empId && empty($empCode) && empty($empName)) {
                continue;
            }

            if (empty($attr['basicSalary']) && (float) $line->unit_price > 0) {
                $attr['basicSalary'] = (float) $line->unit_price;
            }

            $entry = [
                'employee_id' => $empId,
                'gross_income' => (float) $line->unit_price,
                'tax_amount' => (float) $line->tax_amount,
                'total_amount' => (float) $line->total_amount,
                'attributes' => $attr,
            ];

            if ($empId && ! isset($map[(string) $empId])) {
                $map[(string) $empId] = $entry;
            }
            if (! empty($empCode) && ! isset($map['code:'.$empCode])) {
                $map['code:'.$empCode] = $entry;
            }
            if (! empty($empName) && ! isset($map['name:'.$empName])) {
                $map['name:'.$empName] = $entry;
            }
        }

        return response()->json([
            'data' => $map,
        ]);
    });
    Route::get('/employees/{employee}/last-payroll-line', function (\Illuminate\Http\Request $request, $employeeId) {
        $blueprint = \App\Support\Backend\BackendResourceRegistry::find('payroll-entries');
        if ($blueprint) {
            app(\App\Support\Backend\BackendResourceAccessService::class)->authorize($request->user(), $blueprint, 'view');
        }

        $user = $request->user();
        $line = \App\Domain\Support\Models\OperationDocumentLine::query()
            ->whereHas('document', function ($query) use ($user) {
                $query->where('document_type', 'payroll_entry')
                    ->whereNotIn('status', ['Void', 'Cancelled', 'void', 'cancelled']);

                if ($user && ! $user->isPrivileged() && ! $user->hasAnyRoleCodes(['super_admin', 'owner', 'admin'])) {
                    if ($user->branches()->exists()) {
                        $query->whereIn('branch_id', $user->branches->pluck('id')->all());
                    }
                }
            })
            ->where(function ($q) use ($employeeId) {
                $q->where('attributes->employee_id', $employeeId)
                  ->orWhere('attributes->employee_id', (int) $employeeId)
                  ->orWhere('attributes->employee_id', (string) $employeeId)
                  ->orWhere('attributes->employeeId', $employeeId)
                  ->orWhere('attributes->employeeId', (int) $employeeId)
                  ->orWhere('attributes->employeeId', (string) $employeeId);
            })
            ->latest('id')
            ->first();

        if (!$line) {
            return response()->json(['data' => null]);
        }

        $attributes = (array) ($line->attributes ?? []);
        if (empty($attributes['basicSalary']) && (float) $line->unit_price > 0) {
            $attributes['basicSalary'] = (float) $line->unit_price;
        }

        return response()->json([
            'data' => [
                'gross_income' => (float) $line->unit_price,
                'tax_amount' => (float) $line->tax_amount,
                'total_amount' => (float) $line->total_amount,
                'attributes' => $attributes,
            ]
        ]);
    });
    Route::post('/bank-reconciliations/reconcile', [BackendResourceController::class, 'reconcileDocuments']);
    Route::post('/bank-statements/import-file', [\App\Http\Controllers\Api\BankStatementController::class, 'importFile']);
    Route::post('/{resource}/import', [BackendResourceController::class, 'import']);
    Route::get('/{resource}', [BackendResourceController::class, 'index']);
    Route::post('/{resource}', [BackendResourceController::class, 'store']);
    Route::get('/{resource}/{record}', [BackendResourceController::class, 'show'])->whereNumber('record');
    Route::match(['put', 'patch'], '/{resource}/{record}', [BackendResourceController::class, 'update'])->whereNumber('record');
    Route::delete('/{resource}/{record}', [BackendResourceController::class, 'destroy'])->whereNumber('record');
});

/*
|--------------------------------------------------------------------------
| Mobile API V1 Routes (Stateless Bearer Token Authentication)
|--------------------------------------------------------------------------
*/
Route::prefix('v1')->group(function () use ($banksHandler): void {
    Route::post('/auth/login', [\App\Http\Controllers\Api\V1\MobileAuthController::class, 'login'])->middleware('throttle:5,1');
    Route::post('/auth/google', [\App\Http\Controllers\Api\V1\MobileAuthController::class, 'google'])->middleware('throttle:10,1');

    Route::middleware(['auth:sanctum', 'throttle:api', \App\Http\Middleware\EnsureUserHasStoreAccess::class])->group(function () use ($banksHandler): void {
        Route::get('/auth/me', [\App\Http\Controllers\Api\V1\MobileAuthController::class, 'me']);
        Route::patch('/auth/avatar', [\App\Http\Controllers\Api\V1\MobileAuthController::class, 'updateAvatar']);
        Route::post('/auth/fcm-token', [\App\Http\Controllers\Api\V1\MobileAuthController::class, 'updateFcmToken']);
        Route::post('/auth/logout', [\App\Http\Controllers\Api\V1\MobileAuthController::class, 'logout']);

        Route::post('/attachments/upload', [\App\Http\Controllers\Api\AttachmentUploadController::class, 'upload'])->middleware('throttle:30,1');
        Route::get('/banks', $banksHandler);
        Route::get('/cashier-shifts', [\App\Http\Controllers\Api\V1\CashierShiftController::class, 'index']);
        Route::post('/cashier-shifts', [\App\Http\Controllers\Api\V1\CashierShiftController::class, 'upsert']);
        Route::post('/cashier-shifts/{id}/inspect', [\App\Http\Controllers\Api\V1\CashierShiftController::class, 'inspect']);
        Route::get('/resources', [BackendResourceController::class, 'resources']);
        Route::get('/live-updates', [BackendResourceController::class, 'liveUpdates']);
        Route::get('/dashboard/summary', \App\Http\Controllers\Api\V1\DashboardSummaryController::class);
        Route::get('/products/{product}/movements', \App\Http\Controllers\Api\V1\ProductMovementsController::class)->whereNumber('product');
        Route::get('/cash-bank/mutations', \App\Http\Controllers\Api\V1\CashBankMutationsController::class);
        Route::get('/reports/profit-loss', \App\Http\Controllers\Api\V1\ProfitLossReportController::class);
        Route::get('/{resource}', [BackendResourceController::class, 'index']);
        Route::post('/{resource}', [BackendResourceController::class, 'store']);
        Route::get('/{resource}/{record}', [BackendResourceController::class, 'show'])->whereNumber('record');
        Route::match(['put', 'patch'], '/{resource}/{record}', [BackendResourceController::class, 'update'])->whereNumber('record');
        Route::delete('/{resource}/{record}', [BackendResourceController::class, 'destroy'])->whereNumber('record');
    });
});

