<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Farmadoc\FarmadocShortageSync;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Falla de inventario: medicamento recetado en una consulta de telemedicina que no está
 * en el inventario TDG (el médico lo agregó a mano) o que está sin existencia suficiente.
 * Se registra al guardar la consulta; Operaciones la revisa.
 */
class TelemedicineInventoryShortage extends Model
{
    public const REASON_NOT_IN_INVENTORY = 'NO_EXISTE';

    public const REASON_OUT_OF_STOCK = 'SIN_EXISTENCIA';

    public const REASON_INSUFFICIENT_STOCK = 'EXISTENCIA_INSUFICIENTE';

    /** Se registró al recetar (agregado a mano o sin existencia en la consulta). */
    public const ORIGIN_PRESCRIPTION = 'RECETA';

    /** Se registró al entregar: Farmadoc no tenía la existencia de lo que se entregó. */
    public const ORIGIN_DELIVERY = 'ENTREGA';

    public const STATUS_PENDING = 'PENDIENTE';

    public const STATUS_REVIEWED = 'REVISADA';

    /** Sincronización con «Fallas de existencia» de Farmadoc. */
    public const SYNC_PENDING = 'PENDIENTE';

    public const SYNC_DONE = 'SINCRONIZADA';

    public const SYNC_FAILED = 'FALLIDA';

    /** Falla del inventario local (no de una sucursal de Farmadoc): no se envía. */
    public const SYNC_NOT_APPLICABLE = 'NO_APLICA';

    protected $table = 'telemedicine_inventory_shortages';

    protected $fillable = [
        'medicine',
        'reason',
        'origin',
        'is_covered',
        'operation_inventory_id',
        'existence',
        'requested_quantity',
        'warehouse',
        'farmadoc_branch_id',
        'farmadoc_inventory_id',
        'farmadoc_product_id',
        'telemedicine_case_id',
        'case_code',
        'telemedicine_patient_id',
        'patient_name',
        'patient_identification',
        'telemedicine_doctor_id',
        'doctor_name',
        'telemedicine_consultation_patient_id',
        'telemedicine_patient_medication_id',
        'operation_service_order_id',
        'farmadoc_transfer_order_id',
        'added_to_order_at',
        'added_to_order_by',
        'status',
        'reviewed_by_user_id',
        'reviewed_by_name',
        'reviewed_at',
        'review_notes',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_covered' => 'boolean',
            'existence' => 'integer',
            'requested_quantity' => 'integer',
            'reviewed_at' => 'datetime',
            'added_to_order_at' => 'datetime',
            'farmadoc_synced_at' => 'datetime',
            'farmadoc_sync_attempts' => 'integer',
        ];
    }

    /**
     * Toda falla nueva, y toda revisión, se envía a Farmadoc en cola al confirmarse la transacción.
     */
    protected static function booted(): void
    {
        static::created(fn (self $shortage) => FarmadocShortageSync::queue($shortage));
        static::updated(function (self $shortage): void {
            if ($shortage->wasChanged(['status', 'reviewed_at', 'reviewed_by_name', 'review_notes'])) {
                FarmadocShortageSync::queue($shortage);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public static function syncOptions(): array
    {
        return [
            self::SYNC_PENDING => 'Pendiente',
            self::SYNC_DONE => 'Sincronizada',
            self::SYNC_FAILED => 'Fallida',
            self::SYNC_NOT_APPLICABLE => 'No aplica',
        ];
    }

    public static function syncLabel(?string $status): string
    {
        return self::syncOptions()[(string) $status] ?? '—';
    }

    public static function syncColor(?string $status): string
    {
        return match ($status) {
            self::SYNC_DONE => 'success',
            self::SYNC_PENDING => 'warning',
            self::SYNC_FAILED => 'danger',
            default => 'gray',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function reasonOptions(): array
    {
        return [
            self::REASON_NOT_IN_INVENTORY => 'No existe en el inventario',
            self::REASON_OUT_OF_STOCK => 'Sin existencia',
            self::REASON_INSUFFICIENT_STOCK => 'Existencia insuficiente',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_PENDING => 'Pendiente de revisión',
            self::STATUS_REVIEWED => 'Revisada',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function originOptions(): array
    {
        return [
            self::ORIGIN_PRESCRIPTION => 'Al recetar',
            self::ORIGIN_DELIVERY => 'Al entregar',
        ];
    }

    public static function originLabel(?string $origin): string
    {
        return self::originOptions()[(string) $origin] ?? self::originOptions()[self::ORIGIN_PRESCRIPTION];
    }

    public static function reasonLabel(?string $reason): string
    {
        return self::reasonOptions()[(string) $reason] ?? (filled($reason) ? (string) $reason : '—');
    }

    public static function reasonColor(?string $reason): string
    {
        return match ($reason) {
            self::REASON_NOT_IN_INVENTORY => 'danger',
            self::REASON_OUT_OF_STOCK => 'warning',
            self::REASON_INSUFFICIENT_STOCK => 'info',
            default => 'gray',
        };
    }

    public static function statusLabel(?string $status): string
    {
        return self::statusOptions()[(string) $status] ?? (filled($status) ? (string) $status : '—');
    }

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            self::STATUS_PENDING => 'warning',
            self::STATUS_REVIEWED => 'success',
            default => 'gray',
        };
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * @return BelongsTo<TelemedicineCase, $this>
     */
    public function telemedicineCase(): BelongsTo
    {
        return $this->belongsTo(TelemedicineCase::class);
    }

    /**
     * @return BelongsTo<TelemedicinePatient, $this>
     */
    public function telemedicinePatient(): BelongsTo
    {
        return $this->belongsTo(TelemedicinePatient::class);
    }

    /**
     * @return BelongsTo<TelemedicineDoctor, $this>
     */
    public function telemedicineDoctor(): BelongsTo
    {
        return $this->belongsTo(TelemedicineDoctor::class);
    }

    /**
     * @return BelongsTo<OperationInventory, $this>
     */
    public function operationInventory(): BelongsTo
    {
        return $this->belongsTo(OperationInventory::class);
    }

    /**
     * @return BelongsTo<FarmadocTransferOrder, $this>
     */
    public function farmadocTransferOrder(): BelongsTo
    {
        return $this->belongsTo(FarmadocTransferOrder::class);
    }

    /**
     * Bitácora de la falla, la más reciente primero.
     *
     * @return HasMany<TelemedicineInventoryShortageEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(TelemedicineInventoryShortageEvent::class)->orderByDesc('id');
    }

    /**
     * Revisada y aún sin pedido: se puede agregar a un Pedido de Medicamentos.
     */
    public function canBeOrdered(): bool
    {
        return $this->status === self::STATUS_REVIEWED && $this->farmadoc_transfer_order_id === null;
    }

    /**
     * @return BelongsTo<TelemedicinePatientMedications, $this>
     */
    public function medication(): BelongsTo
    {
        return $this->belongsTo(TelemedicinePatientMedications::class, 'telemedicine_patient_medication_id');
    }
}
