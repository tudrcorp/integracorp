<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora inmutable de correcciones a los datos de un paciente de telemedicina: una fila por campo
 * cambiado, con el valor anterior y el nuevo completos, quién, desde dónde y en qué caso. Las filas
 * de un mismo guardado comparten `batch`. Solo se inserta: nunca se edita ni se borra.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('telemedicine_patient_data_changes')) {
            return;
        }

        Schema::create('telemedicine_patient_data_changes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('telemedicine_patient_id');
            $table->unsignedBigInteger('telemedicine_case_id')->nullable();
            $table->uuid('batch');
            $table->string('field', 60);
            $table->string('label', 120);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->string('origin', 120);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name', 255)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['telemedicine_patient_id', 'id'], 'tpdc_patient_idx');
            $table->index('batch', 'tpdc_batch_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telemedicine_patient_data_changes');
    }
};
