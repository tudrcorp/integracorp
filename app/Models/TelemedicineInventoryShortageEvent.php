<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Evento de la bitácora de una falla de inventario. Inmutable: se crea y nunca se edita ni se borra
 * (traza de auditoría). Ver {@see \App\Support\Operations\InventoryShortageLogbook}.
 *
 * @property int $id
 * @property int $telemedicine_inventory_shortage_id
 * @property string $event
 * @property string $description
 * @property array<string, mixed>|null $payload
 * @property int|null $user_id
 * @property string|null $user_name
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class TelemedicineInventoryShortageEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'telemedicine_inventory_shortage_events';

    protected $fillable = [
        'telemedicine_inventory_shortage_id',
        'event',
        'description',
        'payload',
        'user_id',
        'user_name',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('La bitácora de fallas de inventario no se edita.'));
        static::deleting(fn (): never => throw new LogicException('La bitácora de fallas de inventario no se borra.'));
    }

    /**
     * @return BelongsTo<TelemedicineInventoryShortage, $this>
     */
    public function shortage(): BelongsTo
    {
        return $this->belongsTo(TelemedicineInventoryShortage::class, 'telemedicine_inventory_shortage_id');
    }
}
