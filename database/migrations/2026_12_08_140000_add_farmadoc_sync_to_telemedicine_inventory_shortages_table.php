<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fallas de inventario sincronizadas con Farmadoc («Fallas de existencia» de farmasysdoc).
 * Cada falla de una sucursal de Farmadoc se envía en cola al registrarse y al revisarse; aquí queda
 * la sucursal y el producto de Farmadoc, y el estado del envío (para reintentar y auditar).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('telemedicine_inventory_shortages')) {
            return;
        }

        Schema::table('telemedicine_inventory_shortages', function (Blueprint $table): void {
            if (! Schema::hasColumn('telemedicine_inventory_shortages', 'farmadoc_branch_id')) {
                $table->unsignedBigInteger('farmadoc_branch_id')->nullable()->after('warehouse')->index('tis_fd_branch_idx');
                $table->unsignedBigInteger('farmadoc_inventory_id')->nullable()->after('farmadoc_branch_id');
                $table->unsignedBigInteger('farmadoc_product_id')->nullable()->after('farmadoc_inventory_id');
                $table->string('farmadoc_sync_status', 20)->nullable()->after('farmadoc_product_id')->index('tis_fd_sync_idx');
                $table->unsignedInteger('farmadoc_sync_attempts')->default(0)->after('farmadoc_sync_status');
                $table->timestamp('farmadoc_synced_at')->nullable()->after('farmadoc_sync_attempts');
                $table->unsignedBigInteger('farmadoc_failure_id')->nullable()->after('farmadoc_synced_at');
                $table->text('farmadoc_sync_error')->nullable()->after('farmadoc_failure_id');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('telemedicine_inventory_shortages') || ! Schema::hasColumn('telemedicine_inventory_shortages', 'farmadoc_branch_id')) {
            return;
        }

        Schema::table('telemedicine_inventory_shortages', function (Blueprint $table): void {
            $table->dropIndex('tis_fd_branch_idx');
            $table->dropIndex('tis_fd_sync_idx');
            $table->dropColumn([
                'farmadoc_branch_id', 'farmadoc_inventory_id', 'farmadoc_product_id', 'farmadoc_sync_status',
                'farmadoc_sync_attempts', 'farmadoc_synced_at', 'farmadoc_failure_id', 'farmadoc_sync_error',
            ]);
        });
    }
};
