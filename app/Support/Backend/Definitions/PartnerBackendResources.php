<?php

namespace App\Support\Backend\Definitions;

use App\Domain\Partner\Models\Customer;
use App\Domain\Partner\Models\CustomerCategory;
use App\Domain\Partner\Models\SalesCategory;
use App\Domain\Partner\Models\Supplier;
use App\Support\Backend\BackendRelationSync;
use App\Support\Backend\BackendResourceBlueprint;
use App\Support\Backend\Services\PartnerOpeningBalanceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class PartnerBackendResources
{
    private static function openingBalanceRules(): array
    {
        return [
            'opening_balance_rows' => ['sometimes', 'array'],
            'opening_balance_rows.*.entry_date' => ['required', 'date'],
            'opening_balance_rows.*.amount' => ['required', 'numeric', 'min:0.01'],
            'opening_balance_rows.*.currency' => ['nullable', 'string', 'max:32'],
            'opening_balance_rows.*.reference_number' => ['nullable', 'string', 'max:60'],
            'opening_balance_rows.*.notes' => ['nullable', 'string'],
        ];
    }
    /**
     * @return array<string, BackendResourceBlueprint>
     */
    public static function definitions(): array
    {
        return [
            'customer-categories' => new BackendResourceBlueprint(
                key: 'customer-categories',
                label: 'Customer Categories',
                searchColumns: ['code', 'name', 'notes'],
                modelClass: CustomerCategory::class,
                storeRules: [
                    'parent_id' => ['nullable', 'integer', 'exists:customer_categories,id'],
                    'code' => ['nullable', 'string', 'max:50', 'unique:customer_categories,code'],
                    'name' => ['required', 'string', 'max:120'],
                    'is_default' => ['sometimes', 'boolean'],
                    'notes' => ['nullable', 'string'],
                    'is_active' => ['sometimes', 'boolean'],
                ],
                updateRules: fn (Model $record) => [
                    'parent_id' => ['nullable', 'integer', 'exists:customer_categories,id'],
                    'code' => ['nullable', 'string', 'max:50', Rule::unique('customer_categories', 'code')->ignore($record)],
                    'name' => ['required', 'string', 'max:120'],
                    'is_default' => ['sometimes', 'boolean'],
                    'notes' => ['nullable', 'string'],
                    'is_active' => ['sometimes', 'boolean'],
                ],
            ),
            'customers' => new BackendResourceBlueprint(
                key: 'customers',
                label: 'Customers',
                searchColumns: ['code', 'name', 'mobile_phone', 'email'],
                modelClass: Customer::class,
                with: ['branches', 'openingBalances'],
                storeRules: [
                    'code' => ['nullable', 'string', 'max:50', 'unique:customers,code'],
                    'name' => ['required', 'string', 'max:160'],
                    'mobile_phone' => ['nullable', 'string', 'max:50'],
                    'email' => ['nullable', app()->environment('testing') ? 'email' : 'email:rfc,dns', 'max:255'],
                    'billing_address' => ['nullable', 'string'],
                    'shipping_address' => ['nullable', 'string'],
                    'credit_limit' => ['nullable', 'numeric', 'min:0'],
                    'notes' => ['nullable', 'string'],
                    'is_active' => ['sometimes', 'boolean'],
                    'branch_ids' => ['sometimes', 'array'],
                    'branch_ids.*' => ['integer', 'exists:branches,id'],
                    ...self::openingBalanceRules(),
                ],
                updateRules: fn (Model $record) => [
                    'code' => ['required', 'string', 'max:50', Rule::unique('customers', 'code')->ignore($record)],
                    'name' => ['required', 'string', 'max:160'],
                    'mobile_phone' => ['nullable', 'string', 'max:50'],
                    'email' => ['nullable', app()->environment('testing') ? 'email' : 'email:rfc,dns', 'max:255'],
                    'billing_address' => ['nullable', 'string'],
                    'shipping_address' => ['nullable', 'string'],
                    'credit_limit' => ['nullable', 'numeric', 'min:0'],
                    'notes' => ['nullable', 'string'],
                    'is_active' => ['sometimes', 'boolean'],
                    'branch_ids' => ['sometimes', 'array'],
                    'branch_ids.*' => ['integer', 'exists:branches,id'],
                    ...self::openingBalanceRules(),
                ],
                syncUsing: function (Model $record, array $payload): void {
                    if (array_key_exists('branch_ids', $payload)) {
                        BackendRelationSync::syncBelongsToMany($record, 'branches', $payload['branch_ids']);
                    }
                    PartnerOpeningBalanceService::sync($record, 'customer', $payload);
                },
            ),
            'suppliers' => new BackendResourceBlueprint(
                key: 'suppliers',
                label: 'Suppliers',
                searchColumns: ['code', 'name', 'mobile_phone', 'email'],
                modelClass: Supplier::class,
                with: ['branches', 'openingBalances'],
                storeRules: [
                    'code' => ['nullable', 'string', 'max:50', 'unique:suppliers,code'],
                    'name' => ['required', 'string', 'max:160'],
                    'mobile_phone' => ['nullable', 'string', 'max:50'],
                    'email' => ['nullable', app()->environment('testing') ? 'email' : 'email:rfc,dns', 'max:255'],
                    'billing_address' => ['nullable', 'string'],
                    'credit_limit' => ['nullable', 'numeric', 'min:0'],
                    'notes' => ['nullable', 'string'],
                    'is_active' => ['sometimes', 'boolean'],
                    'branch_ids' => ['sometimes', 'array'],
                    'branch_ids.*' => ['integer', 'exists:branches,id'],
                    ...self::openingBalanceRules(),
                ],
                updateRules: fn (Model $record) => [
                    'code' => ['required', 'string', 'max:50', Rule::unique('suppliers', 'code')->ignore($record)],
                    'name' => ['required', 'string', 'max:160'],
                    'mobile_phone' => ['nullable', 'string', 'max:50'],
                    'email' => ['nullable', app()->environment('testing') ? 'email' : 'email:rfc,dns', 'max:255'],
                    'billing_address' => ['nullable', 'string'],
                    'credit_limit' => ['nullable', 'numeric', 'min:0'],
                    'notes' => ['nullable', 'string'],
                    'is_active' => ['sometimes', 'boolean'],
                    'branch_ids' => ['sometimes', 'array'],
                    'branch_ids.*' => ['integer', 'exists:branches,id'],
                    ...self::openingBalanceRules(),
                ],
                syncUsing: function (Model $record, array $payload): void {
                    if (array_key_exists('branch_ids', $payload)) {
                        BackendRelationSync::syncBelongsToMany($record, 'branches', $payload['branch_ids']);
                    }
                    PartnerOpeningBalanceService::sync($record, 'supplier', $payload);
                },
            ),
        ];
    }
}
