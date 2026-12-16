<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un pedido solo con productos no catalogados no lleva traslado: Farmadoc lo marca como atendido (quién,
 * cuándo y cómo). Se guarda para mostrarlo y para no esperar notas de entrega que nunca llegarán.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('farmadoc_transfer_orders') || Schema::hasColumn('farmadoc_transfer_orders', 'manual_resolution')) {
            return;
        }

        Schema::table('farmadoc_transfer_orders', function (Blueprint $table): void {
            $table->json('manual_resolution')->nullable()->after('manual_items');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('farmadoc_transfer_orders', 'manual_resolution')) {
            Schema::table('farmadoc_transfer_orders', function (Blueprint $table): void {
                $table->dropColumn('manual_resolution');
            });
        }
    }
};
