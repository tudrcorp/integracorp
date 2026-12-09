<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gestión directa: el médico entrega en la consulta un medicamento cubierto del Inventario TDG.
 * El descuento en Farmadoc ya no nace siempre de una orden de servicio, sino también de la consulta.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('farmadoc_branch_dispatches')) {
            return;
        }

        Schema::table('farmadoc_branch_dispatches', function (Blueprint $table): void {
            $table->unsignedBigInteger('operation_service_order_id')->nullable()->change();

            if (! Schema::hasColumn('farmadoc_branch_dispatches', 'origin')) {
                $table->string('origin', 20)->default('ORDEN')->after('reference')->index('fbd_origin_idx');
            }

            if (! Schema::hasColumn('farmadoc_branch_dispatches', 'telemedicine_consultation_patient_id')) {
                $table->unsignedBigInteger('telemedicine_consultation_patient_id')->nullable()->after('operation_coordination_service_id')->index('fbd_consultation_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('farmadoc_branch_dispatches')) {
            return;
        }

        Schema::table('farmadoc_branch_dispatches', function (Blueprint $table): void {
            if (Schema::hasColumn('farmadoc_branch_dispatches', 'telemedicine_consultation_patient_id')) {
                $table->dropIndex('fbd_consultation_idx');
                $table->dropColumn('telemedicine_consultation_patient_id');
            }

            if (Schema::hasColumn('farmadoc_branch_dispatches', 'origin')) {
                $table->dropIndex('fbd_origin_idx');
                $table->dropColumn('origin');
            }
        });
    }
};
