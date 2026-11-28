<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TRANSFER_PERMISSION = 'inventory.purchase-orders.source.transfer';

    public function up(): void
    {
        DB::transaction(function (): void {
            $permissionIds = DB::table('permissions')
                ->where('name', self::TRANSFER_PERMISSION)
                ->pluck('id');

            if ($permissionIds->isNotEmpty()) {
                DB::table('permission_user')->whereIn('permission_id', $permissionIds)->delete();
                DB::table('role_permission')->whereIn('permission_id', $permissionIds)->delete();
                DB::table('permissions')->whereIn('id', $permissionIds)->delete();
            }
        });

        Schema::dropIfExists('purchase_order_transfers');
        Schema::dropIfExists('purchase_report_items');
        Schema::dropIfExists('purchase_reports');

        if (! Schema::hasTable('purchase_orders') || ! Schema::hasColumn('purchase_orders', 'assigned_to_user_id')) {
            return;
        }

        if ($this->indexExists('purchase_orders', 'purchase_orders_generation_listing_index')) {
            Schema::table('purchase_orders', function (Blueprint $table): void {
                $table->dropIndex('purchase_orders_generation_listing_index');
            });
        }

        $foreignKey = $this->foreignKeyFor('purchase_orders', 'assigned_to_user_id');

        if ($foreignKey) {
            DB::statement("ALTER TABLE `purchase_orders` DROP FOREIGN KEY `{$foreignKey}`");
        }

        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->dropColumn('assigned_to_user_id');
        });

        if (! $this->indexExists('purchase_orders', 'purchase_orders_generation_listing_without_assignee_index')) {
            Schema::table('purchase_orders', function (Blueprint $table): void {
                $table->index(
                    ['branch_id', 'status', 'general_purchase_order_id'],
                    'purchase_orders_generation_listing_without_assignee_index',
                );
            });
        }
    }

    public function down(): void
    {
        // The old reports and the individual-assignment workflow were deliberately retired.
        // Their historical data cannot be reconstructed during a rollback.
    }

    private function indexExists(string $table, string $index): bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $table)
            ->where('index_name', $index)
            ->exists();
    }

    private function foreignKeyFor(string $table, string $column): ?string
    {
        return DB::table('information_schema.key_column_usage')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $table)
            ->where('column_name', $column)
            ->whereNotNull('referenced_table_name')
            ->value('constraint_name');
    }
};
