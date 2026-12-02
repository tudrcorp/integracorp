<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Estado «Facturada» de las facturas a pacientes: ya se le emitió la factura al cliente o a la empresa
 * y falta cobrarla. El estado vive en `status` (texto); aquí se guarda cuándo y quién la marcó, para
 * que al deshacer un pago vuelva a «Facturada» y no a «Pendiente por cobrar». Agrega además el permiso
 * para marcarla una por una.
 *
 * Aditiva e idempotente (aplicar con --path).
 */
return new class extends Migration
{
    private const PERMISSION = 'marcar-facturada-factura-medicamentos';

    public function up(): void
    {
        if (Schema::hasTable('operation_medication_invoices')) {
            if (! Schema::hasColumn('operation_medication_invoices', 'invoiced_at')) {
                Schema::table('operation_medication_invoices', function (Blueprint $table): void {
                    $table->timestamp('invoiced_at')->nullable()->after('status');
                });
            }

            if (! Schema::hasColumn('operation_medication_invoices', 'invoiced_by_name')) {
                Schema::table('operation_medication_invoices', function (Blueprint $table): void {
                    $table->string('invoiced_by_name', 120)->nullable()->after('invoiced_at');
                });
            }
        }

        if (Schema::hasTable('permissions') && ! DB::table('permissions')->where('slug', self::PERMISSION)->exists()) {
            DB::table('permissions')->insert([
                'name' => 'Facturas a pacientes: marcar como facturada o quitar la marca (exige el N.º de factura)',
                'slug' => self::PERMISSION,
                'module' => 'OPERACIONES',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->where('slug', self::PERMISSION)->delete();
        }

        if (Schema::hasTable('operation_medication_invoices')) {
            foreach (['invoiced_by_name', 'invoiced_at'] as $column) {
                if (Schema::hasColumn('operation_medication_invoices', $column)) {
                    Schema::table('operation_medication_invoices', fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
    }
};
