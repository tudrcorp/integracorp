<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Corrección de un dato del paciente (un campo). Inmutable: se crea y nunca se edita ni se borra
 * (traza de auditoría). Ver {@see \App\Support\Telemedicine\TelemedicinePatientDataAudit}.
 *
 * @property int $id
 * @property int $telemedicine_patient_id
 * @property int|null $telemedicine_case_id
 * @property string $batch
 * @property string $field
 * @property string $label
 * @property string|null $old_value
 * @property string|null $new_value
 * @property string $origin
 * @property int|null $user_id
 * @property string|null $user_name
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class TelemedicinePatientDataChange extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'telemedicine_patient_data_changes';

    protected $fillable = [
        'telemedicine_patient_id',
        'telemedicine_case_id',
        'batch',
        'field',
        'label',
        'old_value',
        'new_value',
        'origin',
        'user_id',
        'user_name',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('Las correcciones de datos del paciente no se editan.'));
        static::deleting(fn (): never => throw new LogicException('Las correcciones de datos del paciente no se borran.'));
    }

    /**
     * @return BelongsTo<TelemedicinePatient, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(TelemedicinePatient::class, 'telemedicine_patient_id');
    }
}
