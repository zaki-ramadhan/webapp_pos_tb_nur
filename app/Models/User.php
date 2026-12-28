<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Domain\Identity\Models\AccessGroup;
use App\Domain\Identity\Models\NumberingSequence;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\TransactionApprovalRuleStep;
use App\Domain\Organization\Models\Branch;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Atribut mass-assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'google_id',
        'google_avatar',
        'avatar_asset',
        'phone',
        'fcm_token',
        'fcm_token_lite',
        'password',
        'is_active',
        'last_login_at',
        'email_verified_at',
    ];

    /**
     * Atribut tersembunyi untuk serialisasi.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'google_id',
        'fcm_token',
        'fcm_token_lite',
    ];

    /**
     * Cast atribut model.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'is_active' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    public function accessGroups(): BelongsToMany
    {
        return $this->belongsToMany(AccessGroup::class);
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class);
    }

    public function numberingSequences(): BelongsToMany
    {
        return $this->belongsToMany(NumberingSequence::class);
    }

    public function approvalRuleSteps(): HasMany
    {
        return $this->hasMany(TransactionApprovalRuleStep::class, 'approver_user_id');
    }

    /**
     * @return list<string>
     */
    public static function getDeveloperEmails(): array
    {
        $configured = env('DEVELOPER_EMAILS');
        if ($configured) {
            $parsed = array_filter(array_map('trim', explode(',', strtolower($configured))));
            if (!empty($parsed)) {
                return array_values(array_unique($parsed));
            }
        }

        return app()->environment(['local', 'testing'])
            ? ['piscokpiscok2610@gmail.com', 'zakiram4dhan@gmail.com']
            : [];
    }

    /**
     * @return list<string>
     */
    public static function getOwnerEmails(): array
    {
        $configured = env('OWNER_EMAILS');
        if ($configured) {
            $parsed = array_filter(array_map('trim', explode(',', strtolower($configured))));
            if (!empty($parsed)) {
                return array_values(array_unique($parsed));
            }
        }

        return app()->environment(['local', 'testing'])
            ? ['nurhayati.karya@gmail.com']
            : [];
    }

    /**
     * Excludes developer / system admin accounts from non-super-admin queries.
     */
    public function scopeExcludeSystemAdmins(Builder $query): Builder
    {
        $developerEmails = self::getDeveloperEmails();
        if (! empty($developerEmails)) {
            $query->whereNotIn('users.email', $developerEmails);
        }

        $query->whereDoesntHave('roles', function ($roleQuery) {
            $roleQuery->whereIn('code', [
                'super_admin',
                'system_admin',
                'administrator_sistem',
                'admin_sistem',
            ])->orWhere('name', 'like', '%Administrator Sistem%')
              ->orWhere('name', 'like', '%System Admin%');
        });

        if (Schema::hasColumn('users', 'is_super_admin')) {
            $query->where(function ($q) {
                $q->whereNull('users.is_super_admin')
                  ->orWhere('users.is_super_admin', false);
            });
        }

        return $query;
    }

    /**
     * @param  list<string>  $codes
     */
    public function hasAnyRoleCodes(array $codes): bool
    {
        if ($codes === []) {
            return false;
        }

        if (! $this->exists && ! $this->relationLoaded('roles')) {
            return false;
        }

        $this->loadMissing('roles');

        /** @var Collection<int, Role> $roles */
        $roles = $this->roles;

        return $roles
            ->filter(fn (Role $role): bool => (bool) ($role->is_active ?? true))
            ->contains(fn (Role $role): bool => in_array($role->code, $codes, true));
    }

    /**
     * Periksa apakah pengguna adalah Administrator Sistem (Developer / Super Admin).
     */
    public function isSystemAdmin(): bool
    {
        $email = strtolower(trim((string) $this->email));
        if (in_array($email, self::getDeveloperEmails(), true)) {
            return true;
        }

        if ((bool) ($this->getAttribute('is_super_admin') ?? false)) {
            return true;
        }

        return $this->hasAnyRoleCodes([
            'super_admin',
            'system_admin',
            'administrator_sistem',
            'admin_sistem',
        ]);
    }

    /**
     * Periksa apakah pengguna adalah Owner toko atau Administrator Sistem.
     */
    public function isOwner(): bool
    {
        if ($this->isSystemAdmin()) {
            return true;
        }

        $email = strtolower(trim((string) $this->email));
        if (in_array($email, self::getOwnerEmails(), true)) {
            return true;
        }

        if ($this->hasAnyRoleCodes(['owner', 'admin'])) {
            return true;
        }

        if (! $this->exists && ! $this->relationLoaded('accessGroups')) {
            return false;
        }

        $this->loadMissing('accessGroups');
        if ($this->accessGroups && $this->accessGroups->contains(function ($group) {
            $code = strtoupper(trim((string) ($group->code ?? '')));
            $name = strtolower(trim((string) ($group->name ?? '')));
            return $code === 'OWNER' || str_contains($name, 'owner') || str_contains($name, 'pemilik');
        })) {
            return true;
        }

        return false;
    }

    /**
     * Periksa apakah pengguna adalah akun berhak istimewa (Administrator Sistem atau Owner).
     */
    public function isPrivileged(): bool
    {
        return $this->isSystemAdmin() || $this->isOwner();
    }

    /**
     * Kirim notifikasi reset password.
     *
     * @param  string  $token
     * @return void
     */
    public function sendPasswordResetNotification($token)
    {
        $this->notify(new \App\Notifications\CustomResetPasswordNotification($token));
    }
}
