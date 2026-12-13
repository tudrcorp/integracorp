<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocBranchDispatches;

use App\Filament\Concerns\AuthorizesDepartmentNavigation;
use App\Filament\Operations\Resources\FarmadocBranchDispatches\Pages\ListFarmadocBranchDispatches;
use App\Filament\Operations\Resources\FarmadocBranchDispatches\Pages\ViewFarmadocBranchDispatch;
use App\Filament\Operations\Resources\FarmadocBranchDispatches\Schemas\FarmadocBranchDispatchInfolist;
use App\Filament\Operations\Resources\FarmadocBranchDispatches\Tables\FarmadocBranchDispatchesTable;
use App\Models\FarmadocBranchDispatch;
use App\Support\Filament\OperationsPanelNavigationGroups;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Descuentos en el Inventario TDG (Farmadoc) por sucursal: lo entregado en cada orden de servicio
 * (o gestión directa del médico), lo que descontó Farmadoc y lo que faltó. Solo lectura; los fallidos
 * se reintentan con el permiso de acción `reintentar-descuentos-inventario-tdg`. Acceso con el
 * permiso de menú `descuentos-inventario-tdg` de Operaciones.
 */
class FarmadocBranchDispatchResource extends Resource
{
    use AuthorizesDepartmentNavigation;

    protected static ?string $model = FarmadocBranchDispatch::class;

    protected static ?string $navigationLabel = 'Descuentos Inventario TDG';

    protected static ?string $modelLabel = 'descuento de inventario';

    protected static ?string $pluralModelLabel = 'descuentos de inventario';

    protected static ?string $slug = 'descuentos-inventario-tdg';

    protected static ?string $recordTitleAttribute = 'reference';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowDownTray;

    protected static string|UnitEnum|null $navigationGroup = OperationsPanelNavigationGroups::TDG_INVENTORY;

    protected static ?int $navigationSort = 5;

    public static function getNavigationBadge(): ?string
    {
        $failed = once(fn (): int => FarmadocBranchDispatch::query()
            ->where('status', FarmadocBranchDispatch::STATUS_FAILED)
            ->count());

        return $failed > 0 ? (string) $failed : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Descuentos fallidos: no llegaron a Farmadoc';
    }

    /**
     * @return Builder<FarmadocBranchDispatch>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'operationServiceOrder:id,order_number',
            'quote:operation_quote_generators.id,operation_quote_generators.operation_service_order_id',
            'operationCoordinationService:id,patient,ci_patient,telemedicine_case_id',
            'operationCoordinationService.telemedicineCase:id,code',
        ]);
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

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canView(Model $record): bool
    {
        return static::canAccess();
    }

    public static function infolist(Schema $schema): Schema
    {
        return FarmadocBranchDispatchInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FarmadocBranchDispatchesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFarmadocBranchDispatches::route('/'),
            'view' => ViewFarmadocBranchDispatch::route('/{record}'),
        ];
    }
}
