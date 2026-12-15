<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bitácora de una factura de medicamentos (emisión, pago, anulación). Solo se agregan filas.
 */
class OperationMedicationInvoiceEvent extends Model
{
    public const EVENT_ISSUED = 'EMITIDA';

    public const EVENT_PAID = 'PAGO_REGISTRADO';

    public const EVENT_ANNULLED = 'ANULADA';

    public const EVENT_SENT = 'PDF_ENVIADO';

    /** El analista registró o corrigió el número de factura. */
    public const EVENT_NUMBER_SET = 'NUMERO_REGISTRADO';

    /** Se completó el N.º de siniestro desde el caso (la factura se emitió sin él). */
    public const EVENT_CLAIM_SET = 'SINIESTRO_REGISTRADO';

    /** El analista cambió a nombre de quién va la factura (paciente o grupo corporativo). */
    public const EVENT_PAYER_CHANGED = 'RESPONSABLE_CAMBIADO';

    /** El SUPERADMIN deshizo un pago registrado por error: la factura vuelve a PENDIENTE POR COBRAR. */
    public const EVENT_PAYMENT_REVERTED = 'PAGO_REVERTIDO';

    /** Se marcó como facturada: ya se le emitió la factura al cliente o a la empresa. */
    public const EVENT_INVOICED = 'FACTURADA';

    /** Se quitó la marca de facturada (vuelve a PENDIENTE POR COBRAR). */
    public const EVENT_INVOICED_REVERTED = 'FACTURADA_REVERTIDA';

    /** Se cambió la fecha de emisión (y los Bs. con la tasa BCV de esa fecha). */
    public const EVENT_ISSUE_DATE_CHANGED = 'FECHA_EMISION_CAMBIADA';

    /** Se envió a imprimir en un lote desde la tabla de facturas. */
    public const EVENT_PRINTED = 'IMPRESA';

    public const UPDATED_AT = null;

    protected $table = 'operation_medication_invoice_events';

    protected $fillable = [
        'operation_medication_invoice_id',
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

    /**
     * @return BelongsTo<OperationMedicationInvoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(OperationMedicationInvoice::class, 'operation_medication_invoice_id');
    }
}
