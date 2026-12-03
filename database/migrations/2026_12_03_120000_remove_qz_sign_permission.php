<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->where('name', 'systems.qz.sign')->delete();
    }

    public function down(): void
    {
        // El permiso eliminado ya no controla la firma de trabajos de QZ Tray.
    }
};
