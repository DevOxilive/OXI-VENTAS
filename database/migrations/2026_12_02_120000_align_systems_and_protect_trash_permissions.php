<?php

use App\Support\SystemPermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $roles = DB::table('roles')->whereIn('name', ['Administrador', 'Sistemas'])->pluck('id', 'name');
        if (! isset($roles['Administrador'], $roles['Sistemas'])) {
            return;
        }

        $reserved = DB::table('permissions')->whereIn('name', SystemPermission::exclusive())->pluck('id');

        $permissions = DB::table('role_permission')
            ->where('role_id', $roles['Administrador'])
            ->whereNotIn('permission_id', $reserved)
            ->pluck('permission_id');

        foreach ($permissions as $permissionId) {
            DB::table('role_permission')->insertOrIgnore([
                'role_id' => $roles['Sistemas'],
                'permission_id' => $permissionId,
            ]);
        }

        DB::table('role_permission')
            ->whereIn('role_id', [$roles['Administrador'], $roles['Sistemas']])
            ->whereIn('permission_id', $reserved)
            ->delete();
    }

    public function down(): void
    {
        // No se revierten asignaciones de permisos con datos existentes.
    }
};
