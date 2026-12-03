<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pedidos de reposición para la sucursal MENE GRANDE de Farmadoc (Operaciones → INVENTARIO
 * DIAGNOMOVIL). Farmadoc los surte con un traslado desde Las Delicias que el analista aprueba aquí.
 * Tabla propia: no comparte estados ni seguimiento con «Pedidos a Farmadoc».
 */
return new class extends Migration
{
    private const PERMISSION_SLUG = 'pedidos-mene-grande';

    private const PERMISSION_MODULE = 'OPERACIONES';

    public function up(): void
    {
        if (! Schema::hasTable('farmadoc_transfer_orders')) {
            Schema::create('farmadoc_transfer_orders', function (Blueprint $table): void {
                $table->id();
                $table->string('order_number', 50)->unique('fto_order_number_unique');
                $table->string('status', 20)->index('fto_status_idx');
                $table->json('items');
                $table->unsignedInteger('items_count')->default(0);
                $table->decimal('units_count', 14, 3)->default(0);
                $table->unsignedInteger('items_without_stock')->default(0);
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('farmadoc_order_id')->nullable();
                $table->string('service_order_number', 60)->nullable();
                $table->string('transfer_code', 60)->nullable();
                $table->string('transfer_status', 30)->nullable();
                $table->char('transfer_fingerprint', 64)->nullable();
                $table->json('transfer_lines')->nullable();
                $table->text('difference_note')->nullable();
                $table->timestamp('difference_reported_at')->nullable();
                $table->string('difference_reported_by')->nullable();
                $table->boolean('difference_current')->default(false);
                $table->timestamp('transfer_in_progress_at')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('approved_by_user_id')->nullable()->index('fto_approved_by_idx');
                $table->string('approved_by_name')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('farmadoc_updated_at')->nullable();
                $table->timestamp('status_checked_at')->nullable();
                $table->string('status_check_error', 500)->nullable();
                $table->foreignId('created_by_user_id')->nullable()->index('fto_created_by_idx');
                $table->string('created_by_name')->nullable();
                $table->timestamps();
                $table->index('created_at', 'fto_created_at_idx');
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
                'name' => 'Pedidos MENE GRANDE',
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
        Schema::dropIfExists('farmadoc_transfer_orders');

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
