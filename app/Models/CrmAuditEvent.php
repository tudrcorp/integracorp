<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Un paso de un caso de Atención WhatsApp en la bitácora de auditoría. Solo se agrega: no se
 * edita ni se borra (la única escritura posterior es el sello, una vez). Ver {@see \App\Support\CrmInbox\Audit\CrmAuditTrail}.
 *
 * @property int $id
 * @property int|null $seal_seq
 * @property string $handoff_id
 * @property int|null $envelope_id
 * @property string $event
 * @property int|null $actor_id
 * @property string|null $actor_name
 * @property int|null $message_id
 * @property string $data
 * @property string $source
 * @property string|null $ip
 * @property string|null $hash
 * @property string|null $prev_hash
 */
class CrmAuditEvent extends Model
{
    public const UPDATED_AT = null;

    public const SEAL_COLUMNS = ['seal_seq', 'prev_hash', 'hash', 'sealed_at'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'sealed_at' => 'datetime',
            'seal_seq' => 'integer',
            'actor_id' => 'integer',
            'envelope_id' => 'integer',
            'message_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (CrmAuditEvent $event): void {
            $dirty = array_keys($event->getDirty());

            if ($event->getOriginal('hash') !== null || array_diff($dirty, self::SEAL_COLUMNS) !== []) {
                throw new LogicException('La bitácora de auditoría no se puede modificar.');
            }
        });

        static::deleting(static function (): void {
            throw new LogicException('La bitácora de auditoría no se puede borrar.');
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $decoded = json_decode((string) $this->getRawOriginal('data'), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Fecha tal como quedó guardada (con microsegundos): es la que entra en la huella.
     */
    public function occurredRaw(): string
    {
        return (string) $this->getRawOriginal('occurred_at');
    }
}
