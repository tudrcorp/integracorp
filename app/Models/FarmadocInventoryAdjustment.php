<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ajuste de inventario de una sucursal TDG de Farmadoc hecho por un analista desde Ajustes de
 * Inventario. Farmadoc lo aplica al instante; aquí queda el registro para auditoría con la existencia
 * antes y después que informa Farmadoc (`result_lines`) y la bitácora en `events`.
 *
 * @property list<array{product_id: int, name: string, code: string|null, quantity: int, unit_cost: float|null, stock_before: float}> $items
 * @property list<array{product_id: int, name: string|null, quantity_delta: float, quantity_before: float, quantity_after: float}>|null $result_lines
 * @property list<array{status: string, at: string, by: string|null}>|null $events
 */
class FarmadocInventoryAdjustment extends Model
{
    /** Guardado aquí; Farmadoc todavía no confirmó (se puede reintentar sin duplicar). */
    public const STATUS_SENDING = 'enviando';

    public const STATUS_APPLIED = 'aplicado';

    /** Farmadoc no lo aceptó (sin existencia, sin costo, sucursal no permitida…): no cambió nada. */
    public const STATUS_REJECTED = 'rechazado';

    public const DIRECTION_INCREASE = 'aumento';

    public const DIRECTION_DECREASE = 'disminucion';

    public const NUMBER_PREFIX = 'AJ-';

    protected $table = 'farmadoc_inventory_adjustments';

    protected $fillable = [
        'adjustment_number',
        'status',
        'branch_id',
        'branch_name',
        'direction',
        'reason',
        'reason_label',
        'notes',
        'items',
        'items_count',
        'units_count',
        'result_lines',
        'applied_at',
        'events',
        'error',
        'created_by_user_id',
        'created_by_name',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'items' => 'array',
            'items_count' => 'integer',
            'units_count' => 'decimal:3',
            'result_lines' => 'array',
            'applied_at' => 'datetime',
            'events' => 'array',
            'created_by_user_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function isIncrease(): bool
    {
        return $this->direction === self::DIRECTION_INCREASE;
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_SENDING => 'Enviando',
            self::STATUS_APPLIED => 'Aplicado',
            self::STATUS_REJECTED => 'Rechazado',
        ];
    }

    public static function statusLabel(?string $status): string
    {
        return self::statusOptions()[$status] ?? 'Desconocido';
    }

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            self::STATUS_APPLIED => 'success',
            self::STATUS_REJECTED => 'danger',
            default => 'warning',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function directionOptions(): array
    {
        return [
            self::DIRECTION_INCREASE => 'Aumentar existencia',
            self::DIRECTION_DECREASE => 'Disminuir existencia',
        ];
    }

    public static function directionLabel(?string $direction): string
    {
        return match ($direction) {
            self::DIRECTION_INCREASE => 'Aumento',
            self::DIRECTION_DECREASE => 'Disminución',
            default => '—',
        };
    }

    /**
     * Qué pasó o qué falta, en palabras del analista.
     */
    public function nextStep(): string
    {
        return match ($this->status) {
            self::STATUS_SENDING => 'Farmadoc no confirmó el ajuste. Pulse «Reintentar envío»: no se aplica dos veces.',
            self::STATUS_APPLIED => 'Ajuste aplicado en Farmadoc: la existencia ya cambió.',
            self::STATUS_REJECTED => 'Farmadoc no aceptó el ajuste (vea el motivo). La existencia no cambió.',
            default => '—',
        };
    }
}
