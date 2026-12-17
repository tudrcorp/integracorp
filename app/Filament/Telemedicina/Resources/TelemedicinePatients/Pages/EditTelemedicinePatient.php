<?php

namespace App\Filament\Telemedicina\Resources\TelemedicinePatients\Pages;

use App\Filament\Telemedicina\Resources\TelemedicinePatients\TelemedicinePatientResource;
use App\Models\TelemedicinePatient;
use App\Models\User;
use App\Support\Telemedicine\TelemedicinePatientDataAudit;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditTelemedicinePatient extends EditRecord
{
    protected static string $resource = TelemedicinePatientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    /** @var array<string, string|null>|null foto de los datos antes de guardar (bitácora) */
    private ?array $dataBefore = null;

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
        TelemedicinePatientDataAudit::record($record->refresh(), $this->dataBefore, $user instanceof User ? $user : null, 'Telemedicina · Editar paciente');
    }

    protected function getRedirectUrl(): string
    {
        return TelemedicinePatientResource::getUrl('index');
    }

    protected function getSavedNotification(): ?Notification
    {
        $name = trim((string) ($this->getRecord()?->full_name ?? ''));

        return Notification::make()
            ->success()
            ->icon('heroicon-o-check-circle')
            ->title('Paciente actualizado')
            ->body($name !== ''
                ? 'Se guardaron los cambios de '.$name.'. Volvió al listado de pacientes.'
                : 'Los cambios del paciente ya están guardados. Volvió al listado.');
    }
}
