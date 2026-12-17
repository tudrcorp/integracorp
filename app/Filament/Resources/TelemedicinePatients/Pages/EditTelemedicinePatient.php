<?php

namespace App\Filament\Resources\TelemedicinePatients\Pages;

use App\Filament\Resources\TelemedicinePatients\TelemedicinePatientResource;
use App\Models\TelemedicinePatient;
use App\Models\User;
use App\Support\Telemedicine\TelemedicinePatientDataAudit;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditTelemedicinePatient extends EditRecord
{
    protected static string $resource = TelemedicinePatientResource::class;

    /** @var array<string, string|null>|null foto de los datos antes de guardar (bitácora) */
    private ?array $dataBefore = null;

    protected function getHeaderActions(): array
    {
        return [

        ];
    }

    protected function beforeSave(): void
    {
        $record = $this->getRecord();
        $this->dataBefore = $record instanceof TelemedicinePatient ? TelemedicinePatientDataAudit::snapshot($record) : null;
    }

    /**
     * Cada corrección queda en la bitácora del paciente con el valor anterior y el nuevo.
     */
    protected function afterSave(): void
    {
        $record = $this->getRecord();

        if (! $record instanceof TelemedicinePatient || $this->dataBefore === null) {
            return;
        }

        $user = Auth::user();
        TelemedicinePatientDataAudit::record($record->refresh(), $this->dataBefore, $user instanceof User ? $user : null, 'Administración · Editar paciente');
    }
}
