<?php

namespace App\Support\Backend;

use App\Domain\Identity\Models\AccessGroupPermission;
use App\Domain\Identity\Models\Role;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Model;

class BackendResourceAccessService
{
    /**
     * @var list<string>
     */
    protected array $privilegedRoleCodes = [
        'super_admin',
        'system_admin',
        'administrator_sistem',
        'admin_sistem',
        'owner',
        'admin',
    ];

    protected ?bool $bootstrapMode = null;

    public function authorize(User $user, BackendResourceBlueprint $blueprint, string $ability): void
    {
        if (! $this->can($user, $blueprint, $ability)) {
            throw new AuthorizationException('Anda tidak memiliki hak akses ke halaman ini. Hubungi Owner untuk menambahkan akses.');
        }
    }

    public function can(User $user, BackendResourceBlueprint $blueprint, string $ability): bool
    {
        if (in_array($ability, ['create', 'update', 'delete'], true) && ! $blueprint->canMutate()) {
            return false;
        }

        if ($this->isBootstrapMode()) {
            return true;
        }

        // Administrator Sistem & Owner selalu memiliki akses penuh tanpa pembatasan
        if ($user->isPrivileged() || $user->hasAnyRoleCodes($this->privilegedRoleCodes)) {
            return true;
        }

        if ($this->supportsUserActivation() && ! (bool) $user->getAttribute('is_active')) {
            return false;
        }

        $permissions = $this->permissionsFor($user, $blueprint->permissionKey());

        if ($permissions->isEmpty()) {
            return false;
        }

        return match ($ability) {
            'view' => $permissions->contains(fn (AccessGroupPermission $permission) => $this->canView($permission)),
            'create' => $permissions->contains(fn (AccessGroupPermission $permission) => $this->canMutate($permission, 'can_create')),
            'update' => $permissions->contains(fn (AccessGroupPermission $permission) => $this->canMutate($permission, 'can_update')),
            'delete' => $permissions->contains(fn (AccessGroupPermission $permission) => $this->canMutate($permission, 'can_delete')),
            default => false,
        };
    }

    /**
     * Peta hak akses instan per resourceKey untuk dikirim ke Inertia share props.
     * @return array<string, array<string, bool>>
     */
    public function abilitiesMapFor(User $user): array
    {
        $map = [];
        foreach (BackendResourceRegistry::all() as $key => $blueprint) {
            $abilities = [
                'view' => $this->can($user, $blueprint, 'view'),
                'create' => $this->can($user, $blueprint, 'create'),
                'update' => $this->can($user, $blueprint, 'update'),
                'delete' => $this->can($user, $blueprint, 'delete'),
            ];

            $map[$key] = $abilities;
            $map[$blueprint->key] = $abilities;
        }

        foreach ($this->permissionAliases as $matrixKey => $aliases) {
            foreach ($aliases as $alias) {
                if (isset($map[$matrixKey])) {
                    $map[$alias] = $map[$matrixKey];
                }
            }
        }

        return $map;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function visibleResourcesFor(User $user): array
    {
        return array_values(array_filter(array_map(
            function (BackendResourceBlueprint $blueprint) use ($user): ?array {
                if (! $this->can($user, $blueprint, 'view')) {
                    return null;
                }

                return [
                    'key' => $blueprint->key,
                    'label' => $blueprint->label,
                    'abilities' => [
                        'view' => true,
                        'create' => $this->can($user, $blueprint, 'create'),
                        'update' => $this->can($user, $blueprint, 'update'),
                        'delete' => $this->can($user, $blueprint, 'delete'),
                    ],
                ];
            },
            BackendResourceRegistry::all(),
        )));
    }

    /**
     * Mapping alias antara ID baris matriks UI dan permissionKey resource backend.
     * @var array<string, list<string>>
     */
    protected array $permissionAliases = [
        'employees' => ['employees'],
        'salary-allowances' => ['salary-allowances', 'salary-allowance'],
        'activity-logs' => ['activity-logs', 'activity-log'],
        'journal-activity-logs' => ['journal-activity-logs', 'journal-activity-log'],
        'preferences' => ['preferences'],
        'accounts' => ['accounts', 'account-list'],
        'customers' => ['customers'],
        'sales-commissions' => ['sales-commissions', 'sales-commission'],
        'sales-deposits' => ['sales-deposits', 'sales-deposit'],
        'supplier-prices' => ['supplier-prices'],
        'suppliers' => ['suppliers'],
        'item-requests' => ['item-requests', 'item-request'],
        'products' => ['products', 'items-services'],
        'warehouses' => ['warehouses', 'warehouse-master'],
        'units' => ['units', 'item-unit'],
        'brands' => ['brands', 'item-brand'],
        'product-categories' => ['product-categories', 'item-category'],
        'item-locations' => ['item-locations', 'item-location', 'product-opening-stocks'],
        'minimum-stocks' => ['minimum-stocks', 'minimum-stock'],
        'sales-invoices' => ['sales-invoices', 'sales-invoice'],
        'sales-receipts' => ['sales-receipts', 'sales-receipt'],
        'sales-returns' => ['sales-returns', 'sales-return'],
        'purchase-deposits' => ['purchase-deposits', 'purchase-deposit'],
        'purchase-invoices' => ['purchase-invoices', 'purchase-invoice'],
        'purchase-payments' => ['purchase-payments', 'purchase-payment'],
        'purchase-returns' => ['purchase-returns', 'purchase-return'],
        'expense-entries' => ['expense-entries', 'expense-entry'],
        'payroll-entries' => ['payroll-entries', 'payroll-entry'],
        'general-journals' => ['general-journals', 'general-journal'],
        'cash-payments' => ['cash-payments', 'cash-payment'],
        'cash-receipts' => ['cash-receipts', 'cash-receipt'],
        'bank-transfers' => ['bank-transfers', 'bank-transfer'],
        'bank-statements' => ['bank-statements', 'bank-statement'],
        'bank-histories' => ['bank-histories', 'bank-history'],
        'bank-reconciliations' => ['bank-reconciliations', 'bank-reconciliation'],
        'inventory-adjustments' => ['inventory-adjustments', 'inventory-adjustment'],
        'stock-opname-orders' => ['stock-opname-orders', 'inventory-adjustment', 'stock-opname'],
        'stock-opname-results' => ['stock-opname-results', 'inventory-adjustment', 'stock-opname'],
        'stock-transfers' => ['stock-transfers', 'stock-transfer'],
        'roles' => ['roles'],
        'access-groups' => ['access-groups', 'group-access'],
        'users' => ['users'],
    ];

    /**
     * Master-lookup resources readable by users with active operational permissions.
     * @var list<string>
     */
    protected array $lookupResources = [
        'products',
        'customers',
        'suppliers',
        'warehouses',
        'units',
        'product-categories',
        'customer-categories',
        'brands',
        'accounts',
        'payment-terms',
        'taxes',
        'employees',
        'item-locations',
    ];

    /**
     * Allow read-only index lookups for dropdowns when user has any active operational permission.
     */
    public function canAccessLookup(User $user, BackendResourceBlueprint $blueprint): bool
    {
        if (! in_array($blueprint->key, $this->lookupResources, true)) {
            return false;
        }

        if ($this->supportsUserActivation() && ! (bool) $user->getAttribute('is_active')) {
            return false;
        }

        $user->loadMissing('accessGroups.permissions');

        return $user->accessGroups
            ->filter(fn ($group) => (bool) $group->is_active && $this->isGroupWithinTimeLimits($group))
            ->flatMap(fn ($group) => $group->permissions)
            ->contains(fn (AccessGroupPermission $permission) => $this->canView($permission));
    }

    /**
     * @return Collection<int, AccessGroupPermission>
     */
    protected function permissionsFor(User $user, string $permissionKey): Collection
    {
        $user->loadMissing('accessGroups.permissions');

        $allowedKeys = [$permissionKey, '*'];
        foreach ($this->permissionAliases as $matrixKey => $aliases) {
            if ($matrixKey === $permissionKey || in_array($permissionKey, $aliases, true)) {
                $allowedKeys = array_merge($allowedKeys, [$matrixKey], $aliases);
            }
        }
        $allowedKeys = array_values(array_unique($allowedKeys));

        return $user->accessGroups
            ->filter(fn ($group) => (bool) $group->is_active && $this->isGroupWithinTimeLimits($group))
            ->flatMap(fn ($group) => $group->permissions)
            ->filter(function (AccessGroupPermission $permission) use ($allowedKeys): bool {
                return in_array($permission->menu_key, $allowedKeys, true);
            })
            ->values();
    }

    public function isUserTimeRestricted(User $user): bool
    {
        return $this->getUserTimeRestrictionMessage($user) !== null;
    }

    public function getUserTimeRestrictionMessage(User $user): ?string
    {
        if ($user->isPrivileged() || $user->hasAnyRoleCodes($this->privilegedRoleCodes)) {
            return null;
        }

        $user->loadMissing('accessGroups');
        foreach ($user->accessGroups as $group) {
            if ((bool) $group->is_active && $group->access_limit_type === 'limited-time') {
                if (! $this->isGroupWithinTimeLimits($group)) {
                    $days = $group->access_limit_days ?: 'hari kerja';
                    $start = str_pad((string) ($group->access_limit_start_hour ?? '00'), 2, '0', STR_PAD_LEFT);
                    $end = str_pad((string) ($group->access_limit_end_hour ?? '24'), 2, '0', STR_PAD_LEFT);

                    return "Akses akun dibatasi. Anda hanya dapat masuk pada hari {$days} pukul {$start}.00 - {$end}.00 WIB.";
                }
            }
        }

        return null;
    }

    public function isGroupWithinTimeLimits($group): bool
    {
        if ($group->access_limit_type !== 'limited-time') {
            return true;
        }

        $now = \Illuminate\Support\Carbon::now('Asia/Jakarta');
        $dayOfWeek = $now->dayOfWeek;

        $daysLimit = $group->access_limit_days;
        if ($daysLimit === 'Senin-Jumat') {
            if ($dayOfWeek < 1 || $dayOfWeek > 5) {
                return false;
            }
        } elseif ($daysLimit === 'Senin-Sabtu') {
            if ($dayOfWeek < 1 || $dayOfWeek > 6) {
                return false;
            }
        }

        $startHour = (int) $group->access_limit_start_hour;
        $endHour = (int) $group->access_limit_end_hour;
        $currentTimeDecimal = $now->hour + ($now->minute / 60.0) + ($now->second / 3600.0);

        if ($startHour <= $endHour) {
            return ($currentTimeDecimal >= $startHour && $currentTimeDecimal < $endHour);
        } else {
            return ($currentTimeDecimal >= $startHour || $currentTimeDecimal < $endHour);
        }
    }

    protected function canView(AccessGroupPermission $permission): bool
    {
        return (bool) $permission->can_access
            && ((bool) $permission->can_view
                || (bool) $permission->can_create
                || (bool) $permission->can_update
                || (bool) $permission->can_delete);
    }

    protected function canMutate(AccessGroupPermission $permission, string $column): bool
    {
        return (bool) $permission->can_access && (bool) $permission->{$column};
    }

    protected function isBootstrapMode(): bool
    {
        if ($this->bootstrapMode !== null) {
            return $this->bootstrapMode;
        }

        if (! (bool) config('pos.backend.allow_bootstrap_open_access', false)) {
            return $this->bootstrapMode = false;
        }

        if (! $this->supportsPermissionTables()) {
            return $this->bootstrapMode = true;
        }

        $this->bootstrapMode = ! Role::query()->exists()
            && ! AccessGroupPermission::query()->exists();

        return $this->bootstrapMode;
    }

    protected function supportsPermissionTables(): bool
    {
        return Schema::hasTable('roles')
            && Schema::hasTable('access_group_user')
            && Schema::hasTable('role_user');
    }

    protected function supportsUserActivation(): bool
    {
        return Schema::hasColumn('users', 'is_active');
    }

    public function canAccessRecord(User $user, Model $record): bool
    {
        if ($record instanceof User) {
            $developerEmails = User::getDeveloperEmails();
            $isTargetSuperAdmin = $record->isSystemAdmin() || in_array(strtolower((string) $record->email), $developerEmails, true);
            $isActorSuperAdmin = $user->isSystemAdmin() || in_array(strtolower((string) $user->email), $developerEmails, true);

            if ($isTargetSuperAdmin && ! $isActorSuperAdmin) {
                return false;
            }
        }

        if ($record instanceof \App\Domain\Identity\Models\Role) {
            $isTargetSuperAdminRole = in_array(strtolower((string) $record->code), [
                'super_admin',
                'system_admin',
                'administrator_sistem',
                'admin_sistem',
            ], true)
                || str_contains(strtolower((string) $record->name), 'administrator sistem')
                || str_contains(strtolower((string) $record->name), 'system admin');
            $isActorSuperAdmin = $user->isSystemAdmin() || in_array(strtolower((string) $user->email), User::getDeveloperEmails(), true);

            if ($isTargetSuperAdminRole && ! $isActorSuperAdmin) {
                return false;
            }
        }

        if ($user->isPrivileged() || $user->hasAnyRoleCodes($this->privilegedRoleCodes)) {
            return true;
        }

        if (isset($record->branch_id) && $record->branch_id !== null) {
            if ($user->branches()->exists()) {
                $allowedBranchIds = $user->branches->pluck('id')->toArray();
                if (! in_array((int) $record->branch_id, $allowedBranchIds, true)) {
                    return false;
                }
            } else {
                $defaultBranchId = \App\Domain\Organization\Models\Branch::query()->where('is_active', true)->orderBy('id')->value('id');
                if ($defaultBranchId && (int) $record->branch_id !== (int) $defaultBranchId) {
                    return false;
                }
            }
        }

        return true;
    }
}
