<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anulación de cuentas por pagar (Operaciones). La cuenta no se borra: queda con estatus
 * «ANULADA», quién, cuándo, por qué y el estatus que tenía (para poder revertir). Cada anulación
 * y cada reversión quedan además en `operation_accounts_payable_annulments`.
 * Aditiva e idempotente: se aplica con `--path`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operation_accounts_payables') && ! Schema::hasColumn('operation_accounts_payables', 'annulled_at')) {
            Schema::table('operation_accounts_payables', function (Blueprint $table): void {
                $table->timestamp('annulled_at')->nullable()->after('observations');
                $table->unsignedBigInteger('annulled_by_id')->nullable()->after('annulled_at');
                $table->string('annulled_by_name')->nullable()->after('annulled_by_id');
                $table->text('annulment_reason')->nullable()->after('annulled_by_name');
                $table->string('status_before_annulment', 30)->nullable()->after('annulment_reason');
            });
        }

        if (! Schema::hasTable('operation_accounts_payable_annulments')) {
            Schema::create('operation_accounts_payable_annulments', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('operation_accounts_payable_id');
                $table->string('action', 12)->comment('anular | revertir');
                $table->string('status_before', 30)->nullable();
                $table->string('status_after', 30)->nullable();
                $table->text('reason');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('user_name')->nullable();
                $table->string('ip', 45)->nullable();
                $table->timestamps();

                $table->index(['operation_accounts_payable_id', 'id'], 'oapa_payable_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_accounts_payable_annulments');

        if (Schema::hasTable('operation_accounts_payables') && Schema::hasColumn('operation_accounts_payables', 'annulled_at')) {
            Schema::table('operation_accounts_payables', function (Blueprint $table): void {
                $table->dropColumn(['annulled_at', 'annulled_by_id', 'annulled_by_name', 'annulment_reason', 'status_before_annulment']);
            });
        }
    }
};
