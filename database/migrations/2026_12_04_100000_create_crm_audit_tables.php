<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auditoría de Atención WhatsApp (Negocios).
 *
 * - `crm_audit_events`: bitácora de solo agregar. Cada paso de un caso (llegada, asignación, toma,
 *   traspaso, mensaje, recordatorio, devolución, finalización, cierre) con quién, cuándo e IP.
 *   Cada fila queda sellada con una huella encadenada a la anterior (`prev_hash` → `hash`), así
 *   que alterar o borrar una fila rompe la cadena y la verificación lo detecta.
 * - `crm_audit_seals`: el punto hasta donde se selló en cada corrida; detecta filas borradas al final.
 * - `crm_audit_documents`: cada PDF o Excel emitido, con su código de verificación.
 *
 * No toca las tablas de la bandeja.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('crm_audit_events')) {
            Schema::create('crm_audit_events', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('seal_seq')->nullable()->unique();
                $table->string('handoff_id', 32)->index();
                $table->unsignedBigInteger('envelope_id')->nullable()->index();
                $table->string('event', 40);
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('actor_name', 255)->nullable();
                $table->unsignedBigInteger('message_id')->nullable()->index();
                $table->longText('data');
                $table->dateTime('occurred_at', 6);
                $table->string('source', 20)->default('en_vivo');
                $table->string('ip', 45)->nullable();
                $table->string('dedupe_key', 120)->nullable()->unique();
                $table->char('prev_hash', 64)->nullable();
                $table->char('hash', 64)->nullable();
                $table->timestamp('sealed_at')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['handoff_id', 'occurred_at']);
                $table->index(['actor_id', 'occurred_at']);
                $table->index(['event', 'occurred_at']);
                $table->index(['sealed_at', 'id']);
            });
        }

        if (! Schema::hasTable('crm_audit_seals')) {
            Schema::create('crm_audit_seals', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('seq_from');
                $table->unsignedBigInteger('seq_to')->index();
                $table->unsignedInteger('events');
                $table->char('head_hash', 64);
                $table->timestamp('sealed_at');
            });
        }

        if (! Schema::hasTable('crm_audit_documents')) {
            Schema::create('crm_audit_documents', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 20)->unique();
                $table->string('kind', 30);
                $table->string('format', 10);
                $table->string('subject', 255);
                $table->json('scope');
                $table->unsignedBigInteger('seq_to')->nullable();
                $table->char('head_hash', 64)->nullable();
                $table->char('content_hash', 64);
                $table->char('file_hash', 64)->nullable();
                $table->unsignedBigInteger('issued_by')->nullable();
                $table->string('issued_by_name', 255)->nullable();
                $table->string('ip', 45)->nullable();
                $table->timestamp('issued_at');

                $table->index(['kind', 'issued_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_audit_documents');
        Schema::dropIfExists('crm_audit_seals');
        Schema::dropIfExists('crm_audit_events');
    }
};
