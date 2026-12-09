<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facturas a pacientes: la tabla ordena por fecha de emisión (más recientes primero) y el
 * reporte filtra por rango de emisión. El índice existente (status, issued_at) solo sirve con
 * filtro de estado; este cubre el orden por defecto y el rango de fechas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('operation_medication_invoices') || $this->hasIndex('omi_issued_at_idx')) {
            return;
        }

        Schema::table('operation_medication_invoices', function (Blueprint $table): void {
            $table->index('issued_at', 'omi_issued_at_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('operation_medication_invoices') || ! $this->hasIndex('omi_issued_at_idx')) {
            return;
        }

        Schema::table('operation_medication_invoices', function (Blueprint $table): void {
            $table->dropIndex('omi_issued_at_idx');
        });
    }

    private function hasIndex(string $name): bool
    {
        return collect(DB::select('SHOW INDEX FROM `operation_medication_invoices`'))->contains(fn (object $index): bool => $index->Key_name === $name);
    }
};
