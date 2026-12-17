<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proveedor externo (escrito a mano) en la cotización, igual que en la orden de servicio: al cambiar el
 * proveedor de la orden a uno externo, su cotización lo refleja en lugar de quedar sin proveedor.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('operation_quote_generators', 'supplier_external')) {
            return;
        }

        Schema::table('operation_quote_generators', function (Blueprint $table): void {
            $table->string('supplier_external', 255)->nullable()->after('supplier_id');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('operation_quote_generators', 'supplier_external')) {
            Schema::table('operation_quote_generators', function (Blueprint $table): void {
                $table->dropColumn('supplier_external');
            });
        }
    }
};
