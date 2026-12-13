<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocBranchDispatches\Pages;

use App\Filament\Operations\Resources\FarmadocBranchDispatches\FarmadocBranchDispatchResource;
use App\Models\FarmadocBranchDispatch;
use App\Support\Filament\TabLoadingIndicator;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListFarmadocBranchDispatches extends ListRecords
{
    protected static string $resource = FarmadocBranchDispatchResource::class;

    protected static ?string $title = 'Descuentos Inventario TDG';

    /**
     * Pestañas por estado, con su conteo (una sola consulta) y spinner mientras filtran.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = FarmadocBranchDispatch::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $tab = fn (string $label, string $status): Tab => Tab::make($label)
            ->extraAttributes(TabLoadingIndicator::attributes())
            ->badge((int) ($counts[$status] ?? 0) ?: null)
            ->badgeColor(FarmadocBranchDispatch::statusColor($status))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', $status));

        return [
            'all' => Tab::make('Todos')->extraAttributes(TabLoadingIndicator::attributes())->badge((int) $counts->sum() ?: null),
            'applied' => $tab('Aplicados', FarmadocBranchDispatch::STATUS_APPLIED),
            'pending' => $tab('En cola', FarmadocBranchDispatch::STATUS_PENDING),
            'failed' => $tab('Fallidos', FarmadocBranchDispatch::STATUS_FAILED),
        ];
    }
}
