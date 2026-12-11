<?php

namespace App\Filament\Operations\Resources\OperationMedicationInvoices\Pages;

use App\Filament\Operations\Resources\OperationMedicationInvoices\OperationMedicationInvoiceResource;
use App\Models\OperationMedicationInvoice;
use App\Support\Filament\TabLoadingIndicator;
use App\Support\Operations\OperationInventoryListHeaders;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

class ListOperationMedicationInvoices extends ListRecords
{
    protected static string $resource = OperationMedicationInvoiceResource::class;

    protected static ?string $title = 'Facturas a pacientes';

    /**
     * Conteos por estado de esta petición (una sola consulta para todas las pestañas).
     *
     * @var array<string, int>|null
     */
    private ?array $statusCounts = null;

    public function getHeading(): string|Htmlable
    {
        $counts = $this->statusCounts();

        return OperationInventoryListHeaders::medicationInvoices([
            'total' => $counts['all'],
            'pending' => $counts[OperationMedicationInvoice::STATUS_PENDING_PAYMENT],
            'invoiced' => $counts[OperationMedicationInvoice::STATUS_INVOICED],
            'paid' => $counts[OperationMedicationInvoice::STATUS_PAID],
            'annulled' => $counts[OperationMedicationInvoice::STATUS_ANNULLED],
        ]);
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = $this->statusCounts();

        return [
            'all' => Tab::make('Todas')
                ->extraAttributes(TabLoadingIndicator::attributes())
                ->icon('heroicon-o-rectangle-stack')
                ->badge($counts['all']),
            'pending' => Tab::make('Pendientes por cobrar')
                ->extraAttributes(TabLoadingIndicator::attributes())
                ->icon('heroicon-o-clock')
                ->badge($counts[OperationMedicationInvoice::STATUS_PENDING_PAYMENT])
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('operation_medication_invoices.status', OperationMedicationInvoice::STATUS_PENDING_PAYMENT)),
            'invoiced' => Tab::make('Facturadas')
                ->extraAttributes(TabLoadingIndicator::attributes())
                ->icon('heroicon-o-document-check')
                ->badge($counts[OperationMedicationInvoice::STATUS_INVOICED])
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('operation_medication_invoices.status', OperationMedicationInvoice::STATUS_INVOICED)),
            'paid' => Tab::make('Cobradas')
                ->extraAttributes(TabLoadingIndicator::attributes())
                ->icon('heroicon-o-check-circle')
                ->badge($counts[OperationMedicationInvoice::STATUS_PAID])
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('operation_medication_invoices.status', OperationMedicationInvoice::STATUS_PAID)),
            'annulled' => Tab::make('Anuladas')
                ->extraAttributes(TabLoadingIndicator::attributes())
                ->icon('heroicon-o-no-symbol')
                ->badge($counts[OperationMedicationInvoice::STATUS_ANNULLED])
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('operation_medication_invoices.status', OperationMedicationInvoice::STATUS_ANNULLED)),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'pending';
    }

    /**
     * Cuenta sobre la misma consulta del recurso: un usuario de proveedor solo cuenta lo que puede ver.
     *
     * @return array<string, int>
     */
    private function statusCounts(): array
    {
        if ($this->statusCounts !== null) {
            return $this->statusCounts;
        }

        $rows = OperationMedicationInvoiceResource::getEloquentQuery()
            ->toBase()
            ->selectRaw('operation_medication_invoices.status as status, COUNT(*) as total')
            ->groupBy('operation_medication_invoices.status')
            ->pluck('total', 'status');

        $counts = [
            OperationMedicationInvoice::STATUS_PENDING_PAYMENT => (int) ($rows[OperationMedicationInvoice::STATUS_PENDING_PAYMENT] ?? 0),
            OperationMedicationInvoice::STATUS_INVOICED => (int) ($rows[OperationMedicationInvoice::STATUS_INVOICED] ?? 0),
            OperationMedicationInvoice::STATUS_PAID => (int) ($rows[OperationMedicationInvoice::STATUS_PAID] ?? 0),
            OperationMedicationInvoice::STATUS_ANNULLED => (int) ($rows[OperationMedicationInvoice::STATUS_ANNULLED] ?? 0),
        ];

        return $this->statusCounts = [...$counts, 'all' => (int) $rows->sum()];
    }
}
