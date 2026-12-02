<?php

namespace App\Models;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

class User extends Authenticatable implements PasskeyUser
{
    use HasFactory, Notifiable, PasskeyAuthenticatable, SoftDeletes, TwoFactorAuthenticatable;

    protected $fillable = [
        'employee_id',
        'name',
        'email',
        'password',
        'role_id',
        'branch_id',
        'is_active',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
        'attendance_pin_hash',
        'attendance_pin_fingerprint',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'attendance_pin_set_at' => 'datetime',
        ];
    }

    public function permissions()
    {
        return $this->belongsToMany(Permission::class)
            ->withPivot('mode')
            ->withTimestamps();
    }

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function getAllPermissionsAttribute()
    {
        $this->loadMissing(['role.permissions', 'permissions']);

        $rolePermissions = ($this->role?->permissions ?? collect())->keyBy('id');
        $directPermissions = ($this->permissions ?? collect())->keyBy('id');

        $allowedPermissions = $directPermissions
            ->filter(fn ($permission) => ($permission->pivot?->mode ?? 'allow') === 'allow');

        $deniedPermissionIds = $directPermissions
            ->filter(fn ($permission) => $permission->pivot?->mode === 'deny')
            ->keys();

        $permissions = $rolePermissions
            ->merge($allowedPermissions)
            ->except($deniedPermissionIds->all())
            ->values();

        if ($this->role?->name !== 'Super Administrador') {
            $permissions = $permissions->reject(fn ($permission) => in_array(
                $permission->name,
                \App\Support\SystemPermission::exclusive(),
                true,
            ))->values();
        }

        return $permissions;
    }

    public function branches()
    {
        return $this->belongsToMany(Branch::class, 'branch_user');
    }

    public function accessibleBranchesQuery(): Builder|BelongsToMany
    {
        if ($this->hasPermission(\App\Support\SystemPermission::BRANCHES_ACCESS_ALL)) {
            return Branch::query()->where('active', true);
        }

        return $this->branches()->where('active', true);
    }

    public function accessibleBranchIds(): array
    {
        return $this->accessibleBranchesQuery()
            ->pluck('branches.id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    public function hasBranchAccess(int $branchId): bool
    {
        if ($this->hasPermission(\App\Support\SystemPermission::BRANCHES_ACCESS_ALL)) {
            return Branch::query()
                ->where('active', true)
                ->whereKey($branchId)
                ->exists();
        }

        return $this->branches()
            ->where('active', true)
            ->where('branches.id', $branchId)
            ->exists();
    }

    public function assignedPhysicalCounts()
    {
        return $this->belongsToMany(PhysicalCount::class, 'physical_count_user')
            ->withTimestamps();
    }

    public function hasPermission($permission)
    {
        return $this->all_permissions->contains('name', $permission);
    }

    public function canManageSuperAdministrators(): bool
    {
        $this->loadMissing('role');

        return $this->role?->name === 'Super Administrador'
            && $this->hasPermission(\App\Support\SystemPermission::SUPER_ADMINISTRATORS_MANAGE);
    }
}
