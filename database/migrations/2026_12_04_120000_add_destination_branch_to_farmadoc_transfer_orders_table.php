<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sucursal de Farmadoc a la que va cada Pedido de Medicamentos (la elige el analista). Los pedidos
     * anteriores iban todos a MENE GRANDE: se les deja ese nombre y el id se completa con la próxima
     * consulta a Farmadoc.
     */
    public function up(): void
    {
        if (! Schema::hasTable('farmadoc_transfer_orders')) {
            return;
        }

        Schema::table('farmadoc_transfer_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('farmadoc_transfer_orders', 'destination_branch_id')) {
                $table->unsignedBigInteger('destination_branch_id')->nullable()->after('notes')->comment('Id de la sucursal destino en Farmadoc');
                $table->index('destination_branch_id', 'farmadoc_transfer_orders_destination_idx');
            }

            if (! Schema::hasColumn('farmadoc_transfer_orders', 'destination_branch_name')) {
                $table->string('destination_branch_name', 255)->nullable()->after('destination_branch_id')->comment('Nombre de la sucursal destino al crear el pedido');
            }
        });

        DB::table('farmadoc_transfer_orders')
            ->whereNull('destination_branch_name')
            ->update(['destination_branch_name' => 'MENE GRANDE - MAPFRE TDG']);
    }

    public function down(): void
    {
        if (! Schema::hasTable('farmadoc_transfer_orders')) {
            return;
        }

        Schema::table('farmadoc_transfer_orders', function (Blueprint $table): void {
            if (Schema::hasColumn('farmadoc_transfer_orders', 'destination_branch_id')) {
                $table->dropIndex('farmadoc_transfer_orders_destination_idx');
                $table->dropColumn('destination_branch_id');
            }

            if (Schema::hasColumn('farmadoc_transfer_orders', 'destination_branch_name')) {
                $table->dropColumn('destination_branch_name');
            }
        });
    }
};
