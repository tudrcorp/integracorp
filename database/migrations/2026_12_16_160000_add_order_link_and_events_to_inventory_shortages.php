<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fallas de inventario → Pedido de Medicamentos, con traza para auditoría.
 *
 * - `telemedicine_inventory_shortages.farmadoc_transfer_order_id`: pedido (MG-…) al que se agregó la
 *   falla; una falla va a un solo pedido. `added_to_order_at/by`: cuándo y quién.
 * - `telemedicine_inventory_shortage_events`: bitácora inmutable de cada falla (revisión, asociación a
 *   un pedido, carga a un pedido nuevo, envío). Solo se inserta: nunca se edita ni se borra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telemedicine_inventory_shortages', function (Blueprint $table): void {
            if (! Schema::hasColumn('telemedicine_inventory_shortages', 'farmadoc_transfer_order_id')) {
                $table->unsignedBigInteger('farmadoc_transfer_order_id')->nullable()->after('operation_service_order_id');
                $table->timestamp('added_to_order_at')->nullable()->after('farmadoc_transfer_order_id');
                $table->string('added_to_order_by', 255)->nullable()->after('added_to_order_at');
                $table->index('farmadoc_transfer_order_id', 'tis_farmadoc_transfer_order_idx');
            }
        });

        if (! Schema::hasTable('telemedicine_inventory_shortage_events')) {
            Schema::create('telemedicine_inventory_shortage_events', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('telemedicine_inventory_shortage_id');
                $table->string('event', 40);
                $table->text('description');
                $table->json('payload')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('user_name', 255)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['telemedicine_inventory_shortage_id', 'id'], 'tise_shortage_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('telemedicine_inventory_shortage_events');

        Schema::table('telemedicine_inventory_shortages', function (Blueprint $table): void {
            if (Schema::hasColumn('telemedicine_inventory_shortages', 'farmadoc_transfer_order_id')) {
                $table->dropIndex('tis_farmadoc_transfer_order_idx');
                $table->dropColumn(['farmadoc_transfer_order_id', 'added_to_order_at', 'added_to_order_by']);
            }
        });
    }
};
