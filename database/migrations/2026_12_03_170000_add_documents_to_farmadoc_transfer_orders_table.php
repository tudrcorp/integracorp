<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notas de entrega y de recibido que emite Farmadoc para cada pedido de MENE GRANDE. Se guardan
 * tal como llegan (foto fija de cada nota) para mostrarlas e imprimirlas sin consultar a Farmadoc.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('farmadoc_transfer_orders') && ! Schema::hasColumn('farmadoc_transfer_orders', 'documents')) {
            Schema::table('farmadoc_transfer_orders', function (Blueprint $table): void {
                $table->json('documents')->nullable()->after('transfer_lines');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('farmadoc_transfer_orders') && Schema::hasColumn('farmadoc_transfer_orders', 'documents')) {
            Schema::table('farmadoc_transfer_orders', function (Blueprint $table): void {
                $table->dropColumn('documents');
            });
        }
    }
};
