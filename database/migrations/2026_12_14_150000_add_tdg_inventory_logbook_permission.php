<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permiso «Bitácora de inventario TDG»: ver la historia de cada medicamento de Inventario TDG
 * (con nombres de pacientes y comprobantes de entrega) y exportarla en PDF. Solo datos: no crea
 * tablas. Idempotente.
 */
return new class extends Migration
{
    private const SLUG = 'bitacora-inventario-tdg';

    private const MODULE = 'OPERACIONES';

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $exists = DB::table('permissions')->where('slug', self::SLUG)->where('module', self::MODULE)->exists();

        if (! $exists) {
            DB::table('permissions')->insert([
                'name' => 'Inventario TDG: ver la bitácora de cada medicamento (recetas, entregas con paciente y comprobante, traslados, pedidos, ajustes, kardex de Farmadoc) y exportarla en PDF',
                'slug' => self::SLUG,
                'module' => self::MODULE,
                'created_by' => 'system',
                'updated_by' => 'system',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $ids = DB::table('permissions')->where('slug', self::SLUG)->where('module', self::MODULE)->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        if (Schema::hasTable('user_permissions')) {
            DB::table('user_permissions')->whereIn('permission_id', $ids)->delete();
        }

        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
