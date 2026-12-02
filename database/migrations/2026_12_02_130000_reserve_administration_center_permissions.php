<?php

use App\Support\SystemPermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $roleIds = DB::table('roles')->whereIn('name', ['Administrador', 'Sistemas'])->pluck('id');
        $permissionIds = DB::table('permissions')->whereIn('name', SystemPermission::exclusive())->pluck('id');

        DB::table('role_permission')->whereIn('role_id', $roleIds)->whereIn('permission_id', $permissionIds)->delete();
    }

    public function down(): void
    {
        // Las asignaciones anteriores no se restauran automáticamente.
    }
};
