<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StatusCuentaPorPagar;
use Database\Factories\OperationAccountsPayableFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Factura de proveedor registrada en cuentas por pagar (panel de Operaciones).
 */
class OperationAccountsPayable extends Model
{
    /** @use HasFactory<OperationAccountsPayableFactory> */
    use HasFactory;

    protected $table = 'operation_accounts_payables';

    protected $fillable = [
        'operation_service_order_id',
        'invoice_date',
        'invoice_registration_date',
        'invoice_number',
        'invoice_receipt_number',
        'invoice_control_number',
        'supplier_id',
        'supplier_name',
        'supplier_rif',
        'business_unit_id',
        'invoice_amount',
        'invoice_currency',
        'invoice_file_path',
        'payment_status',
        'payment_reference',
        'payment_date',
        'national_bank',
        'international_bank',
        'payment_amount_usd',
        'payment_amount_ves',
        'payment_receipt_path',
        'observations',
        'created_by',
        'updated_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'invoice_registration_date' => 'date',
            'payment_date' => 'date',
            'invoice_amount' => 'decimal:4',
            'payment_amount_usd' => 'decimal:4',
            'payment_amount_ves' => 'decimal:4',
            'payment_status' => StatusCuentaPorPagar::class,
            'annulled_at' => 'datetime',
            'annulled_by_id' => 'integer',
        ];
    }

    /**
     * Anulada con «Anular cuenta por pagar»: no se cobra, no se paga y no cuenta como factura de
     * su orden de servicio (la orden puede recibir otra).
     */
    public function isAnnulled(): bool
    {
        return StatusCuentaPorPagar::fromStored($this->getRawOriginal('payment_status') ?? $this->getAttributes()['payment_status'] ?? null) === StatusCuentaPorPagar::Anulada;
    }

    /**
     * Cuentas vigentes (todas menos las anuladas). Úselo siempre que la pregunta sea «¿esta orden ya
     * tiene factura?» o al sumar montos.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeNotAnnulled(Builder $query): Builder
    {
        return $query->where(fn (Builder $inner): Builder => $inner
            ->whereNull($this->qualifyColumn('payment_status'))
            ->orWhereRaw('UPPER(TRIM('.$this->qualifyColumn('payment_status').')) NOT IN (?, ?, ?)', ['ANULADA', 'ANULADO', StatusCuentaPorPagar::Anulada->value]));
    }

    /**
     * La factura vigente de una orden de servicio (la última no anulada).
     */
    public static function currentForOrder(int $orderId): ?self
    {
        return self::query()
            ->notAnnulled()
            ->where('operation_service_order_id', $orderId)
            ->latest('id')
            ->first();
    }

    /**
     * @return HasMany<OperationAccountsPayableAnnulment, $this>
     */
    public function annulments(): HasMany
    {
        return $this->hasMany(OperationAccountsPayableAnnulment::class)->orderByDesc('id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function businessUnit(): BelongsTo
    {
        return $this->belongsTo(BusinessUnit::class);
    }

    public function operationServiceOrder(): BelongsTo
    {
        return $this->belongsTo(OperationServiceOrder::class);
    }

    public function hasInvoiceDocument(): bool
    {
        return filled($this->invoice_file_path);
    }

    public function hasPaymentReceipt(): bool
    {
        return filled($this->payment_receipt_path);
    }

    public function isPaid(): bool
    {
        return $this->payment_status === StatusCuentaPorPagar::Pagada;
    }

    /**
     * Nombre del proveedor tal como quedó congelado en la factura.
     */
    public function supplierLabel(): string
    {
        return trim($this->supplier_name) !== '' ? $this->supplier_name : '—';
    }

    /**
     * Número del documento del proveedor para mostrarlo: «Factura 123», «Recibo 45» o
     * «Factura 123 · Recibo 45». Una factura puede traer uno u otro, o ambos.
     */
    public function invoiceDocumentLabel(string $fallback = 'cargada'): string
    {
        $parts = array_filter([
            filled($this->invoice_number) ? 'Factura '.trim((string) $this->invoice_number) : null,
            filled($this->invoice_receipt_number) ? 'Recibo '.trim((string) $this->invoice_receipt_number) : null,
        ]);

        return $parts === [] ? 'Factura '.$fallback : implode(' · ', $parts);
    }
}
