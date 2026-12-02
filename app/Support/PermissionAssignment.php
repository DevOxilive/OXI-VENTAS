<?php

namespace App\Support;

use App\Models\Permission;
use App\Models\User;

final class PermissionAssignment
{
    public static function authorize(User $actor, array $permissionIds): void
    {
        if ($actor->canManageSuperAdministrators()) {
            return;
        }

        $requested = Permission::query()->whereIn('id', $permissionIds)->get(['id', 'name']);

        abort_if($requested->contains(fn (Permission $permission) =>
            ! $actor->hasPermission($permission->name),
        ), 403, 'No puedes asignar permisos que no tienes o que están reservados para Super Administrador.');
    }

    public static function authorizeRole(User $actor, string $roleName): void
    {
        $actor->loadMissing('role');
        $actorRole = $actor->role?->name;

        abort_if(
            ($roleName === 'Super Administrador' && ! $actor->canManageSuperAdministrators())
            || ($roleName === 'Sistemas' && ! in_array($actorRole, ['Sistemas', 'Super Administrador'], true))
            || ($roleName === 'Administrador' && ! in_array($actorRole, ['Administrador', 'Sistemas', 'Super Administrador'], true)),
            403,
            'No puedes administrar este rol.',
        );
    }
}
