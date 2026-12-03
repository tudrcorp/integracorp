<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\OperationAccountsPayables\Pages;

use App\Filament\Operations\Resources\OperationAccountsPayables\Actions\AccountsPayableAnnulmentActions;
use App\Models\OperationAccountsPayable;
use App\Filament\Operations\Resources\OperationAccountsPayables\Actions\AccountsPayablePaymentReceiptActions;
use App\Filament\Operations\Resources\OperationAccountsPayables\OperationAccountsPayableResource;
use App\Support\Operations\AccountsPayableInvoicePreview;
use App\Support\Operations\AccountsPayablePaymentReceiptPreview;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewOperationAccountsPayable extends ViewRecord
{
    protected static string $resource = OperationAccountsPayableResource::class;

    protected static ?string $title = 'Detalle de la factura';

    protected function getHeaderActions(): array
    {
        return [
            AccountsPayablePaymentReceiptActions::makeRecordAction()
                ->hidden(fn (OperationAccountsPayable $record): bool => $record->isAnnulled()),
            AccountsPayableInvoicePreview::action(),
            AccountsPayablePaymentReceiptPreview::action(),
            EditAction::make()
                ->label('Editar factura')
                ->icon('heroicon-o-pencil-square'),
            AccountsPayableAnnulmentActions::annul(),
            AccountsPayableAnnulmentActions::revert(),
        ];
    }
}
