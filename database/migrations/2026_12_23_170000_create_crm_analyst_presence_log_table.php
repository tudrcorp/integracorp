<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historial de estados del analista en Atención WhatsApp (disponible, ocupado, ausente, desconectado):
 * cada tramo con su inicio y su fin, para medir horas por estado y casos por hora conectada.
 * Solo se agrega; un tramo abierto se cierra al cambiar de estado o al reconectarse.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('crm_analyst_presence_log')) {
            return;
        }

        Schema::create('crm_analyst_presence_log', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 16);
            $table->string('source', 16)->default('manual')->comment('manual, aviso, conexion, sistema');
            $table->dateTime('started_at', 3);
            $table->dateTime('ended_at', 3)->nullable();
            $table->dateTime('created_at', 3)->useCurrent();

            $table->index(['user_id', 'started_at'], 'crm_presence_log_user_idx');
            $table->index(['user_id', 'ended_at'], 'crm_presence_log_open_idx');
            $table->index('started_at', 'crm_presence_log_started_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_analyst_presence_log');
    }
};
