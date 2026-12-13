<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ajustes de inventario de sucursales TDG de Farmadoc hechos por los analistas de Operaciones
 * (Ajustes de Inventario). Farmadoc los aplica al instante; aquí queda el registro para auditoría:
 * quién, en qué sucursal, motivo y explicación, lo pedido y la existencia antes y después que
 * informa Farmadoc. El número (AJ-…) es la llave de idempotencia con Farmadoc.
 */
return new class extends Migration
{
    private const PERMISSION_SLUG = 'ajustes-inventario-tdg';

    private const PERMISSION_MODULE = 'OPERACIONES';

    public function up(): void
    {
        if (! Schema::hasTable('farmadoc_inventory_adjustments')) {
            Schema::create('farmadoc_inventory_adjustments', function (Blueprint $table): void {
                $table->id();
                $table->string('adjustment_number', 50)->unique('fia_adjustment_number_unique');
                $table->string('status', 20)->index('fia_status_idx');
                $table->unsignedBigInteger('branch_id')->index('fia_branch_idx');
                $table->string('branch_name');
                $table->string('direction', 12);
                $table->string('reason', 60);
                $table->string('reason_label', 120);
                $table->text('notes');
                $table->json('items');
                $table->unsignedInteger('items_count')->default(0);
                $table->decimal('units_count', 14, 3)->default(0);
                $table->json('result_lines')->nullable();
                $table->timestamp('applied_at')->nullable();
                $table->json('events')->nullable();
                $table->string('error', 500)->nullable();
                $table->foreignId('created_by_user_id')->nullable()->index('fia_created_by_idx');
                $table->string('created_by_name')->nullable();
                $table->timestamps();
                $table->index('created_at', 'fia_created_at_idx');
            });
        }

        if (! Schema::hasTable('permissions')) {
            return;
        }

        $exists = DB::table('permissions')
            ->where('slug', self::PERMISSION_SLUG)
            ->where('module', self::PERMISSION_MODULE)
            ->exists();

        if (! $exists) {
            DB::table('permissions')->insert([
                'name' => 'Ajustes de inventario TDG',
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
        Schema::dropIfExists('farmadoc_inventory_adjustments');

        if (! Schema::hasTable('permissions')) {
            return;
        }

        $ids = DB::table('permissions')
            ->where('slug', self::PERMISSION_SLUG)
            ->where('module', self::PERMISSION_MODULE)
            ->pluck('id');

        if ($ids->isNotEmpty()) {
            if (Schema::hasTable('user_permissions')) {
                DB::table('user_permissions')->whereIn('permission_id', $ids)->delete();
            }

            DB::table('permissions')->whereIn('id', $ids)->delete();
        }
    }
};
