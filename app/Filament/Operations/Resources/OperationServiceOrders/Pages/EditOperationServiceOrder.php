<?php

namespace App\Filament\Operations\Resources\OperationServiceOrders\Pages;

use App\Filament\Operations\Resources\OperationServiceOrders\OperationServiceOrderResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * La edición libre de la orden está cerrada: se corrige desde la ficha con «Acciones → Editar orden», que exige
 * motivo y deja traza en la bitácora. Esta ruta solo redirige a la ficha.
 */
class EditOperationServiceOrder extends EditRecord
{
    protected static string $resource = OperationServiceOrderResource::class;

    public function mount(int|string $record): void
    {
        throw new HttpResponseException(redirect()->to(OperationServiceOrderResource::getUrl('view', ['record' => $record])));
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
