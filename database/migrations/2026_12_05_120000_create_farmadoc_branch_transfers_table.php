<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Traslados de inventario entre sucursales TDG de Farmadoc solicitados por los analistas de
 * Operaciones (Inventario TDG). Los aprueba Farmadoc; aquí queda el registro para auditoría: quién lo
 * pidió, qué se pidió con el disponible de ese momento, y cada cambio de estado que reporta Farmadoc.
 * Tabla propia: no comparte estados ni flujo con los Pedidos de Medicamentos.
 */
return new class extends Migration
{
    private const PERMISSION_SLUG = 'traslados-inventario-tdg';

    private const PERMISSION_MODULE = 'OPERACIONES';

    public function up(): void
    {
        if (! Schema::hasTable('farmadoc_branch_transfers')) {
            Schema::create('farmadoc_branch_transfers', function (Blueprint $table): void {
                $table->id();
                $table->string('transfer_number', 50)->unique('fbt_transfer_number_unique');
                $table->string('status', 20)->index('fbt_status_idx');
                $table->unsignedBigInteger('origin_branch_id')->index('fbt_origin_idx');
                $table->string('origin_branch_name');
                $table->unsignedBigInteger('destination_branch_id')->index('fbt_destination_idx');
                $table->string('destination_branch_name');
                $table->json('items');
                $table->unsignedInteger('items_count')->default(0);
                $table->decimal('units_count', 14, 3)->default(0);
                $table->text('notes')->nullable();
                $table->string('transfer_code', 60)->nullable();
                $table->json('transfer_lines')->nullable();
                $table->timestamp('in_progress_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->string('completed_by')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancelled_by')->nullable();
                $table->json('events')->nullable();
                $table->timestamp('farmadoc_updated_at')->nullable();
                $table->timestamp('status_checked_at')->nullable();
                $table->string('status_check_error', 500)->nullable();
                $table->foreignId('created_by_user_id')->nullable()->index('fbt_created_by_idx');
                $table->string('created_by_name')->nullable();
                $table->timestamps();
                $table->index('created_at', 'fbt_created_at_idx');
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
                'name' => 'Traslados entre sucursales TDG',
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
        Schema::dropIfExists('farmadoc_branch_transfers');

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
