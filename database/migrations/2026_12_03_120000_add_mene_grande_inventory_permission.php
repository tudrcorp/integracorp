<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permiso de menú «Inventario MENE GRANDE» (Operaciones → INVENTARIO DIAGNOMOVIL): existencias de la
 * sucursal MENE GRANDE - MAPFRE TDG leídas del API de Farmadoc, sin costos.
 */
return new class extends Migration
{
    private const PERMISSION_SLUG = 'inventario-mene-grande';

    private const PERMISSION_MODULE = 'OPERACIONES';

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $exists = DB::table('permissions')
            ->where('slug', self::PERMISSION_SLUG)
            ->where('module', self::PERMISSION_MODULE)
            ->exists();

        if (! $exists) {
            DB::table('permissions')->insert([
                'name' => 'Inventario MENE GRANDE',
                'slug' => self::PERMISSION_SLUG,
                'module' => self::PERMISSION_MODULE,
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

        $permissionIds = DB::table('permissions')
            ->where('slug', self::PERMISSION_SLUG)
            ->where('module', self::PERMISSION_MODULE)
            ->pluck('id');

        if ($permissionIds->isEmpty()) {
            return;
        }

        if (Schema::hasTable('user_permissions')) {
            DB::table('user_permissions')->whereIn('permission_id', $permissionIds)->delete();
        }

        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
    }
};
