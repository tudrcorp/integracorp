<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Traslado de inventario entre dos sucursales TDG de Farmadoc, solicitado por un analista desde
 * Inventario TDG. Farmadoc lo aprueba con su flujo normal (gerente o administrador); aquí queda el
 * registro para auditoría con cada cambio de estado en `events`.
 *
 * @property list<array{product_id: int, name: string, code: string|null, quantity: int, origin_available: float}> $items
 * @property list<array{product_id: int, name: string|null, code: string|null, quantity: float}>|null $transfer_lines  lo que tiene hoy el traslado en Farmadoc
 * @property list<array{status: string, at: string, by: string|null}>|null $events
 */
class FarmadocBranchTransfer extends Model
{
    /** Guardado aquí; Farmadoc todavía no confirmó que lo recibió (se puede reintentar). */
    public const STATUS_SENDING = 'enviando';

    /** Farmadoc no lo aceptó (datos inválidos, sin disponible, sucursal no permitida). */
    public const STATUS_REJECTED = 'rechazado';

    public const STATUS_PENDING = 'pendiente';

    public const STATUS_IN_PROGRESS = 'en-proceso';

    public const STATUS_COMPLETED = 'completado';

    public const STATUS_CANCELLED = 'cancelado';

    public const NUMBER_PREFIX = 'TS-';

    /** Estados de Farmadoc (ProductTransferStatus) → estado aquí. */
    public const REMOTE_STATUS_MAP = [
        'pending' => self::STATUS_PENDING,
        'in_progress' => self::STATUS_IN_PROGRESS,
        'completed' => self::STATUS_COMPLETED,
        'cancelled' => self::STATUS_CANCELLED,
    ];

    protected $table = 'farmadoc_branch_transfers';

    protected $fillable = [
        'transfer_number',
        'status',
        'origin_branch_id',
        'origin_branch_name',
        'destination_branch_id',
        'destination_branch_name',
        'items',
        'items_count',
        'units_count',
        'notes',
        'transfer_code',
        'transfer_lines',
        'in_progress_at',
        'completed_at',
        'completed_by',
        'cancelled_at',
        'cancelled_by',
        'events',
        'farmadoc_updated_at',
        'status_checked_at',
        'status_check_error',
        'created_by_user_id',
        'created_by_name',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'origin_branch_id' => 'integer',
            'destination_branch_id' => 'integer',
            'items' => 'array',
            'items_count' => 'integer',
            'units_count' => 'decimal:3',
            'transfer_lines' => 'array',
            'events' => 'array',
            'in_progress_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'farmadoc_updated_at' => 'datetime',
            'status_checked_at' => 'datetime',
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

    /**
     * Traslados que todavía pueden cambiar en Farmadoc.
     *
     * @param  Builder<FarmadocBranchTransfer>  $query
     * @return Builder<FarmadocBranchTransfer>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_SENDING, self::STATUS_PENDING, self::STATUS_IN_PROGRESS]);
    }

    public function isClosed(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_CANCELLED, self::STATUS_REJECTED], true);
    }

    public function routeLabel(): string
    {
        return $this->origin_branch_name.' → '.$this->destination_branch_name;
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_SENDING => 'Enviando',
            self::STATUS_PENDING => 'Por aprobar en Farmadoc',
            self::STATUS_IN_PROGRESS => 'En proceso',
            self::STATUS_COMPLETED => 'Completado',
            self::STATUS_CANCELLED => 'Cancelado por Farmadoc',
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
            self::STATUS_PENDING => 'warning',
            self::STATUS_IN_PROGRESS => 'info',
            self::STATUS_COMPLETED => 'success',
            self::STATUS_CANCELLED, self::STATUS_REJECTED => 'danger',
            default => 'gray',
        };
    }

    /**
     * Qué falta para avanzar, en palabras del analista.
     */
    public function nextStep(): string
    {
        return match ($this->status) {
            self::STATUS_SENDING => 'Farmadoc no confirmó que recibió el traslado. Pulse «Reintentar envío»: no se duplica.',
            self::STATUS_PENDING => 'Farmadoc debe aprobarlo: un gerente o administrador lo pasa a «En proceso» cuando despacha la mercancía.',
            self::STATUS_IN_PROGRESS => 'La mercancía va en camino. Al recibirla, el gerente de destino o un administrador lo completa en Farmadoc y ahí se mueve el inventario.',
            self::STATUS_COMPLETED => 'Traslado completado: Farmadoc descontó el inventario en origen y lo sumó en destino.',
            self::STATUS_CANCELLED => 'Farmadoc canceló el traslado: el inventario no se movió. Si aún hace falta, solicite uno nuevo.',
            self::STATUS_REJECTED => 'Farmadoc no aceptó el traslado (vea el motivo). El inventario no se movió.',
            default => '—',
        };
    }
}
