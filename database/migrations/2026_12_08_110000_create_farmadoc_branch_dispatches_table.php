<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Descuentos en el Inventario TDG (Farmadoc) por la entrega de medicamentos: uno por orden de
 * servicio y sucursal. Se crea al finalizar la orden con el comprobante y se envía en cola; si
 * Farmadoc no responde queda pendiente y se reintenta (la referencia evita descontar dos veces).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('farmadoc_branch_dispatches')) {
            Schema::create('farmadoc_branch_dispatches', function (Blueprint $table): void {
                $table->id();
                $table->string('reference', 80)->unique('fbd_reference_unique');
                $table->foreignId('operation_service_order_id')->index('fbd_order_idx');
                $table->foreignId('operation_coordination_service_id')->nullable()->index('fbd_coordination_idx');
                $table->unsignedBigInteger('farmadoc_branch_id');
                $table->string('farmadoc_branch_name')->nullable();
                $table->string('status', 20)->default('PENDIENTE')->index('fbd_status_idx');
                $table->json('lines');
                $table->json('result')->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->timestamp('applied_at')->nullable();
                $table->string('requested_by')->nullable();
                $table->timestamps();
            });
        }

        Schema::table('telemedicine_inventory_shortages', function (Blueprint $table): void {
            if (! Schema::hasColumn('telemedicine_inventory_shortages', 'origin')) {
                $table->string('origin', 20)->default('RECETA')->after('reason')->index('tis_origin_idx');
                $table->foreignId('operation_service_order_id')->nullable()->after('telemedicine_patient_medication_id')->index('tis_order_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('telemedicine_inventory_shortages', function (Blueprint $table): void {
            if (Schema::hasColumn('telemedicine_inventory_shortages', 'origin')) {
                $table->dropIndex('tis_origin_idx');
                $table->dropIndex('tis_order_idx');
                $table->dropColumn(['origin', 'operation_service_order_id']);
            }
        });

        Schema::dropIfExists('farmadoc_branch_dispatches');
    }
};
