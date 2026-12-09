<?php

namespace App\Filament\Telemedicina\Resources\TelemedicineConsultationPatients\Pages;

use App\Filament\Telemedicina\Resources\TelemedicineConsultationPatients\TelemedicineConsultationPatientResource;
use App\Models\TelemedicineConsultationPatient;
use App\Models\TelemedicineReceiptUploadLink;
use App\Support\Filament\FilamentIosButton;
use App\Support\Telemedicine\TelemedicineReceiptLinkActions;
use App\Support\Telemedicine\TelemedicineReceiptUploadLinks;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Redirect;

class ViewTelemedicineConsultationPatient extends ViewRecord
{
    protected static string $resource = TelemedicineConsultationPatientResource::class;

    protected static ?string $title = 'Detalle de Seguimiento';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Regresar')
                ->button()
                ->icon('heroicon-s-arrow-left')
                ->color('primary')
                ->extraAttributes([
                    'class' => FilamentIosButton::extraClassForFilamentColor('primary'),
                ])
                ->url(function () {
                    return Redirect::back()->getTargetUrl();
                }),
            // Si el comprobante de la gestión directa no llegó por el link, el médico puede reenviarlo.
            TelemedicineReceiptLinkActions::resend(
                'resendReceiptLink',
                fn (mixed $record): ?TelemedicineReceiptUploadLink => $record instanceof TelemedicineConsultationPatient
                    ? (TelemedicineReceiptUploadLinks::openLinksForConsultation($record)[0] ?? null)
                    : null,
            ),
        ];
    }
}
