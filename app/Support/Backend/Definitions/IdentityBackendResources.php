<?php

namespace App\Support\Backend\Definitions;

use App\Domain\Identity\Models\AccessGroup;
use App\Domain\Identity\Models\NumberingSequence;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\TransactionApprovalRule;
use App\Domain\Organization\Models\Employee;
use App\Models\User;
use App\Support\Backend\BackendRelationSync;
use App\Support\Backend\BackendResourceBlueprint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class IdentityBackendResources
{
    /**
     * @return array<string, BackendResourceBlueprint>
     */
    public static function definitions(): array
    {
        return [
            'roles' => new BackendResourceBlueprint(
                key: 'roles',
                label: 'Roles',
                searchColumns: ['code', 'name'],
                modelClass: Role::class,
                storeRules: [
                    'code' => ['required', 'string', 'max:50', 'unique:roles,code'],
                    'name' => ['required', 'string', 'max:120'],
                    'is_active' => ['sometimes', 'boolean'],
                ],
                updateRules: fn (Model $record) => [
                    'code' => ['required', 'string', 'max:50', Rule::unique('roles', 'code')->ignore($record)],
                    'name' => ['required', 'string', 'max:120'],
                    'is_active' => ['sometimes', 'boolean'],
                ],
            ),
            'access-groups' => new BackendResourceBlueprint(
                key: 'access-groups',
                label: 'Access Groups',
                searchColumns: ['code', 'name', 'description'],
                modelClass: AccessGroup::class,
                with: ['permissions', 'users'],
                storeRules: [
                    'code' => ['nullable', 'string', 'max:50', 'unique:access_groups,code'],
                    'name' => ['required', 'string', 'max:120'],
                    'description' => ['nullable', 'string'],
                    'is_active' => ['sometimes', 'boolean'],
                    'access_limit_type' => ['sometimes', 'string', 'in:follow-preference,limited-time'],
                    'access_limit_days' => ['nullable', 'required_if:access_limit_type,limited-time', 'string', 'in:Senin-Jumat,Senin-Sabtu,Setiap Hari'],
                    'access_limit_start_hour' => ['nullable', 'required_if:access_limit_type,limited-time', 'string', 'regex:/^[0-2][0-9]$/'],
                    'access_limit_end_hour' => ['nullable', 'required_if:access_limit_type,limited-time', 'string', 'regex:/^[0-2][0-9]$/'],
                    'user_ids' => ['sometimes', 'array'],
                    'user_ids.*' => ['integer', 'exists:users,id'],
                    'permissions' => ['sometimes', 'array'],
                    'permissions.*.id' => ['sometimes', 'integer', 'exists:access_group_permissions,id'],
                    'permissions.*.menu_key' => ['required_with:permissions', 'string', 'max:120'],
                    'permissions.*.can_access' => ['sometimes', 'boolean'],
                    'permissions.*.can_create' => ['sometimes', 'boolean'],
                    'permissions.*.can_update' => ['sometimes', 'boolean'],
                    'permissions.*.can_delete' => ['sometimes', 'boolean'],
                    'permissions.*.can_view' => ['sometimes', 'boolean'],
                ],
                updateRules: fn (Model $record) => [
                    'code' => ['nullable', 'string', 'max:50', Rule::unique('access_groups', 'code')->ignore($record)],
                    'name' => ['required', 'string', 'max:120'],
                    'description' => ['nullable', 'string'],
                    'is_active' => ['sometimes', 'boolean'],
                    'access_limit_type' => ['sometimes', 'string', 'in:follow-preference,limited-time'],
                    'access_limit_days' => ['nullable', 'required_if:access_limit_type,limited-time', 'string', 'in:Senin-Jumat,Senin-Sabtu,Setiap Hari'],
                    'access_limit_start_hour' => ['nullable', 'required_if:access_limit_type,limited-time', 'string', 'regex:/^[0-2][0-9]$/'],
                    'access_limit_end_hour' => ['nullable', 'required_if:access_limit_type,limited-time', 'string', 'regex:/^[0-2][0-9]$/'],
                    'user_ids' => ['sometimes', 'array'],
                    'user_ids.*' => ['integer', 'exists:users,id'],
                    'permissions' => ['sometimes', 'array'],
                    'permissions.*.id' => ['sometimes', 'integer', 'exists:access_group_permissions,id'],
                    'permissions.*.menu_key' => ['required_with:permissions', 'string', 'max:120'],
                    'permissions.*.can_access' => ['sometimes', 'boolean'],
                    'permissions.*.can_create' => ['sometimes', 'boolean'],
                    'permissions.*.can_update' => ['sometimes', 'boolean'],
                    'permissions.*.can_delete' => ['sometimes', 'boolean'],
                    'permissions.*.can_view' => ['sometimes', 'boolean'],
                ],
                syncUsing: function (Model $record, array $payload): void {
                    if (array_key_exists('user_ids', $payload)) {
                        BackendRelationSync::syncBelongsToMany($record, 'users', $payload['user_ids']);
                    }

                    if (array_key_exists('permissions', $payload)) {
                        BackendRelationSync::syncHasMany(
                            $record,
                            'permissions',
                            $payload['permissions'],
                            ['menu_key', 'can_access', 'can_create', 'can_update', 'can_delete', 'can_view'],
                            fn (array $row): bool => filled($row['menu_key'] ?? null),
                        );
                    }
                },
            ),
            'users' => new BackendResourceBlueprint(
                key: 'users',
                label: 'Users',
                searchColumns: ['name', 'email', 'phone'],
                modelClass: User::class,
                with: ['roles', 'accessGroups', 'branches'],
                storeRules: [
                    'name' => ['required', 'string', 'max:160'],
                    'email' => ['nullable', app()->environment('testing') ? 'email' : 'email:rfc,dns', 'max:255', 'unique:users,email'],
                    'phone' => ['nullable', 'string', 'max:50'],
                    'password' => ['nullable', 'string', 'min:8'],
                    'is_active' => ['sometimes', 'boolean'],
                    'role_ids' => ['sometimes', 'array'],
                    'role_ids.*' => ['integer', 'exists:roles,id'],
                    'access_group_ids' => ['sometimes', 'array'],
                    'access_group_ids.*' => ['integer', 'exists:access_groups,id'],
                    'branch_ids' => ['sometimes', 'array'],
                    'branch_ids.*' => ['integer', 'exists:branches,id'],
                ],
                updateRules: fn (Model $record) => [
                    'name' => ['required', 'string', 'max:160'],
                    'email' => ['nullable', app()->environment('testing') ? 'email' : 'email:rfc,dns', 'max:255', Rule::unique('users', 'email')->ignore($record)],
                    'phone' => ['nullable', 'string', 'max:50'],
                    'password' => ['nullable', 'string', 'min:8'],
                    'is_active' => ['sometimes', 'boolean'],
                    'role_ids' => ['sometimes', 'array'],
                    'role_ids.*' => ['integer', 'exists:roles,id'],
                    'access_group_ids' => ['sometimes', 'array'],
                    'access_group_ids.*' => ['integer', 'exists:access_groups,id'],
                    'branch_ids' => ['sometimes', 'array'],
                    'branch_ids.*' => ['integer', 'exists:branches,id'],
                ],
                syncUsing: function (Model $record, array $payload): void {
                    if (array_key_exists('role_ids', $payload)) {
                        BackendRelationSync::syncBelongsToMany($record, 'roles', $payload['role_ids']);
                    }

                    if (array_key_exists('access_group_ids', $payload)) {
                        BackendRelationSync::syncBelongsToMany($record, 'accessGroups', $payload['access_group_ids']);
                    }

                    if (array_key_exists('branch_ids', $payload)) {
                        BackendRelationSync::syncBelongsToMany($record, 'branches', $payload['branch_ids']);
                    }

                    if ($record instanceof User) {
                        self::syncCashierProvisioning($record);
                    }
                },
            ),
            'numbering-sequences' => new BackendResourceBlueprint(
                key: 'numbering-sequences',
                label: 'Numbering Sequences',
                searchColumns: ['name', 'transaction_type', 'prefix', 'suffix'],
                modelClass: NumberingSequence::class,
                with: ['components', 'users'],
                storeRules: [
                    'transaction_type' => ['required', 'string', 'max:120'],
                    'name' => ['required', 'string', 'max:120'],
                    'sequence_type' => ['required', 'string', 'max:50'],
                    'counter_digits' => ['required', 'integer', 'min:1', 'max:12'],
                    'current_counter' => ['sometimes', 'integer', 'min:0'],
                    'prefix' => ['nullable', 'string', 'max:50'],
                    'suffix' => ['nullable', 'string', 'max:50'],
                    'is_active' => ['sometimes', 'boolean'],
                    'user_ids' => ['sometimes', 'array'],
                    'user_ids.*' => ['integer', 'exists:users,id'],
                    'components' => ['sometimes', 'array'],
                    'components.*.id' => ['sometimes', 'integer', 'exists:numbering_sequence_components,id'],
                    'components.*.component_key' => ['required_with:components', 'string', 'max:60'],
                    'components.*.component_value' => ['nullable', 'string', 'max:120'],
                    'components.*.sort_order' => ['sometimes', 'integer', 'min:0'],
                ],
                updateRules: fn (Model $record) => [
                    'transaction_type' => ['required', 'string', 'max:120'],
                    'name' => ['required', 'string', 'max:120'],
                    'sequence_type' => ['required', 'string', 'max:50'],
                    'counter_digits' => ['required', 'integer', 'min:1', 'max:12'],
                    'current_counter' => ['sometimes', 'integer', 'min:0'],
                    'prefix' => ['nullable', 'string', 'max:50'],
                    'suffix' => ['nullable', 'string', 'max:50'],
                    'is_active' => ['sometimes', 'boolean'],
                    'user_ids' => ['sometimes', 'array'],
                    'user_ids.*' => ['integer', 'exists:users,id'],
                    'components' => ['sometimes', 'array'],
                    'components.*.id' => ['sometimes', 'integer', 'exists:numbering_sequence_components,id'],
                    'components.*.component_key' => ['required_with:components', 'string', 'max:60'],
                    'components.*.component_value' => ['nullable', 'string', 'max:120'],
                    'components.*.sort_order' => ['sometimes', 'integer', 'min:0'],
                ],
                syncUsing: function (Model $record, array $payload): void {
                    if (array_key_exists('user_ids', $payload)) {
                        BackendRelationSync::syncBelongsToMany($record, 'users', $payload['user_ids']);
                    }

                    if (array_key_exists('components', $payload)) {
                        BackendRelationSync::syncHasMany(
                            $record,
                            'components',
                            $payload['components'],
                            ['component_key', 'component_value', 'sort_order'],
                            fn (array $row): bool => filled($row['component_key'] ?? null),
                        );
                    }
                },
            ),
            'transaction-approval-rules' => new BackendResourceBlueprint(
                key: 'transaction-approval-rules',
                label: 'Transaction Approval Rules',
                searchColumns: ['rule_name', 'transaction_type'],
                modelClass: TransactionApprovalRule::class,
                with: ['branch', 'steps', 'steps.approverUser', 'steps.approverRole'],
                storeRules: self::transactionApprovalRuleRules(),
                updateRules: fn (Model $record) => self::transactionApprovalRuleRules(),
                syncUsing: function (Model $record, array $payload): void {
                    if (array_key_exists('steps', $payload)) {
                        BackendRelationSync::syncHasMany(
                            $record,
                            'steps',
                            $payload['steps'],
                            ['approver_user_id', 'approver_role_id', 'step_order', 'min_approvals'],
                            fn (array $row): bool => filled($row['approver_user_id'] ?? null) || filled($row['approver_role_id'] ?? null),
                        );
                    }
                },
            ),
        ];
    }

    private static function transactionApprovalRuleRules(): array
    {
        return [
            'rule_name' => ['required', 'string', 'max:120'],
            'transaction_type' => [
                'required',
                'string',
                'max:120',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $keyMap = [
                        'sales-quote' => 'approval-sales-quote',
                        'sales-order' => 'approval-sales-order',
                        'sales-delivery' => 'approval-sales-delivery',
                        'sales-invoice' => 'approval-sales-invoice',
                        'sales-receipt' => 'approval-sales-receipt',
                        'sales-return' => 'approval-sales-return',
                        'price-adjustment' => 'approval-sales-discount',
                        'purchase-order' => 'approval-purchase-order',
                        'goods-receipt' => 'approval-purchase-receipt',
                        'purchase-invoice' => 'approval-purchase-invoice',
                        'purchase-payment' => 'approval-purchase-payment',
                        'purchase-return' => 'approval-purchase-return',
                        'supplier-price' => 'approval-purchase-price',
                        'item-request' => 'approval-inventory-request',
                        'inventory-adjustment' => 'approval-inventory-adjustment',
                        'stock-transfer' => 'approval-inventory-transfer',
                        'work-order' => 'approval-inventory-job-order',
                        'material-addition' => 'approval-inventory-material-addition',
                        'work-completion' => 'approval-inventory-job-completion',
                        'stock-opname-result' => 'approval-inventory-stock-opname',
                        'cash-payment' => 'approval-other-payment',
                        'cash-receipt' => 'approval-other-receipt',
                        'bank-transfer' => 'approval-other-bank-transfer',
                        'expense-entry' => 'approval-other-expense',
                        'payroll-entry' => 'approval-other-salary',
                        'asset-move' => 'approval-other-transfer-asset',
                    ];
                    $prefKey = $keyMap[$value] ?? null;
                    if ($prefKey && \Illuminate\Support\Facades\Schema::hasTable('preference_settings')) {
                        $setting = \Illuminate\Support\Facades\DB::table('preference_settings')
                            ->where('setting_key', $prefKey)
                            ->first();

                        $isEnabled = false;
                        if ($setting !== null) {
                            $decoded = json_decode($setting->value, true);
                            $isEnabled = $decoded === 'true' || $decoded === true || $decoded === '1' || $decoded === 1;
                        }

                        if (!$isEnabled) {
                            $fail("Tipe transaksi ini tidak diaktifkan untuk persetujuan dalam pengaturan preferensi.");
                        }
                    }
                }
            ],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'threshold_amount' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'steps' => ['sometimes', 'array'],
            'steps.*.id' => ['sometimes', 'integer', 'exists:transaction_approval_rule_steps,id'],
            'steps.*.approver_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'steps.*.approver_role_id' => ['nullable', 'integer', 'exists:roles,id'],
            'steps.*.step_order' => ['sometimes', 'integer', 'min:1'],
            'steps.*.min_approvals' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * Auto-links default Kasir access group and Employee record only when
     * an authorized admin/owner explicitly assigns a cashier role.
     */
    private static function syncCashierProvisioning(User $user): void
    {
        $hasCashierRole = $user->roles()
            ->where(function ($query): void {
                $query->whereIn('roles.code', ['operator', 'kasir', 'cashier'])
                    ->orWhereRaw('LOWER(roles.name) LIKE ?', ['%kasir%'])
                    ->orWhereRaw('LOWER(roles.name) LIKE ?', ['%cashier%']);
            })
            ->exists();

        if (! $hasCashierRole) {
            return;
        }

        if ($user->accessGroups()->count() === 0) {
            $defaultGroup = AccessGroup::query()
                ->whereRaw('LOWER(name) = ?', ['kasir'])
                ->first();
            if ($defaultGroup) {
                $user->accessGroups()->syncWithoutDetaching([$defaultGroup->id]);
            }
        }

        if (Employee::query()->where('user_id', $user->id)->exists()) {
            return;
        }

        $email = strtolower(trim((string) $user->email));
        if ($email !== '') {
            $existingByEmail = Employee::query()
                ->whereNull('user_id')
                ->whereRaw('LOWER(email) = ?', [$email])
                ->first();
            if ($existingByEmail) {
                $existingByEmail->update(['user_id' => $user->id]);

                return;
            }
        }

        $counter = max((int) Employee::query()->max('id'), 0) + 1;
        do {
            $code = 'EMP-'.str_pad((string) $counter, 3, '0', STR_PAD_LEFT);
            $counter++;
        } while (Employee::query()->where('employee_code', $code)->exists());

        Employee::query()->create([
            'employee_code' => $code,
            'full_name' => $user->name,
            'email' => $user->email ?: null,
            'mobile_phone' => $user->phone ?: null,
            'position' => 'Kasir Toko',
            'is_active' => (bool) ($user->is_active ?? true),
            'user_id' => $user->id,
        ]);
    }
}
