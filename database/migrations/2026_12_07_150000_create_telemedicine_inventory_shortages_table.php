<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fallas de inventario: medicamentos que el médico receta en la consulta de telemedicina
 * y que no están en el inventario TDG (agregados a mano) o están sin existencia suficiente.
 * Guarda una foto del momento (nombres, existencia, almacén) para que la traza no cambie.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('telemedicine_inventory_shortages')) {
            return;
        }

        Schema::create('telemedicine_inventory_shortages', function (Blueprint $table): void {
            $table->id();
            $table->string('medicine');
            $table->string('reason', 30)->index('tis_reason_idx');
            $table->boolean('is_covered')->default(false);
            $table->foreignId('operation_inventory_id')->nullable()->index('tis_inventory_idx');
            $table->integer('existence')->nullable();
            $table->unsignedInteger('requested_quantity')->nullable();
            $table->string('warehouse', 100)->nullable();
            $table->foreignId('telemedicine_case_id')->nullable()->index('tis_case_idx');
            $table->string('case_code', 50)->nullable();
            $table->foreignId('telemedicine_patient_id')->nullable()->index('tis_patient_idx');
            $table->string('patient_name')->nullable();
            $table->string('patient_identification', 50)->nullable();
            $table->foreignId('telemedicine_doctor_id')->nullable()->index('tis_doctor_idx');
            $table->string('doctor_name')->nullable();
            $table->foreignId('telemedicine_consultation_patient_id')->nullable()->index('tis_consultation_idx');
            $table->foreignId('telemedicine_patient_medication_id')->nullable()->index('tis_medication_idx');
            $table->string('status', 20)->default('PENDIENTE')->index('tis_status_idx');
            $table->foreignId('reviewed_by_user_id')->nullable();
            $table->string('reviewed_by_name')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->string('created_by')->nullable();
            $table->timestamps();

            $table->index('created_at', 'tis_created_at_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telemedicine_inventory_shortages');
    }
};
