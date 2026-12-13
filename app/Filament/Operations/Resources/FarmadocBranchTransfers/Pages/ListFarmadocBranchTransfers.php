<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocBranchTransfers\Pages;

use App\Filament\Operations\Pages\InventarioMeneGrande;
use App\Filament\Operations\Resources\FarmadocBranchTransfers\FarmadocBranchTransferResource;
use App\Jobs\RefreshFarmadocBranchTransferStatuses;
use App\Models\FarmadocBranchTransfer;
use App\Support\Filament\TabLoadingIndicator;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

class ListFarmadocBranchTransfers extends ListRecords
{
    protected static string $resource = FarmadocBranchTransferResource::class;

    protected static ?string $title = 'Traslados entre sucursales TDG';

    public function mount(): void
    {
        parent::mount();

        // Estados al día sin hacer esperar a nadie: se consultan después de responder, como mucho una vez por minuto.
        if (Cache::add('farmadoc-branch-transfers:list-refresh', true, 60)) {
            RefreshFarmadocBranchTransferStatuses::dispatchAfterResponse();
        }
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = FarmadocBranchTransfer::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $count = fn (array $statuses): int => (int) collect($statuses)->sum(fn (string $status): int => (int) ($counts[$status] ?? 0));

        $tab = fn (string $label, array $statuses, string $color): Tab => Tab::make($label)
            ->extraAttributes(TabLoadingIndicator::attributes())
            ->badge($count($statuses) ?: null)
            ->badgeColor($color)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', $statuses));

        return [
            'all' => Tab::make('Todos')->extraAttributes(TabLoadingIndicator::attributes())->badge((int) $counts->sum() ?: null),
            'open' => $tab('Abiertos', [FarmadocBranchTransfer::STATUS_SENDING, FarmadocBranchTransfer::STATUS_PENDING, FarmadocBranchTransfer::STATUS_IN_PROGRESS], 'warning'),
            'done' => $tab('Completados', [FarmadocBranchTransfer::STATUS_COMPLETED], 'success'),
            'closed' => $tab('Cancelados o rechazados', [FarmadocBranchTransfer::STATUS_CANCELLED, FarmadocBranchTransfer::STATUS_REJECTED], 'danger'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('inventory')
                ->label('Nuevo traslado')
                ->icon(Heroicon::OutlinedTruck)
                ->color('primary')
                ->visible(fn (): bool => InventarioMeneGrande::canAccess())
                ->url(fn (): string => InventarioMeneGrande::getUrl()),
        ];
    }
}
