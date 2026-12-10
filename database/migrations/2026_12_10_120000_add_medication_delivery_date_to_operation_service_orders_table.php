<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Órdenes de medicamentos: fecha en que el paciente recibió el medicamento (la indica el analista
 * al finalizar) y cuándo y quién la registró en el sistema.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('operation_service_orders')) {
            return;
        }

        Schema::table('operation_service_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('operation_service_orders', 'medication_delivered_on')) {
                $table->date('medication_delivered_on')->nullable()->after('uploaded_documents');
            }

            if (! Schema::hasColumn('operation_service_orders', 'medication_delivery_registered_at')) {
                $table->timestamp('medication_delivery_registered_at')->nullable()->after('medication_delivered_on');
            }

            if (! Schema::hasColumn('operation_service_orders', 'medication_delivery_registered_by')) {
                $table->string('medication_delivery_registered_by')->nullable()->after('medication_delivery_registered_at');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('operation_service_orders')) {
            return;
        }

        Schema::table('operation_service_orders', function (Blueprint $table): void {
            foreach (['medication_delivery_registered_by', 'medication_delivery_registered_at', 'medication_delivered_on'] as $column) {
                if (Schema::hasColumn('operation_service_orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
