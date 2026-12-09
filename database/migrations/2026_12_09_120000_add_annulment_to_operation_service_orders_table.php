<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anulación reversible de órdenes de servicio.
 *
 * Al anular se guarda una foto de lo que se cambió (estado de la orden, de sus ítems
 * clínicos y de sus cuentas por cobrar) para que el reverso restaure exactamente eso
 * y solo si nada cambió desde entonces. Al revertir se limpian estas columnas; la
 * historia completa queda en la traza de la orden.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('operation_service_orders') || Schema::hasColumn('operation_service_orders', 'annulled_at')) {
            return;
        }

        Schema::table('operation_service_orders', function (Blueprint $table): void {
            $table->timestamp('annulled_at')->nullable()->after('validity_days')->index('oso_annulled_at_idx');
            $table->string('annulled_by', 200)->nullable()->after('annulled_at');
            $table->text('annulment_reason')->nullable()->after('annulled_by');
            $table->json('annulment_snapshot')->nullable()->after('annulment_reason')
                ->comment('Estados previos a la anulación (orden, ítems, cuentas por cobrar) para el reverso');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('operation_service_orders') || ! Schema::hasColumn('operation_service_orders', 'annulled_at')) {
            return;
        }

        Schema::table('operation_service_orders', function (Blueprint $table): void {
            $table->dropIndex('oso_annulled_at_idx');
            $table->dropColumn(['annulled_at', 'annulled_by', 'annulment_reason', 'annulment_snapshot']);
        });
    }
};
