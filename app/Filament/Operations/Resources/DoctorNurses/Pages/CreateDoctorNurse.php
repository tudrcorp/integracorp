<?php

namespace App\Filament\Operations\Resources\DoctorNurses\Pages;

use App\Filament\Operations\Resources\DoctorNurses\DoctorNurseResource;
use App\Filament\Operations\Resources\DoctorNurses\Schemas\DoctorNurseForm;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Components\Component;
use Illuminate\Validation\ValidationException;

class CreateDoctorNurse extends CreateRecord
{
    protected static string $resource = DoctorNurseResource::class;

    protected static ?string $title = 'Formulario de Creación del Proveedor Natural';

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    /**
     * Sin validación nativa del navegador: con pestañas, un campo inválido en una pestaña cerrada
     * (RIF vacío, varios correos) bloqueaba el envío en silencio y «Guardar» no hacía nada. El
     * servidor valida igual y avisa en qué pestaña corregir.
     */
    public function getFormContentComponent(): Component
    {
        return parent::getFormContentComponent()->extraAttributes(['novalidate' => true], merge: true);
    }

    protected function onValidationError(ValidationException $exception): void
    {
        parent::onValidationError($exception);
        DoctorNurseForm::notifyValidationErrors($exception);
    }

    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()
            ->icon('heroicon-s-check-circle')
            ->success()
            ->title('Proveedor natural creado')
            ->body('El proveedor natural ha sido creado exitosamente.');
    }
}
