<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Un PDF o Excel de auditoría emitido, con su código de verificación.
 */
class CrmAuditDocument extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'scope' => 'array',
            'seq_to' => 'integer',
            'issued_by' => 'integer',
            'issued_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (CrmAuditDocument $document): void {
            if (array_diff(array_keys($document->getDirty()), ['file_hash']) !== [] || $document->getOriginal('file_hash') !== null) {
                throw new LogicException('Los documentos de auditoría no se pueden modificar.');
            }
        });

        static::deleting(static function (): void {
            throw new LogicException('Los documentos de auditoría no se pueden borrar.');
        });
    }
}
