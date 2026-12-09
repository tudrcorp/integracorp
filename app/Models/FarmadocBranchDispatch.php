<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Descuento en el Inventario TDG (Farmadoc) por los medicamentos entregados en una orden de servicio
 * o por el médico en la consulta (gestión directa), para una sucursal. Ver
 * {@see \App\Support\Farmadoc\FarmadocServiceOrderDispatch}.
 *
 * @property list<array{medication_id: int, inventory_id: int, product_id: int|null, name: string, quantity: int}> $lines
 */
class FarmadocBranchDispatch extends Model
{
    public const STATUS_PENDING = 'PENDIENTE';

    public const STATUS_APPLIED = 'APLICADO';

    public const STATUS_FAILED = 'FALLIDO';

    /** Entregado por Operaciones al finalizar la orden de servicio. */
    public const ORIGIN_ORDER = 'ORDEN';

    /** Entregado por el médico en la consulta (gestión directa). */
    public const ORIGIN_DIRECT = 'GESTION_DIRECTA';

    /**
     * Resumen ya calculado (la tabla lo usa en varias columnas de la misma fila).
     *
     * @var list<array<string, mixed>>|null
     */
    protected ?array $lineSummariesMemo = null;

    protected $fillable = [
        'reference',
        'origin',
        'operation_service_order_id',
        'operation_coordination_service_id',
        'telemedicine_consultation_patient_id',
        'farmadoc_branch_id',
        'farmadoc_branch_name',
        'status',
        'lines',
        'result',
        'attempts',
        'last_error',
        'applied_at',
        'requested_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lines' => 'array',
            'result' => 'array',
            'attempts' => 'integer',
            'applied_at' => 'datetime',
        ];
    }

    public function isApplied(): bool
    {
        return $this->status === self::STATUS_APPLIED;
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_PENDING => 'En cola',
            self::STATUS_APPLIED => 'Aplicado',
            self::STATUS_FAILED => 'Fallido',
        ];
    }

    public static function statusLabel(?string $status): string
    {
        return self::statusOptions()[(string) $status] ?? (filled($status) ? (string) $status : '—');
    }

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            self::STATUS_APPLIED => 'success',
            self::STATUS_PENDING => 'warning',
            self::STATUS_FAILED => 'danger',
            default => 'gray',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function originOptions(): array
    {
        return [
            self::ORIGIN_ORDER => 'Orden de servicio',
            self::ORIGIN_DIRECT => 'Gestión directa del médico',
        ];
    }

    public static function lineStatusLabel(?string $status): string
    {
        return match ($status) {
            'despachado' => 'Descontado completo',
            'parcial' => 'Descontado parcial',
            'sin_existencia' => 'Sin existencia',
            'no_encontrado' => 'No está en la sucursal',
            default => '—',
        };
    }

    /**
     * Lo enviado por medicamento junto con lo que respondió Farmadoc (si ya se aplicó).
     *
     * @return list<array{medication_id: int, name: string, inventory_id: int, requested: int, dispatched: float|null, shortfall: float|null, available_before: float|null, status: string|null}>
     */
    public function lineSummaries(): array
    {
        if ($this->lineSummariesMemo !== null) {
            return $this->lineSummariesMemo;
        }

        $results = collect(is_array($this->result) ? $this->result : [])
            ->filter(fn (mixed $line): bool => is_array($line))
            ->keyBy(fn (array $line): string => (string) ($line['line_reference'] ?? ''));
        $applied = $this->isApplied();

        return $this->lineSummariesMemo = array_values(array_map(function (mixed $line) use ($results, $applied): array {
            $line = is_array($line) ? $line : [];
            $result = $results->get((string) ($line['medication_id'] ?? ''), []);

            return [
                'medication_id' => (int) ($line['medication_id'] ?? 0),
                'name' => (string) ($line['name'] ?? '—'),
                'inventory_id' => (int) ($line['inventory_id'] ?? 0),
                'requested' => (int) ($line['quantity'] ?? 0),
                'dispatched' => $applied ? (float) ($result['dispatched'] ?? 0) : null,
                'shortfall' => $applied ? (float) ($result['shortfall'] ?? 0) : null,
                'available_before' => $applied && is_numeric($result['available_before'] ?? null) ? (float) $result['available_before'] : null,
                'status' => $applied ? (string) ($result['status'] ?? '') : null,
            ];
        }, is_array($this->lines) ? $this->lines : []));
    }

    /**
     * @return array{requested: int, dispatched: float|null, shortfall: float|null}
     */
    public function totals(): array
    {
        $lines = collect($this->lineSummaries());

        return [
            'requested' => (int) $lines->sum('requested'),
            'dispatched' => $this->isApplied() ? (float) $lines->sum('dispatched') : null,
            'shortfall' => $this->isApplied() ? (float) $lines->sum('shortfall') : null,
        ];
    }

    /**
     * Cotización de la que nació la orden del descuento.
     *
     * @return HasOne<OperationQuoteGenerator, $this>
     */
    public function quote(): HasOne
    {
        return $this->hasOne(OperationQuoteGenerator::class, 'operation_service_order_id', 'operation_service_order_id')->latestOfMany();
    }

    /**
     * @return BelongsTo<OperationServiceOrder, $this>
     */
    public function operationServiceOrder(): BelongsTo
    {
        return $this->belongsTo(OperationServiceOrder::class);
    }

    /**
     * @return BelongsTo<OperationCoordinationService, $this>
     */
    public function operationCoordinationService(): BelongsTo
    {
        return $this->belongsTo(OperationCoordinationService::class);
    }
}
