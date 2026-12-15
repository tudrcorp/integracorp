<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\OperationCoordinationService;
use App\Models\TelemedicineCase;
use App\Models\TelemedicineInventoryShortage;
use App\Models\TelemedicinePatient;
use App\Models\TelemedicinePatientMedications;
use App\Models\User;
use App\Support\Telemedicine\TelemedicinePatientDisplayName;
use Illuminate\Support\Facades\Schema;

/**
 * Medicamentos del registro RETAIL: la cotización va por {@see RetailServiceQuote} como el resto de
 * servicios; aquí queda lo propio de los medicamentos, que es dejar en «Fallas de inventario» lo
 * escrito a mano y lo que no alcanza en la sucursal, como la receta de Telemedicina.
 */
final class RetailMedicationQuote
{
    public const QUOTE_TYPE = 'MEDICAMENTOS';

    /**
     * Fallas de inventario del registro: escrito a mano («No existe»), en cero («Sin existencia») y
     * lo que no alcanza («Existencia insuficiente»). Se sincronizan con Farmadoc al confirmar.
     *
     * @param  list<array{medication: TelemedicinePatientMedications, reason: string, existence: int|null, branch_name: string|null}>  $shortages
     */
    public static function recordShortages(TelemedicinePatient $patient, TelemedicineCase $case, OperationCoordinationService $coordination, array $shortages, User $actor): int
    {
        if ($shortages === [] || ! Schema::hasTable('telemedicine_inventory_shortages')) {
            return 0;
        }

        $patientName = mb_substr(TelemedicinePatientDisplayName::forCoordination($coordination), 0, 255);

        foreach ($shortages as $shortage) {
            $medication = $shortage['medication'];

            TelemedicineInventoryShortage::query()->create([
                'medicine' => mb_substr((string) $medication->medicine, 0, 255),
                'reason' => $shortage['reason'],
                'origin' => TelemedicineInventoryShortage::ORIGIN_PRESCRIPTION,
                'is_covered' => false,
                'existence' => $shortage['existence'],
                'requested_quantity' => (int) $medication->quantity,
                'warehouse' => $shortage['branch_name'] !== null ? mb_substr($shortage['branch_name'], 0, 100) : null,
                'farmadoc_branch_id' => $medication->farmadoc_branch_id,
                'farmadoc_inventory_id' => $medication->farmadoc_inventory_id,
                'farmadoc_product_id' => $medication->farmadoc_product_id,
                'telemedicine_case_id' => $case->getKey(),
                'case_code' => $case->code,
                'telemedicine_patient_id' => $patient->getKey(),
                'patient_name' => $patientName !== '' && $patientName !== '—' ? $patientName : null,
                'patient_identification' => filled($patient->nro_identificacion) ? mb_substr((string) $patient->nro_identificacion, 0, 50) : null,
                'doctor_name' => mb_substr('Registro RETAIL · '.$actor->name, 0, 255),
                'telemedicine_patient_medication_id' => $medication->getKey(),
                'status' => TelemedicineInventoryShortage::STATUS_PENDING,
                'created_by' => mb_substr((string) $actor->name, 0, 255),
            ]);
        }

        return count($shortages);
    }
}
