<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vigencia de las órdenes de servicio según el tipo de servicio.
 *
 * - Parámetros: medicamentos con su propio plazo (8 días); `validity_days` queda para
 *   laboratorios, estudios y especialistas (10 días).
 * - Cada orden guarda al crearse el plazo que le tocó: cambiar los parámetros después no
 *   adelanta ni atrasa órdenes ya emitidas. Las órdenes anteriores quedan en NULL y siguen
 *   con la regla anterior (los días de `validity_days`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operation_service_order_settings') && ! Schema::hasColumn('operation_service_order_settings', 'medication_validity_days')) {
            Schema::table('operation_service_order_settings', function (Blueprint $table): void {
                $table->unsignedSmallInteger('medication_validity_days')->default(8)->after('validity_days');
            });
        }

        if (Schema::hasTable('operation_service_orders') && ! Schema::hasColumn('operation_service_orders', 'validity_days')) {
            Schema::table('operation_service_orders', function (Blueprint $table): void {
                $table->unsignedSmallInteger('validity_days')->nullable()->after('approved_at')
                    ->comment('Días de vigencia fijados al crear la orden; NULL = orden anterior (regla general)');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('operation_service_orders') && Schema::hasColumn('operation_service_orders', 'validity_days')) {
            Schema::table('operation_service_orders', function (Blueprint $table): void {
                $table->dropColumn('validity_days');
            });
        }

        if (Schema::hasTable('operation_service_order_settings') && Schema::hasColumn('operation_service_order_settings', 'medication_validity_days')) {
            Schema::table('operation_service_order_settings', function (Blueprint $table): void {
                $table->dropColumn('medication_validity_days');
            });
        }
    }
};
