<?php

namespace App\Models;

use App\Observers\OperationServiceStatisticObserver;
use App\Support\Telemedicine\Concerns\HidesDeletedTelemedicineCaseTraces;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;

#[ObservedBy([OperationServiceStatisticObserver::class])]
class TelemedicinePatientMedications extends Model
{
    use HidesDeletedTelemedicineCaseTraces;

    protected $table = 'telemedicine_patient_medications';

    protected $fillable = [
        'telemedicine_patient_id',
        'telemedicine_case_id',
        'telemedicine_doctor_id',
        'telemedicine_consultation_patient_id',
        'telemedicine_follow_up_id',
        'medicine',
        'indications',
        'telemedicine_priority_id',
        'duration',
        'quantity',
        'status',
        'courtesy_status',
        'courtesy_reason',
        'courtesy_updated_at',
        'courtesy_updated_by',
        'operation_inventory_id',
        'inventory_dispatched_at',
        'inventory_dispatch_source',
        'inventory_dispatch_order_id',
        'is_covered',
        'operation_coordination_service_id',
        'farmadoc_branch_id',
        'farmadoc_branch_name',
        'farmadoc_inventory_id',
        'farmadoc_product_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'inventory_dispatched_at' => 'datetime',
        ];
    }

    public function telemedicinePatient()
    {
        return $this->belongsTo(TelemedicinePatient::class);
    }

    public function telemedicineCase()
    {
        return $this->belongsTo(TelemedicineCase::class);
    }

    public function telemedicineDoctor()
    {
        return $this->belongsTo(TelemedicineDoctor::class);
    }

    public function telemedicineConsultation()
    {
        return $this->belongsTo(TelemedicineConsultationPatient::class);
    }

    public function telemedicineFollowUp()
    {
        return $this->belongsTo(TelemedicineFollowUp::class);
    }

    public function telemedicinePriority()
    {
        return $this->belongsTo(TelemedicinePriority::class);
    }

    public function operationInventory()
    {
        return $this->belongsTo(OperationInventory::class, 'operation_inventory_id', 'id');
    }

    // relacion 1 a N con la tabla OperationCoordinationService
    public function operationCoordinationService()
    {
        return $this->belongsTo(
            OperationCoordinationService::class,
            'operation_coordination_service_id',
            'id'
        );
    }
}
