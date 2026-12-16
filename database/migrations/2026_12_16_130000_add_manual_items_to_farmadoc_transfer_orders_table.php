<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Productos no catalogados de un Pedido de Medicamentos: el analista los escribe a mano (nombre,
 * principio activo y/o código, con su cantidad) porque no existen en Farmadoc. Son solo informativos:
 * viajan a Farmadoc en el mismo pedido, pero no entran al traslado. Aparte de `items` para que la
 * bitácora de inventario y la comparación con el traslado no los confundan con productos.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('farmadoc_transfer_orders') || Schema::hasColumn('farmadoc_transfer_orders', 'manual_items')) {
            return;
        }

        Schema::table('farmadoc_transfer_orders', function (Blueprint $table): void {
            $table->json('manual_items')->nullable()->after('items');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('farmadoc_transfer_orders') || ! Schema::hasColumn('farmadoc_transfer_orders', 'manual_items')) {
            return;
        }

        Schema::table('farmadoc_transfer_orders', function (Blueprint $table): void {
            $table->dropColumn('manual_items');
        });
    }
};
