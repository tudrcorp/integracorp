<?php

namespace App\Models;

use App\Observers\OperationServiceOrderFlowTraceObserver;
use App\Observers\OperationServiceStatisticObserver;
use App\Support\Operations\OperationServiceOrderValidity;
use App\Support\Telemedicine\Scopes\HideDeletedTelemedicineCaseServiceOrdersScope;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Schema;

#[ObservedBy([OperationServiceStatisticObserver::class, OperationServiceOrderFlowTraceObserver::class])]
#[ScopedBy([HideDeletedTelemedicineCaseServiceOrdersScope::class])]
class OperationServiceOrder extends Model
{
    //
    protected $table = 'operation_service_orders';

    protected $fillable = [
        'operation_coordination_service_id',
        'supplier_id',
        'doctor_nurse_id',
        'telemedicine_priority_id',
        'order_number',
        'supplier_external',
        'operation_inventory_ubication_id',
        'description',
        'service_type',
        'currency',
        'tasa_bcv',
        'total_amount_usd',
        'total_amount_ves',
        'payment_method',
        'status',
        'administrative_status',
        'is_courtesy',
        'approved_at',
        'validity_days',
        'annulled_at',
        'annulled_by',
        'annulment_reason',
        'annulment_snapshot',
        'appointment_at',
        'managed_by',
        'telemedicine_supplier_id',
        'observations',
        'created_by',
        'updated_by',
        'total_items',
        'total_items_unit',
        'files',
        'status_payment',
        'invoice_number',
        'invoice_receipt_number',
        'invoice_control_number',
        'invoice_date',
        'invoice_registration_date',
        'invoice_amount_usd',
        'invoice_amount_ves',
        'invoice_file_path',
        'invoice_uploaded_by',
        'invoice_uploaded_at',
        'service_order_pdf_path',
        'associated_quote_pdf_path',
        'uploaded_documents',
        'medication_delivered_on',
        'medication_delivery_registered_at',
        'medication_delivery_registered_by',
    ];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'medication_delivered_on' => 'date',
            'medication_delivery_registered_at' => 'datetime',
            'validity_days' => 'integer',
            'annulled_at' => 'datetime',
            'annulment_snapshot' => 'array',
            'appointment_at' => 'datetime',
            'invoice_date' => 'date',
            'invoice_registration_date' => 'date',
            'invoice_uploaded_at' => 'datetime',
            'total_items' => 'integer',
            'total_items_unit' => 'integer',
            'files' => 'array',
            'uploaded_documents' => 'array',
            'is_courtesy' => 'boolean',
        ];
    }

    public function operationCoordinationService()
    {
        return $this->belongsTo(OperationCoordinationService::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function telemedicineSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'telemedicine_supplier_id')->withTrashed();
    }

    public function doctorNurse()
    {
        return $this->belongsTo(DoctorNurse::class)->withTrashed();
    }

    public function telemedicinePriority()
    {
        return $this->belongsTo(TelemedicinePriority::class);
    }

    public function operationInventoryUbication()
    {
        return $this->belongsTo(OperationInventoryUbication::class);
    }

    public function operationServiceOrderItems(): HasMany
    {
        return $this->hasMany(OperationServiceOrderItem::class);
    }

    public function operationServiceOrderQuotes(): HasMany
    {
        return $this->hasMany(OperationServiceOrderQuote::class);
    }

    public function approvedOperationQuote(): HasOne
    {
        return $this->hasOne(OperationQuoteGenerator::class, 'operation_service_order_id');
    }

    /**
     * WhatsApp al paciente con la orden y la pregunta SI/NO (solo órdenes de no cubiertos).
     */
    public function patientWhatsAppNotification(): HasOne
    {
        return $this->hasOne(ServiceOrderPatientNotification::class);
    }

    public function medicalAppointment(): HasOne
    {
        return $this->hasOne(OperationMedicalAppointment::class);
    }

    protected static function booted(): void
    {
        static::creating(function (OperationServiceOrder $order): void {
            if ($order->approved_at === null) {
                $order->approved_at = now();
            }

            OperationServiceOrderValidity::stampValidityDays($order);

            if (! Schema::hasColumn($order->getTable(), 'administrative_status')) {
                return;
            }

            if (! filled($order->administrative_status)) {
                $order->administrative_status = 'PENDIENTE';

                return;
            }

            $order->administrative_status = mb_strtoupper(trim((string) $order->administrative_status));
        });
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
