<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Link para que un tercero cargue el comprobante de entrega de la gestión directa.
 * El token nunca se guarda: solo su hash (`token_hash`).
 *
 * @property list<int> $order_ids
 * @property list<int> $medication_ids
 * @property list<array{file_path: string, medication_ids: list<int>, uploaded_at: string, ip: string|null}>|null $uploads
 */
class TelemedicineReceiptUploadLink extends Model
{
    public const STATUS_PENDING = 'PENDIENTE';

    public const STATUS_COMPLETED = 'COMPLETADO';

    protected $table = 'telemedicine_receipt_upload_links';

    protected $hidden = ['token_hash'];

    protected $fillable = [
        'token_hash',
        'telemedicine_consultation_patient_id',
        'operation_coordination_service_id',
        'telemedicine_case_id',
        'order_ids',
        'medication_ids',
        'uploads',
        'recipient_name',
        'recipient_phone',
        'recipient_email',
        'created_by_user_id',
        'created_by_name',
        'status',
        'expires_at',
        'completed_at',
        'open_count',
        'last_opened_at',
        'resend_count',
        'whatsapp_sent_at',
        'email_sent_at',
        'send_error',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_ids' => 'array',
            'medication_ids' => 'array',
            'uploads' => 'array',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_opened_at' => 'datetime',
            'whatsapp_sent_at' => 'datetime',
            'email_sent_at' => 'datetime',
            'open_count' => 'integer',
            'resend_count' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<OperationCoordinationService, $this>
     */
    public function operationCoordinationService(): BelongsTo
    {
        return $this->belongsTo(OperationCoordinationService::class);
    }

    /**
     * @return BelongsTo<TelemedicineConsultationPatient, $this>
     */
    public function telemedicineConsultationPatient(): BelongsTo
    {
        return $this->belongsTo(TelemedicineConsultationPatient::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
