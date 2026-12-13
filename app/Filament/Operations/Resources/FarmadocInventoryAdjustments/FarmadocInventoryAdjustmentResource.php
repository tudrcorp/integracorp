<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocInventoryAdjustments;

use App\Filament\Concerns\AuthorizesDepartmentNavigation;
use App\Filament\Operations\Resources\FarmadocInventoryAdjustments\Pages\ListFarmadocInventoryAdjustments;
use App\Filament\Operations\Resources\FarmadocInventoryAdjustments\Pages\ViewFarmadocInventoryAdjustment;
use App\Filament\Operations\Resources\FarmadocInventoryAdjustments\Schemas\FarmadocInventoryAdjustmentInfolist;
use App\Filament\Operations\Resources\FarmadocInventoryAdjustments\Tables\FarmadocInventoryAdjustmentsTable;
use App\Models\FarmadocInventoryAdjustment;
use App\Support\Filament\OperationsPanelNavigationGroups;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Ajustes de Inventario: aumentar o disminuir la existencia de productos de una sucursal TDG de
 * Farmadoc con un motivo del catálogo de Farmadoc y una explicación. Farmadoc los aplica al instante
 * (permiso «ajustes-inventario-tdg» en su clave del API y sucursales visibles). Acceso con el permiso
 * de menú `ajustes-inventario-tdg` de Operaciones. Los registros no se editan ni se borran.
 */
class FarmadocInventoryAdjustmentResource extends Resource
{
    use AuthorizesDepartmentNavigation;

    protected static ?string $model = FarmadocInventoryAdjustment::class;

    protected static ?string $navigationLabel = 'Ajustes de Inventario';

    protected static ?string $modelLabel = 'ajuste de inventario';

    protected static ?string $pluralModelLabel = 'ajustes de inventario';

    protected static ?string $slug = 'ajustes-inventario-tdg';

    protected static ?string $recordTitleAttribute = 'adjustment_number';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = OperationsPanelNavigationGroups::TDG_INVENTORY;

    protected static ?int $navigationSort = 4;

    public static function getNavigationBadge(): ?string
    {
        $sending = once(fn (): int => FarmadocInventoryAdjustment::query()
            ->where('status', FarmadocInventoryAdjustment::STATUS_SENDING)
            ->count());

        return $sending > 0 ? (string) $sending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Ajustes sin confirmar por Farmadoc';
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
        return FarmadocInventoryAdjustmentInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FarmadocInventoryAdjustmentsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFarmadocInventoryAdjustments::route('/'),
            'view' => ViewFarmadocInventoryAdjustment::route('/{record}'),
        ];
    }
}
