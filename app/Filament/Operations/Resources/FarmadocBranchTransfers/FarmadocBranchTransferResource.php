<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocBranchTransfers;

use App\Filament\Concerns\AuthorizesDepartmentNavigation;
use App\Filament\Operations\Resources\FarmadocBranchTransfers\Pages\ListFarmadocBranchTransfers;
use App\Filament\Operations\Resources\FarmadocBranchTransfers\Pages\ViewFarmadocBranchTransfer;
use App\Filament\Operations\Resources\FarmadocBranchTransfers\Schemas\FarmadocBranchTransferInfolist;
use App\Filament\Operations\Resources\FarmadocBranchTransfers\Tables\FarmadocBranchTransfersTable;
use App\Models\FarmadocBranchTransfer;
use App\Support\Filament\OperationsPanelNavigationGroups;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Traslados entre sucursales TDG de Farmadoc: registro de auditoría de lo que solicitaron los
 * analistas desde Inventario TDG y de lo que decidió Farmadoc. Solo lectura (se crean desde
 * Inventario TDG). Acceso con el permiso de menú `traslados-inventario-tdg` de Operaciones, que
 * también habilita «Trasladar seleccionados» en Inventario TDG.
 */
class FarmadocBranchTransferResource extends Resource
{
    use AuthorizesDepartmentNavigation;

    protected static ?string $model = FarmadocBranchTransfer::class;

    protected static ?string $navigationLabel = 'Traslados TDG';

    protected static ?string $modelLabel = 'traslado entre sucursales';

    protected static ?string $pluralModelLabel = 'traslados entre sucursales';

    protected static ?string $slug = 'traslados-inventario-tdg';

    protected static ?string $recordTitleAttribute = 'transfer_number';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = OperationsPanelNavigationGroups::TDG_INVENTORY;

    protected static ?int $navigationSort = 3;

    public static function getNavigationBadge(): ?string
    {
        $open = once(fn (): int => FarmadocBranchTransfer::query()
            ->whereIn('status', [FarmadocBranchTransfer::STATUS_SENDING, FarmadocBranchTransfer::STATUS_PENDING, FarmadocBranchTransfer::STATUS_IN_PROGRESS])
            ->count());

        return $open > 0 ? (string) $open : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Traslados abiertos en Farmadoc';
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
        return FarmadocBranchTransferInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FarmadocBranchTransfersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFarmadocBranchTransfers::route('/'),
            'view' => ViewFarmadocBranchTransfer::route('/{record}'),
        ];
    }
}
