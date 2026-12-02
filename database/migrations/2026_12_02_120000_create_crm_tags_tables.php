<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etiquetas de Atención WhatsApp: el SUPERADMIN arma el catálogo (nombre y color) y los analistas
 * las ponen a los casos para ubicarlos rápido. Borrar una etiqueta la quita de todos los casos.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('crm_tags')) {
            Schema::create('crm_tags', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 40)->unique('crm_tags_name_unique');
                $table->string('color', 20)->default('gray');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('crm_handoff_envelope_tag')) {
            Schema::create('crm_handoff_envelope_tag', function (Blueprint $table): void {
                $table->foreignId('crm_handoff_envelope_id')->constrained('crm_handoff_envelopes')->cascadeOnDelete();
                $table->foreignId('crm_tag_id')->constrained('crm_tags')->cascadeOnDelete();
                $table->unsignedBigInteger('tagged_by')->nullable();
                $table->timestamps();

                $table->primary(['crm_handoff_envelope_id', 'crm_tag_id'], 'crm_envelope_tag_primary');
                $table->index('crm_tag_id', 'crm_envelope_tag_tag_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_handoff_envelope_tag');
        Schema::dropIfExists('crm_tags');
    }
};
