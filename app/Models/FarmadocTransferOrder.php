<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pedido de Medicamentos para una sucursal de Farmadoc (la elige el analista entre las visibles para la
 * clave de IntegraCorp). Farmadoc lo surte con un traslado desde Las Delicias; el analista lo valida
 * aquí y, al aprobarlo, Farmadoc mueve el inventario.
 *
 * @property array<int, array<string, mixed>> $items
 * @property list<array{name: string|null, active_ingredient: string|null, code: string|null, quantity: int}>|null $manual_items
 * @property array<int, array<string, mixed>>|null $transfer_lines
 * @property list<array<string, mixed>>|null $documents  notas de entrega y de recibido emitidas por Farmadoc
 */
class FarmadocTransferOrder extends Model
{
    /** Guardado aquí; Farmadoc todavía no confirmó que lo recibió (se puede reintentar). */
    public const STATUS_SENDING = 'enviando';

    /** Farmadoc no lo aceptó (datos inválidos). */
    public const STATUS_REJECTED = 'rechazado';

    public const STATUS_PENDING = 'pendiente';

    public const STATUS_IN_PROGRESS = 'en-proceso';

    public const STATUS_DIFFERENCE = 'diferencia';

    public const STATUS_COMPLETED = 'finalizado';

    public const STATUS_CANCELLED = 'cancelado';

    public const ORDER_NUMBER_PREFIX = 'MG-';

    public const DOCUMENT_DELIVERY = 'entrega';

    public const DOCUMENT_RECEIPT = 'recibido';

    protected $table = 'farmadoc_transfer_orders';

    protected $fillable = [
        'order_number',
        'status',
        'items',
        'manual_items',
        'manual_resolution',
        'items_count',
        'units_count',
        'items_without_stock',
        'notes',
        'destination_branch_id',
        'destination_branch_name',
        'farmadoc_order_id',
        'service_order_number',
        'transfer_code',
        'transfer_status',
        'transfer_fingerprint',
        'transfer_lines',
        'documents',
        'difference_note',
        'difference_reported_at',
        'difference_reported_by',
        'difference_current',
        'transfer_in_progress_at',
        'approved_at',
        'approved_by_user_id',
        'approved_by_name',
        'completed_at',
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
            'items' => 'array',
            'manual_items' => 'array',
            'manual_resolution' => 'array',
            'items_count' => 'integer',
            'units_count' => 'decimal:3',
            'items_without_stock' => 'integer',
            'destination_branch_id' => 'integer',
            'farmadoc_order_id' => 'integer',
            'transfer_lines' => 'array',
            'documents' => 'array',
            'difference_reported_at' => 'datetime',
            'difference_current' => 'boolean',
            'transfer_in_progress_at' => 'datetime',
            'approved_at' => 'datetime',
            'approved_by_user_id' => 'integer',
            'completed_at' => 'datetime',
            'farmadoc_updated_at' => 'datetime',
            'status_checked_at' => 'datetime',
            'created_by_user_id' => 'integer',
        ];
    }

    /**
     * Nombre de la sucursal a la que va el pedido.
     */
    public function destinationLabel(): string
    {
        $name = trim((string) $this->destination_branch_name);

        return $name !== '' ? $name : 'la sucursal destino';
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @param  Builder<FarmadocTransferOrder>  $query
     * @return Builder<FarmadocTransferOrder>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNotIn('status', self::closedStatuses());
    }

    /**
     * @return list<string>
     */
    public static function closedStatuses(): array
    {
        return [self::STATUS_COMPLETED, self::STATUS_REJECTED];
    }

    /**
     * Estados que llegan de Farmadoc.
     *
     * @return list<string>
     */
    public static function remoteStatuses(): array
    {
        return [self::STATUS_PENDING, self::STATUS_IN_PROGRESS, self::STATUS_DIFFERENCE, self::STATUS_COMPLETED, self::STATUS_CANCELLED];
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_SENDING => 'Enviando',
            self::STATUS_PENDING => 'Pendiente',
            self::STATUS_IN_PROGRESS => 'En proceso',
            self::STATUS_DIFFERENCE => 'Diferencia reportada',
            self::STATUS_COMPLETED => 'Finalizado',
            self::STATUS_CANCELLED => 'Traslado cancelado',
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
            self::STATUS_SENDING => 'gray',
            self::STATUS_PENDING => 'warning',
            self::STATUS_IN_PROGRESS => 'info',
            self::STATUS_DIFFERENCE => 'danger',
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
            self::STATUS_SENDING => 'Farmadoc no confirmó que recibió el pedido. Pulse «Reintentar envío»: no se duplica.',
            self::STATUS_PENDING => $this->transfer_code === null
                ? 'Farmadoc recibió el pedido y debe crear el traslado desde Las Delicias.'
                : 'Traslado '.$this->transfer_code.' creado. Se podrá validar cuando salga de Las Delicias (En proceso).',
            self::STATUS_IN_PROGRESS => 'El traslado va en camino. Compare lo recibido con lo pedido y apruébelo, o reporte una diferencia.',
            self::STATUS_DIFFERENCE => 'Reportó una diferencia. Farmadoc debe corregir el traslado; cuando lo haga, vuelva a validarlo.',
            self::STATUS_COMPLETED => $this->isManuallyResolved()
                ? 'Farmadoc atendió el pedido (solo no catalogados, sin traslado): '.($this->manual_resolution['note'] ?? 'sin nota').'.'
                : 'Traslado aprobado: lo recibido ya está en el inventario de la sucursal.',
            self::STATUS_CANCELLED => 'Farmadoc canceló el traslado. Puede crear uno nuevo para este pedido.',
            self::STATUS_REJECTED => 'Farmadoc no aceptó el pedido. Revise el detalle y haga uno nuevo.',
            default => '—',
        };
    }

    public function canBeReviewed(): bool
    {
        return $this->status === self::STATUS_IN_PROGRESS && $this->transfer_fingerprint !== null;
    }

    public function isClosed(): bool
    {
        return in_array($this->status, self::closedStatuses(), true);
    }

    /**
     * Nota vigente de un tipo (entrega o recibido), o null si Farmadoc todavía no la emitió.
     *
     * @return array<string, mixed>|null
     */
    public function activeDocument(string $type): ?array
    {
        foreach (array_reverse($this->documents ?? []) as $document) {
            if (is_array($document) && ($document['type'] ?? null) === $type && ($document['status'] ?? null) === 'vigente') {
                return $document;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function documentByNumber(string $number): ?array
    {
        foreach ($this->documents ?? [] as $document) {
            if (is_array($document) && ($document['number'] ?? null) === $number) {
                return $document;
            }
        }

        return null;
    }

    /**
     * Un pedido finalizado antes de que existieran las notas se consulta una vez más para traerlas.
     */
    public function isMissingDocuments(): bool
    {
        return $this->status === self::STATUS_COMPLETED && ! $this->isManuallyResolved() && $this->activeDocument(self::DOCUMENT_RECEIPT) === null;
    }

    /**
     * Pedido solo con no catalogados que Farmadoc marcó como atendido (no lleva traslado ni notas).
     */
    public function isManuallyResolved(): bool
    {
        return is_array($this->manual_resolution) && filled($this->manual_resolution['resolved_at'] ?? null);
    }
}
