<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Índices repetidos en operation_coordination_services: dos migraciones indexaron las mismas
 * columnas con nombres distintos (supplier_id y telemedicine_case_id quedaron con dos índices
 * iguales cada una). Un índice repetido no acelera nada y encarece cada alta o edición.
 *
 * Se conservan los `ocs_*` y se borra el gemelo, solo si el `ocs_*` existe sobre la misma columna:
 * así nunca queda la columna sin índice. Ninguna llave foránea usa estos índices.
 */
return new class extends Migration
{
    private const TABLE = 'operation_coordination_services';

    /**
     * Índice a borrar => [índice que se conserva, columna].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const DUPLICATES = [
        'operation_coordination_services_supplier_index' => ['ocs_supplier_id_index', 'supplier_id'],
        'operation_coordination_services_case_index' => ['ocs_telemedicine_case_id_index', 'telemedicine_case_id'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach (self::DUPLICATES as $duplicate => [$kept, $column]) {
            if ($this->columnsOf($duplicate) !== [$column] || $this->columnsOf($kept) !== [$column]) {
                continue;
            }

            Schema::table(self::TABLE, function (Blueprint $table) use ($duplicate): void {
                $table->dropIndex($duplicate);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach (self::DUPLICATES as $duplicate => [, $column]) {
            if ($this->columnsOf($duplicate) === [] && Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($duplicate, $column): void {
                    $table->index($column, $duplicate);
                });
            }
        }
    }

    /**
     * @return list<string> columnas del índice, en orden ([] si no existe)
     */
    private function columnsOf(string $index): array
    {
        return collect(DB::select('SHOW INDEX FROM `'.self::TABLE.'` WHERE Key_name = ?', [$index]))
            ->sortBy('Seq_in_index')
            ->pluck('Column_name')
            ->values()
            ->all();
    }
};
