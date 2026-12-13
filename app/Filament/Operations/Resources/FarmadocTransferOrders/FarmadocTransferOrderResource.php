<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocTransferOrders;

use App\Filament\Concerns\AuthorizesDepartmentNavigation;
use App\Filament\Operations\Resources\FarmadocTransferOrders\Pages\ListFarmadocTransferOrders;
use App\Filament\Operations\Resources\FarmadocTransferOrders\Pages\ViewFarmadocTransferOrder;
use App\Filament\Operations\Resources\FarmadocTransferOrders\Schemas\FarmadocTransferOrderInfolist;
use App\Filament\Operations\Resources\FarmadocTransferOrders\Tables\FarmadocTransferOrdersTable;
use App\Models\FarmadocTransferOrder;
use App\Support\Filament\OperationsPanelNavigationGroups;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Pedido de Medicamentos: reposición para la sucursal de Farmadoc que elige el analista (Farmadoc lo
 * surte con un traslado desde Las Delicias).
 * Acceso con el permiso de menú `pedidos-mene-grande` de Operaciones.
 */
class FarmadocTransferOrderResource extends Resource
{
    use AuthorizesDepartmentNavigation;

    protected static ?string $model = FarmadocTransferOrder::class;

    protected static ?string $navigationLabel = 'Pedido de Medicamentos';

    protected static ?string $modelLabel = 'pedido de medicamentos';

    protected static ?string $pluralModelLabel = 'pedidos de medicamentos';

    protected static ?string $slug = 'pedidos-mene-grande';

    protected static ?string $recordTitleAttribute = 'order_number';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = OperationsPanelNavigationGroups::TDG_INVENTORY;

    protected static ?int $navigationSort = 2;

    public static function getNavigationBadge(): ?string
    {
        $toReview = once(fn (): int => FarmadocTransferOrder::query()->where('status', FarmadocTransferOrder::STATUS_IN_PROGRESS)->count());

        return $toReview > 0 ? (string) $toReview : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'info';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Traslados en camino por validar';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canView(Model $record): bool
    {
        return static::canAccess();
    }

    public static function infolist(Schema $schema): Schema
    {
        return FarmadocTransferOrderInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FarmadocTransferOrdersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFarmadocTransferOrders::route('/'),
            'view' => ViewFarmadocTransferOrder::route('/{record}'),
        ];
    }
}
