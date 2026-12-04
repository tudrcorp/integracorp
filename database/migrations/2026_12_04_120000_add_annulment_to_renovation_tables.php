<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Propuestas de renovación anuladas: cuando la afiliación deja de estar ACTIVA (exclusión, baja)
 * o su fecha de renovación cambió, la propuesta pendiente pasa a «ANULADA» con cuándo y por qué,
 * sin borrarse. Si la afiliación se reactiva, la corrida diaria la vuelve a calcular.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['renovations', 'renovation_corporates'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($table): void {
                if (! Schema::hasColumn($table, 'annulled_at')) {
                    $blueprint->timestamp('annulled_at')->nullable()->after('status');
                }

                if (! Schema::hasColumn($table, 'annulled_reason')) {
                    $blueprint->string('annulled_reason', 255)->nullable()->after('annulled_at');
                }
            });

            $indexes = collect(Schema::getIndexes($table))->pluck('name')->all();

            if (! in_array($table.'_status_index', $indexes, true)) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->index('status');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['renovations', 'renovation_corporates'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($table): void {
                $indexes = collect(Schema::getIndexes($table))->pluck('name')->all();

                if (in_array($table.'_status_index', $indexes, true)) {
                    $blueprint->dropIndex($table.'_status_index');
                }

                foreach (['annulled_reason', 'annulled_at'] as $column) {
                    if (Schema::hasColumn($table, $column)) {
                        $blueprint->dropColumn($column);
                    }
                }
            });
        }
    }
};
