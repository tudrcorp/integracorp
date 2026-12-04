<?php

declare(strict_types=1);

namespace App\Filament\Business\Resources\PlanGenerators;

use App\Filament\Business\Resources\PlanGenerators\Pages\CreatePlanGenerator;
use App\Filament\Business\Resources\PlanGenerators\Pages\EditPlanGenerator;
use App\Filament\Business\Resources\PlanGenerators\Pages\ListPlanGenerators;
use App\Filament\Business\Resources\PlanGenerators\Pages\PreAffiliationPopulation;
use App\Filament\Business\Resources\PlanGenerators\Pages\RegisterCompany;
use App\Filament\Business\Resources\PlanGenerators\Pages\ViewPlanGenerator;
use App\Filament\Business\Resources\PlanGenerators\Schemas\PlanGeneratorForm;
use App\Filament\Business\Resources\PlanGenerators\Schemas\PlanGeneratorInfolist;
use App\Filament\Business\Resources\PlanGenerators\Tables\PlanGeneratorsTable;
use App\Filament\Concerns\AuthorizesDepartmentNavigation;
use App\Models\PlanGenerator;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use UnitEnum;

class PlanGeneratorResource extends Resource
{
    use AuthorizesDepartmentNavigation;

    protected static ?string $model = PlanGenerator::class;

    protected static ?string $navigationLabel = 'Generador de Planes';

    protected static ?string $modelLabel = 'plan generado';

    protected static ?string $pluralModelLabel = 'planes generados';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = 'SOLICITUDES';

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return PlanGeneratorForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return PlanGeneratorInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PlanGeneratorsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withCount(['columns', 'rows', 'rateRows', 'derivedQuotations'])
            // La cabecera de familia de la tabla se arma con los datos del
            // registro base y con cuántas derivadas tiene. Sin este eager load
            // cada fila derivada dispararía dos consultas extra.
            ->with(['parent' => fn (BelongsTo $query): BelongsTo => $query->withCount('derivedQuotations')]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPlanGenerators::route('/'),
            'create' => CreatePlanGenerator::route('/create'),
            'view' => ViewPlanGenerator::route('/{record}'),
            'edit' => EditPlanGenerator::route('/{record}/edit'),
            'register-company' => RegisterCompany::route('/{record}/register-company'),
            'pre-affiliation-population' => PreAffiliationPopulation::route('/{record}/pre-affiliation-population'),
        ];
    }
}
