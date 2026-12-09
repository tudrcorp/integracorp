<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Link de carga del comprobante de entrega para un tercero (enfermera, secretaria).
 *
 * El médico marca gestión directa y, si no puede cargar la foto, envía este link. El token
 * solo viaja en la URL: aquí se guarda su hash. Cada foto queda en `uploads` con los
 * medicamentos que cubre; la orden se finaliza cuando todos sus medicamentos tienen foto.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('telemedicine_receipt_upload_links')) {
            return;
        }

        Schema::create('telemedicine_receipt_upload_links', function (Blueprint $table): void {
            $table->id();
            $table->char('token_hash', 64)->unique('trul_token_hash_unique');
            $table->unsignedBigInteger('telemedicine_consultation_patient_id')->nullable()->index('trul_consultation_idx');
            $table->unsignedBigInteger('operation_coordination_service_id')->nullable()->index('trul_coordination_idx');
            $table->unsignedBigInteger('telemedicine_case_id')->nullable()->index('trul_case_idx');
            $table->json('order_ids');
            $table->json('medication_ids');
            $table->json('uploads')->nullable()->comment('Fotos cargadas: archivo, medicamentos que cubre, fecha, IP');
            $table->string('recipient_name', 150)->nullable();
            $table->string('recipient_phone', 30)->nullable();
            $table->string('recipient_email', 150)->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->string('created_by_name', 200)->nullable();
            $table->string('status', 20)->default('PENDIENTE')->index('trul_status_idx');
            $table->timestamp('expires_at')->index('trul_expires_idx');
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->timestamp('last_opened_at')->nullable();
            $table->unsignedInteger('resend_count')->default(0);
            $table->timestamp('whatsapp_sent_at')->nullable();
            $table->timestamp('email_sent_at')->nullable();
            $table->text('send_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telemedicine_receipt_upload_links');
    }
};
