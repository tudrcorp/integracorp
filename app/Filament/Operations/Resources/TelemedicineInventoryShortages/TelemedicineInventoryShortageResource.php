<?php

namespace App\Filament\Operations\Resources\TelemedicineInventoryShortages;

use App\Filament\Concerns\AuthorizesDepartmentNavigation;
use App\Filament\Operations\Resources\TelemedicineInventoryShortages\Pages\ListTelemedicineInventoryShortages;
use App\Filament\Operations\Resources\TelemedicineInventoryShortages\Schemas\TelemedicineInventoryShortageInfolist;
use App\Filament\Operations\Resources\TelemedicineInventoryShortages\Tables\TelemedicineInventoryShortagesTable;
use App\Models\TelemedicineInventoryShortage;
use App\Support\Filament\OperationsPanelNavigationGroups;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Fallas de inventario: medicamentos que los médicos recetan en telemedicina y que no están
 * en el inventario TDG (agregados a mano) o están sin existencia. Se registran solos al
 * guardar la consulta; aquí Operaciones las consulta y las marca como revisadas.
 */
class TelemedicineInventoryShortageResource extends Resource
{
    use AuthorizesDepartmentNavigation;

    protected static ?string $model = TelemedicineInventoryShortage::class;

    protected static ?string $navigationLabel = 'Fallas de inventario';

    protected static ?string $modelLabel = 'falla de inventario';

    protected static ?string $pluralModelLabel = 'fallas de inventario';

    protected static ?string $slug = 'inventory-shortages';

    protected static ?string $recordTitleAttribute = 'medicine';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBoxXMark;

    protected static string|UnitEnum|null $navigationGroup = OperationsPanelNavigationGroups::TDG_INVENTORY;

    protected static ?int $navigationSort = 7;

    public static function getNavigationBadge(): ?string
    {
        $pending = once(fn (): int => TelemedicineInventoryShortage::query()
            ->where('status', TelemedicineInventoryShortage::STATUS_PENDING)
            ->count());

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Pendientes de revisión';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return TelemedicineInventoryShortageInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TelemedicineInventoryShortagesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTelemedicineInventoryShortages::route('/'),
        ];
    }
}
