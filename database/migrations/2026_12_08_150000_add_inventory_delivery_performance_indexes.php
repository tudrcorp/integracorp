<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índices para las entregas del Inventario TDG con alto volumen de pacientes:
 * - cotización por orden (pantalla de descuentos, número de cotización al descontar, factura);
 * - número de orden (reserva del número y búsquedas);
 * - descuentos por sucursal y fecha (filtros de «Descuentos Inventario TDG»).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operation_quote_generators') && ! Schema::hasIndex('operation_quote_generators', 'oqg_service_order_idx')) {
            Schema::table('operation_quote_generators', function (Blueprint $table): void {
                $table->index('operation_service_order_id', 'oqg_service_order_idx');
            });
        }

        if (Schema::hasTable('operation_service_orders') && ! Schema::hasIndex('operation_service_orders', 'oso_order_number_idx')) {
            Schema::table('operation_service_orders', function (Blueprint $table): void {
                $table->index('order_number', 'oso_order_number_idx');
            });
        }

        if (Schema::hasTable('farmadoc_branch_dispatches') && ! Schema::hasIndex('farmadoc_branch_dispatches', 'fbd_branch_created_idx')) {
            Schema::table('farmadoc_branch_dispatches', function (Blueprint $table): void {
                $table->index(['farmadoc_branch_id', 'created_at'], 'fbd_branch_created_idx');
            });
        }
    }

    public function down(): void
    {
        foreach ([
            'operation_quote_generators' => 'oqg_service_order_idx',
            'operation_service_orders' => 'oso_order_number_idx',
            'farmadoc_branch_dispatches' => 'fbd_branch_created_idx',
        ] as $tableName => $index) {
            if (Schema::hasTable($tableName) && Schema::hasIndex($tableName, $index)) {
                Schema::table($tableName, function (Blueprint $table) use ($index): void {
                    $table->dropIndex($index);
                });
            }
        }
    }
};
