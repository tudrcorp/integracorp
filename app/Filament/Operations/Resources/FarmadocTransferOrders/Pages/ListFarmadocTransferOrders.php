<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocTransferOrders\Pages;

use App\Filament\Operations\Pages\InventarioMeneGrande;
use App\Filament\Operations\Pages\PedidoMeneGrande;
use App\Filament\Operations\Resources\FarmadocTransferOrders\FarmadocTransferOrderResource;
use App\Jobs\RefreshFarmadocTransferOrderStatuses;
use App\Models\FarmadocTransferOrder;
use App\Support\Filament\TabLoadingIndicator;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

class ListFarmadocTransferOrders extends ListRecords
{
    protected static string $resource = FarmadocTransferOrderResource::class;

    protected static ?string $title = 'Pedido de Medicamentos';

    public function mount(): void
    {
        parent::mount();

        // Estados al día sin hacer esperar a nadie: se consultan después de responder, como mucho una vez por minuto.
        if (Cache::add('farmadoc-transfer-orders:list-refresh', true, 60)) {
            RefreshFarmadocTransferOrderStatuses::dispatchAfterResponse();
        }
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = FarmadocTransferOrder::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $count = fn (array $statuses): int => (int) collect($statuses)->sum(fn (string $status): int => (int) ($counts[$status] ?? 0));

        $tab = fn (string $label, array $statuses, ?string $color = null): Tab => Tab::make($label)
            ->extraAttributes(TabLoadingIndicator::attributes())
            ->badge($count($statuses) ?: null)
            ->badgeColor($color ?? 'gray')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', $statuses));

        return [
            'all' => Tab::make('Todos')->extraAttributes(TabLoadingIndicator::attributes())->badge((int) $counts->sum() ?: null),
            'review' => $tab('Por validar', [FarmadocTransferOrder::STATUS_IN_PROGRESS], 'info'),
            'pending' => $tab('En Farmadoc', [FarmadocTransferOrder::STATUS_SENDING, FarmadocTransferOrder::STATUS_PENDING, FarmadocTransferOrder::STATUS_DIFFERENCE, FarmadocTransferOrder::STATUS_CANCELLED], 'warning'),
            'done' => $tab('Finalizados', [FarmadocTransferOrder::STATUS_COMPLETED], 'success'),
            'rejected' => $tab('Rechazados', [FarmadocTransferOrder::STATUS_REJECTED], 'danger'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('inventory')
                ->label('Inventario TDG')
                ->icon(Heroicon::OutlinedBuildingStorefront)
                ->color('gray')
                ->visible(fn (): bool => InventarioMeneGrande::canAccess())
                ->url(fn (): string => InventarioMeneGrande::getUrl()),
            Action::make('newOrder')
                ->label('Nuevo pedido')
                ->icon(Heroicon::OutlinedShoppingCart)
                ->color('warning')
                ->visible(fn (): bool => PedidoMeneGrande::canAccess())
                ->url(fn (): string => PedidoMeneGrande::getUrl()),
        ];
    }
}
