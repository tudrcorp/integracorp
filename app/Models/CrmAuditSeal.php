<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Hasta dónde se selló la bitácora en una corrida. Permite detectar filas borradas al final de la cadena.
 */
class CrmAuditSeal extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'seq_from' => 'integer',
            'seq_to' => 'integer',
            'events' => 'integer',
            'sealed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Los sellos de auditoría no se pueden modificar.');
        });

        static::deleting(static function (): void {
            throw new LogicException('Los sellos de auditoría no se pueden borrar.');
        });
    }
}
