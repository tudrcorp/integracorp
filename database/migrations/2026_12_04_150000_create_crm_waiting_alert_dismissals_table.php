<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modal roja de Atención WhatsApp: el analista que decide no atender un caso deja de verlo en la
 * modal, con una razón obligatoria. Una fila por analista y caso; no cambia el caso ni lo que ven
 * los demás. Sirve al supervisor para revisar quién descartó qué y por qué.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('crm_waiting_alert_dismissals')) {
            return;
        }

        Schema::create('crm_waiting_alert_dismissals', function (Blueprint $table): void {
            $table->id();
            $table->string('handoff_id', 32);
            $table->unsignedBigInteger('user_id');
            $table->string('user_name', 255)->nullable()->comment('Nombre del analista al descartar');
            $table->string('case_kind', 12)->comment('untaken o relay: cómo estaba el caso al descartarlo');
            $table->unsignedBigInteger('owner_user_id')->nullable()->comment('Quién tenía el caso, si estaba tomado');
            $table->text('reason');
            $table->timestamps();

            $table->unique(['handoff_id', 'user_id'], 'crm_wa_dismissals_case_user_unique');
            $table->index(['user_id', 'created_at'], 'crm_wa_dismissals_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_waiting_alert_dismissals');
    }
};
