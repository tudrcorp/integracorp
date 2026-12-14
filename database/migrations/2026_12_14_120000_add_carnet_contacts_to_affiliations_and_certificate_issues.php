<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contactos que imprime el reverso del carnet (MediChat, Coordinación y correo).
 *
 * - En la afiliación (individual y corporativa): lo que editó el analista, para
 *   que la próxima emisión salga igual. NULL = los contactos de siempre.
 * - En la emisión: la foto de lo que se imprimió, para que un certificado ya
 *   emitido se vea y descargue igual aunque luego se cambien.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = ['affiliations', 'affiliation_corporates', 'affiliation_certificate_issues'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'carnet_contacts')) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->json('carnet_contacts')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'carnet_contacts')) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->dropColumn('carnet_contacts');
                });
            }
        }
    }
};
