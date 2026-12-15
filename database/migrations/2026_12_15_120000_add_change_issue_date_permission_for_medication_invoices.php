<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permiso de Operaciones → Facturas a pacientes → «Cambiar fecha de emisión» (masivo): solo facturas
 * pendientes por cobrar con N.º de siniestro; recalcula los Bs. con la tasa BCV de la fecha. Sin
 * cambios de esquema.
 *
 * Idempotente (aplicar con --path).
 */
return new class extends Migration
{
    private const PERMISSION = 'cambiar-fecha-emision-factura-medicamentos';

    public function up(): void
    {
        if (Schema::hasTable('permissions') && ! DB::table('permissions')->where('slug', self::PERMISSION)->exists()) {
            DB::table('permissions')->insert([
                'name' => 'Facturas a pacientes: cambiar la fecha de emisión (pendientes por cobrar con N.º de siniestro; recalcula los Bs.), una o varias',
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
    }
};
