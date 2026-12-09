<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Personas a las que cada médico envía el link del comprobante (enfermera, secretaria). Se guardan
 * al usarlas para que la próxima vez solo se elijan de la lista. Son del médico, no compartidas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('telemedicine_receipt_contacts')) {
            return;
        }

        Schema::create('telemedicine_receipt_contacts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index('trc_user_idx');
            $table->string('name', 150)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->unsignedInteger('use_count')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'phone', 'email'], 'trc_user_contact_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telemedicine_receipt_contacts');
    }
};
