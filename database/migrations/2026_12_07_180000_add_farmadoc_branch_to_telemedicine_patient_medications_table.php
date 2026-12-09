<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sucursal de Farmadoc (Inventario TDG) desde la que se entrega cada medicamento recetado, y el
 * producto de esa sucursal que eligió el médico. Operaciones descuenta de ahí al entregar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telemedicine_patient_medications', function (Blueprint $table): void {
            if (! Schema::hasColumn('telemedicine_patient_medications', 'farmadoc_branch_id')) {
                $table->unsignedBigInteger('farmadoc_branch_id')->nullable()->after('operation_inventory_id');
                $table->index('farmadoc_branch_id', 'tpm_farmadoc_branch_idx');
            }

            if (! Schema::hasColumn('telemedicine_patient_medications', 'farmadoc_branch_name')) {
                $table->string('farmadoc_branch_name')->nullable()->after('farmadoc_branch_id');
            }

            if (! Schema::hasColumn('telemedicine_patient_medications', 'farmadoc_inventory_id')) {
                $table->unsignedBigInteger('farmadoc_inventory_id')->nullable()->after('farmadoc_branch_name');
            }

            if (! Schema::hasColumn('telemedicine_patient_medications', 'farmadoc_product_id')) {
                $table->unsignedBigInteger('farmadoc_product_id')->nullable()->after('farmadoc_inventory_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('telemedicine_patient_medications', function (Blueprint $table): void {
            if (Schema::hasColumn('telemedicine_patient_medications', 'farmadoc_branch_id')) {
                $table->dropIndex('tpm_farmadoc_branch_idx');
            }

            $columns = array_values(array_filter(
                ['farmadoc_branch_id', 'farmadoc_branch_name', 'farmadoc_inventory_id', 'farmadoc_product_id'],
                fn (string $column): bool => Schema::hasColumn('telemedicine_patient_medications', $column),
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
