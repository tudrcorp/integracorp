<?php

declare(strict_types=1);

namespace App\Filament\Business\Resources\Affiliations\RelationManagers;

use App\Filament\Business\Actions\ReactivateAffiliationAction;
use App\Filament\Business\Concerns\AssignsUpgradesWithIlsVoucher;
use App\Filament\Business\Concerns\ManagesAffiliateSpecificBusinessUnit;
use App\Filament\Business\Resources\Affiliations\Actions\RecalculateIndividualTotalsAction;
use App\Filament\Shared\Affiliations\Actions\AffiliateFichaAction;
use App\Filament\Shared\Affiliations\AffiliateMovementActions;
use App\Filament\Shared\Affiliations\CapitationCostColumn;
use App\Models\Affiliate;
use App\Models\AffiliateUpgrade;
use App\Models\Affiliation;
use App\Models\AgeRange;
use App\Models\BusinessLine;
use App\Models\BusinessUnit;
use App\Models\Plan;
use App\Support\AffiliateVaucherIlsRemainingDays;
use App\Support\AffiliationAffiliateFeeCalculator;
use App\Support\Affiliations\AffiliateFicha\AffiliateFichaData;
use App\Support\Affiliations\AffiliateSpecificBusinessUnitChanger;
use App\Support\Affiliations\PersonIdentity\DuplicatePersonIdentityException;
use App\Support\Business\CapitationPlans\AffiliateCapitationCost;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use App\Support\Filament\PatientAgeDisplay;
use App\Support\FilamentDateDisplay;
use App\Support\Plans\PlanInfantEligibility;
use App\Support\Telemedicine\TelemedicinePatientPlanBridge;
use App\Support\Upgrades\IndividualAffiliateUpgradeManager;
use App\Support\Upgrades\UpgradePricing;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AffiliatesRelationManager extends RelationManager
{
    use AssignsUpgradesWithIlsVoucher;
    use ManagesAffiliateSpecificBusinessUnit;

    protected static string $relationship = 'affiliates';

    protected static ?string $title = 'Familiares afiliados';

    protected static string|BackedEnum|null $icon = 'heroicon-s-user-group';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Datos personales')
                    ->description('Identificación y parentesco del familiar.')
                    ->icon(Heroicon::User)
                    ->schema([
                        TextInput::make('full_name')
                            ->required()
                            ->label('Nombre completo'),
                        TextInput::make('nro_identificacion')
                            ->label('Numero de Identificación')
                            ->required()
                            ->numeric(),
                        Select::make('sex')
                            ->label('Genero')
                            ->required()
                            ->options([
                                'MASCULINO' => 'MASCULINO',
                                'FEMENINO' => 'FEMENINO',
                            ]),
                        TextInput::make('email')
                            ->label('Correo Electrónico')
                            ->required()
                            ->email(),
                        TextInput::make('phone')
                            ->label('Numero de Teléfono')
                            ->required()
                            ->numeric(),
                        DatePicker::make('birth_date')
                            ->rule(PlanInfantEligibility::filamentBirthDateRule())
                            ->label('Fecha de Nacimiento')
                            ->required()
                            ->live()
                            ->format('d/m/Y')
                            ->afterStateUpdated(function (Set $set, $state) {
                                $set('age', intval(Carbon::createFromFormat('d/m/Y', $state)->diffInYears(now())));
                            }),
                        TextInput::make('age')
                            ->hint(PatientAgeDisplay::inputHint('birth_date'))
                            ->label('Edad')
                            ->required()
                            ->live()
                            ->numeric(),
                        Select::make('relationship')
                            ->label('Parentesco')
                            ->required()
                            ->options([
                                'TITULAR' => 'TITULAR',
                                'MADRE' => 'MADRE',
                                'PADRE' => 'PADRE',
                                'ESPOSA' => 'ESPOSA',
                                'ESPOSO' => 'ESPOSO',
                                'HIJO' => 'HIJO',
                                'HIJA' => 'HIJA',
                                'OTRO' => 'OTRO',
                            ]),
                        Textarea::make('address')
                            ->label('Dirección')
                            ->columnSpanFull()
                            ->required()
                            ->autosize(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                Section::make('Plan de afiliación')
                    ->description('Cobertura, tarifa y frecuencia de pago.')
                    ->icon(Heroicon::ClipboardDocumentList)
                    ->schema([
                        Fieldset::make('Plan de afiliación')
                            ->schema([
                                Select::make('plan_id')
                                    ->required()
                                    ->validationMessages([
                                        'required' => 'Campo Obligatorio',
                                    ])
                                    ->options(function () {
                                        return Plan::all()->pluck('description', 'id');
                                    })
                                    ->label('Planes')
                                    ->validationMessages([
                                        'required' => 'Campo Obligatorio',
                                    ])
                                    ->preload()
                                    ->placeholder('Seleccione plan(es)'),

                                Select::make('age_range_id')
                                    ->required()
                                    ->validationMessages([
                                        'required' => 'Campo Obligatorio',
                                    ])
                                    ->label('Rango de edad')
                                    ->options(fn (Get $get): array => AgeRange::query()
                                        ->where('plan_id', $get('plan_id'))
                                        ->pluck('range', 'id')
                                        ->all())
                                    ->searchable()
                                    ->validationMessages([
                                        'required' => 'Campo Obligatorio',
                                    ])
                                    ->prefixIcon('heroicon-s-globe-europe-africa')
                                    ->preload(),

                                Select::make('coverage_id')
                                    ->validationMessages([
                                        'required' => 'Campo Obligatorio',
                                    ])
                                    ->label('Cobertura')
                                    ->options(function (get $get) {
                                        if ($get('age_range_id') == 1 || $get('age_range_id') == null) {
                                            return [];
                                        }
                                        $arrayFee = AgeRange::where('plan_id', $get('plan_id'))->where('id', $get('age_range_id'))->with('fees')->get()->toArray();

                                        return collect($arrayFee[0]['fees'])->pluck('coverage', 'coverage_id');
                                    })
                                    ->searchable()
                                    ->prefixIcon('heroicon-s-globe-europe-africa')
                                    ->preload(),

                                TextInput::make('fee')
                                    ->required()
                                    ->validationMessages([
                                        'required' => 'Campo Obligatorio',
                                    ])
                                    ->label('Tarifa Anual')
                                    ->helperText(fn (?Affiliate $record): ?string => $record !== null && IndividualAffiliateUpgradeManager::activeTotalFor($record) > 0
                                        ? 'Incluye '.UpgradePricing::money(IndividualAffiliateUpgradeManager::activeTotalFor($record)).' de upgrades. Para quitarlos use «Quitar upgrade».'
                                        : null)
                                    ->live(onBlur: true)
                                    ->prefixIcon('heroicon-s-globe-europe-africa'),
                                Select::make('payment_frequency')

                                    ->required()
                                    ->validationMessages([
                                        'required' => 'Campo Obligatorio',
                                    ])
                                    ->label('Frecuencia de pago')
                                    ->live(onBlur: true)
                                    ->options([
                                        'ANUAL' => 'ANUAL',
                                        'SEMESTRAL' => 'SEMESTRAL',
                                        'TRIMESTRAL' => 'TRIMESTRAL',
                                        'MENSUAL' => 'MENSUAL',
                                    ])
                                    ->searchable()
                                    ->prefixIcon('heroicon-s-globe-europe-africa')
                                    ->validationMessages([
                                        'required' => 'Campo Obligatorio',
                                    ])
                                    ->preload()
                                    ->afterStateUpdated(function (Set $set, $state, Get $get) {
                                        if ($state == 'ANUAL') {
                                            $set('total_amount', $get('fee'));
                                        }
                                        if ($state == 'SEMESTRAL') {
                                            $set('total_amount', $get('fee') / 2);
                                        }
                                        if ($state == 'TRIMESTRAL') {
                                            $set('total_amount', $get('fee') / 4);
                                        }
                                        if ($state == 'MENSUAL') {
                                            $set('total_amount', $get('fee') / 12);
                                        }
                                    }),
                                TextInput::make('total_amount')
                                    ->required()
                                    ->validationMessages([
                                        'required' => 'Campo Obligatorio',
                                    ])
                                    ->label('Monto Total')
                                    ->live()
                                    ->numeric()
                                    ->disabled()
                                    ->dehydrated()
                                    ->prefixIcon('heroicon-s-globe-europe-africa')
                                    ->validationMessages([
                                        'required' => 'Campo Obligatorio',
                                    ]),
                            ])
                            ->columnSpanFull()
                            ->columns(2),
                    ])
                    ->columnSpanFull(),
                Section::make('Voucher ILS')
                    ->description('Cobertura internacional de servicios, si aplica.')
                    ->icon(Heroicon::Ticket)
                    ->schema([
                        Fieldset::make('Voucher ILS')
                            ->schema([
                                Grid::make()->schema([
                                    TextInput::make('vaucherIls')
                                        ->label('Vaucher ILS'),
                                    DatePicker::make('dateInit')
                                        ->label('Desde')
                                        ->live()
                                        ->format('d-m-Y')
                                        ->afterStateUpdated(function (Set $set, Get $get): void {
                                            $days = AffiliateVaucherIlsRemainingDays::remainingDaysUntilEnd($get('dateEnd'));
                                            $set('numberDays', $days ?? 0);
                                        }),
                                    DatePicker::make('dateEnd')
                                        ->label('Hasta')
                                        ->live()
                                        ->format('d-m-Y')
                                        ->afterStateUpdated(function (Set $set, Get $get): void {
                                            $days = AffiliateVaucherIlsRemainingDays::remainingDaysUntilEnd($get('dateEnd'));
                                            $set('numberDays', $days ?? 0);
                                        }),
                                    TextInput::make('numberDays')
                                        ->label('Dias Restantes')
                                        ->disabled()
                                        ->dehydrated(),
                                ])->columnSpanFull()->columns(3),
                                Grid::make(1)->schema([
                                    FileUpload::make('document_ils')
                                        ->label('Documento/Comprobante ILS')
                                        ->required(),
                                ]),
                            ])
                            ->columnSpanFull()
                            ->columns(2),
                        Hidden::make('created_by')->default(fn (): string => Auth::user()?->name ?? ''),
                        Hidden::make('status')->default('ACTIVO'),
                    ])
                    ->columnSpanFull(),
                ...AffiliateMovementActions::includeFields(
                    fn (): Affiliation => $this->getOwnerRecord(),
                    fn (Get $get): Affiliate => (new Affiliate)->forceFill([
                        'affiliation_id' => $this->getOwnerRecord()->getKey(),
                        'full_name' => (string) $get('full_name'),
                        'nro_identificacion' => (string) $get('nro_identificacion'),
                        'plan_id' => $get('plan_id'),
                        'coverage_id' => $get('coverage_id'),
                        'age' => $get('age'),
                        'fee' => (float) $get('fee'),
                        'status' => 'ACTIVO',
                    ]),
                ),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('full_name')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with([
                    'plan',
                    'ageRange',
                    'coverage',
                    'businessLine:id,definition',
                    'businessUnit:id,definition',
                    'activeUpgrades',
                ])
                ->withActiveUpgradesTotal()
                ->orderByRaw("CASE WHEN relationship = 'TITULAR' THEN 0 ELSE 1 END")
                ->orderBy('full_name'))
            ->heading('Carga familiar')
            ->description('Familiares vinculados a esta afiliación. La unidad y línea en verde coinciden con la afiliación; en ámbar están pendientes de sincronizar.')
            ->emptyStateHeading('Sin familiares registrados')
            ->emptyStateDescription('Agregue un familiar con el botón superior o complete la pre-afiliación.')
            ->emptyStateIcon(Heroicon::UserGroup)
            ->striped()
            ->defaultPaginationPageOption(25)
            ->paginationPageOptions([10, 25, 50])
            ->columns([
                TextColumn::make('relationship')
                    ->label('Parentesco')
                    ->icon(Heroicon::UserCircle)
                    ->badge()
                    ->color(fn (string $state): string => $state === 'TITULAR' ? 'primary' : 'gray')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('full_name')
                    ->label('Nombre completo')
                    ->icon(Heroicon::User)
                    ->weight(FontWeight::SemiBold)
                    ->wrap()
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->copyMessage('Nombre copiado')
                    ->extraCellAttributes(['class' => 'min-w-44 sm:min-w-56']),
                TextColumn::make('nro_identificacion')
                    ->label('C.I.')
                    ->icon(Heroicon::Identification)
                    ->fontFamily(FontFamily::Mono)
                    ->searchable()
                    ->copyable()
                    ->copyMessage('C.I. copiada'),
                TextColumn::make('age')
                    ->formatStateUsing(PatientAgeDisplay::formatter('birth_date'))
                    ->label('Edad')
                    ->alignCenter()
                    ->sortable(),
                TextColumn::make('birth_date')
                    ->label('Nacimiento')
                    ->icon(Heroicon::CalendarDays)
                    ->formatStateUsing(fn (mixed $state): ?string => FilamentDateDisplay::toDmy($state))
                    ->toggleable(),
                TextColumn::make('sex')
                    ->label('Sexo')
                    ->badge()
                    ->color('gray')
                    ->toggleable(),
                TextColumn::make('status')
                    ->label('Estatus')
                    ->icon(Heroicon::Signal)
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'ACTIVO' => 'success',
                        'INACTIVO', 'EXCLUIDO' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('plan.description')
                    ->label('Plan')
                    ->icon(Heroicon::ClipboardDocumentList)
                    ->badge()
                    ->color('success')
                    ->searchable()
                    ->limit(24)
                    ->tooltip(fn (Affiliate $record): ?string => strlen((string) ($record->plan?->description ?? '')) > 24
                        ? $record->plan?->description
                        : null),
                TextColumn::make('business_unit_id')
                    ->label('Unidad de negocio')
                    ->icon(Heroicon::BuildingOffice2)
                    ->formatStateUsing(fn (Affiliate $record): string => filled($record->businessUnit?->definition)
                        ? (string) $record->businessUnit->definition
                        : '—')
                    ->description(fn (Affiliate $record): ?string => filled($record->business_unit_id)
                        ? 'ID: '.$record->business_unit_id
                        : 'Sin asignar')
                    ->badge()
                    ->color(fn (Affiliate $record): string => $this->businessContextBadgeColor(
                        $record->business_unit_id,
                        $this->getOwnerRecord()->business_unit_id,
                    ))
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHas('businessUnit', fn (Builder $unitQuery): Builder => $unitQuery->where('definition', 'like', "%{$search}%"));
                    })
                    ->sortable(),
                $this->specificBusinessUnitColumn(),
                TextColumn::make('business_line_id')
                    ->label('Línea de servicio')
                    ->icon(Heroicon::QueueList)
                    ->formatStateUsing(fn (Affiliate $record): string => filled($record->businessLine?->definition)
                        ? (string) $record->businessLine->definition
                        : '—')
                    ->description(fn (Affiliate $record): ?string => filled($record->business_line_id)
                        ? 'ID: '.$record->business_line_id
                        : 'Sin asignar')
                    ->badge()
                    ->color(fn (Affiliate $record): string => $this->businessContextBadgeColor(
                        $record->business_line_id,
                        $this->getOwnerRecord()->business_line_id,
                    ))
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHas('businessLine', fn (Builder $lineQuery): Builder => $lineQuery->where('definition', 'like', "%{$search}%"));
                    })
                    ->sortable(),
                IconColumn::make('sync_status')
                    ->label('Sync')
                    ->alignment(Alignment::Center)
                    ->getStateUsing(fn (Affiliate $record): bool => $this->affiliateBusinessContextIsSynced($record))
                    ->boolean()
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-exclamation-triangle')
                    ->trueColor('success')
                    ->falseColor('warning')
                    ->tooltip(fn (Affiliate $record): string => $this->affiliateBusinessContextIsSynced($record)
                        ? 'Unidad y línea coinciden con la afiliación'
                        : 'Pendiente de sincronizar con la afiliación'),
                TextColumn::make('fee')
                    ->label('Tarifa anual')
                    ->icon(Heroicon::CurrencyDollar)
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' US$')
                    ->description(fn (Affiliate $record): ?string => self::upgradesBreakdown($record))
                    ->tooltip(fn (Affiliate $record): ?string => self::upgradesTooltip($record))
                    ->sortable(),
                TextColumn::make('total_amount')
                    ->label('Monto período')
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' US$')
                    ->sortable(),
                TextColumn::make('payment_frequency')
                    ->label('Frecuencia')
                    ->badge()
                    ->color('info')
                    ->toggleable(),
                TextColumn::make('phone')
                    ->label('Teléfono')
                    ->icon(Heroicon::Phone)
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('email')
                    ->label('Correo')
                    ->icon(Heroicon::Envelope)
                    ->copyable()
                    ->limit(28)
                    ->tooltip(fn (Affiliate $record): ?string => strlen((string) ($record->email ?? '')) > 28 ? $record->email : null)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('address')
                    ->label('Dirección')
                    ->icon(Heroicon::MapPin)
                    ->wrap()
                    ->lineClamp(2)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('ageRange.range')
                    ->label('Rango edad')
                    ->badge()
                    ->color('gray')
                    ->toggleable(isToggledHiddenByDefault: true),
                CapitationCostColumn::make(fn (Model $record, mixed $livewire): mixed => AffiliateCapitationCost::forAffiliate($record, self::ownerAffiliation($livewire))),
                TextColumn::make('coverage.price')
                    ->label('Cobertura')
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' US$')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('vaucherIls')
                    ->label('Voucher ILS')
                    ->badge()
                    ->color('warning')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('dateInit')
                    ->label('ILS desde')
                    ->formatStateUsing(fn (mixed $state): ?string => FilamentDateDisplay::toDmy($state))
                    ->badge()
                    ->color('warning')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('dateEnd')
                    ->label('ILS hasta')
                    ->formatStateUsing(fn (mixed $state): ?string => FilamentDateDisplay::toDmy($state))
                    ->badge()
                    ->color('warning')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('numberDays')
                    ->label('Días ILS')
                    ->suffix(' días')
                    ->badge()
                    ->color('warning')
                    ->getStateUsing(function (Affiliate $record): string {
                        if ($record->dateEnd === null) {
                            return '—';
                        }
                        $days = AffiliateVaucherIlsRemainingDays::remainingDaysUntilEnd($record->dateEnd);

                        return $days === null ? '—' : (string) $days;
                    })
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('document_ils')
                    ->alignment(Alignment::Center)
                    ->label('Doc. ILS')
                    ->icon(fn (Affiliate $record): string => $record->document_ils !== null
                        ? 'heroicon-o-check-circle'
                        : 'heroicon-o-x-circle')
                    ->color(fn (Affiliate $record): string => $record->document_ils !== null
                        ? 'success'
                        : 'danger')
                    ->url(fn (Affiliate $record): ?string => $record->document_ils
                        ? asset('storage/'.$record->document_ils)
                        : null)
                    ->openUrlInNewTab()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Estatus')
                    ->options([
                        'ACTIVO' => 'Activo',
                        'INACTIVO' => 'Inactivo',
                        'EXCLUIDO' => 'Excluido',
                    ])
                    ->native(false),
                SelectFilter::make('relationship')
                    ->label('Parentesco')
                    ->options([
                        'TITULAR' => 'Titular',
                        'CONYUGE' => 'Cónyuge',
                        'HIJO' => 'Hijo',
                        'HIJA' => 'Hija',
                        'PADRE' => 'Padre',
                        'MADRE' => 'Madre',
                        'OTRO' => 'Otro',
                    ])
                    ->native(false),
                SelectFilter::make('business_unit_id')
                    ->label('Unidad de negocio')
                    ->options(fn (): array => BusinessUnit::query()->orderBy('definition')->pluck('definition', 'id')->all())
                    ->searchable()
                    ->preload()
                    ->native(false),
                SelectFilter::make('business_line_id')
                    ->label('Línea de servicio')
                    ->options(fn (): array => BusinessLine::query()->orderBy('definition')->pluck('definition', 'id')->all())
                    ->searchable()
                    ->preload()
                    ->native(false),
                Filter::make('business_context_sync')
                    ->label('Sincronización')
                    ->form([
                        Select::make('value')
                            ->label('Estado')
                            ->options([
                                'synced' => 'Sincronizado con afiliación',
                                'pending' => 'Pendiente de sincronizar',
                            ])
                            ->native(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;

                        if (blank($value)) {
                            return $query;
                        }

                        $owner = $this->getOwnerRecord();

                        return match ($value) {
                            'synced' => $query
                                ->where('business_unit_id', $owner->business_unit_id)
                                ->where('business_line_id', $owner->business_line_id),
                            'pending' => $query->where(function (Builder $pendingQuery) use ($owner): void {
                                $pendingQuery
                                    ->whereNull('business_unit_id')
                                    ->orWhereNull('business_line_id')
                                    ->orWhere('business_unit_id', '!=', $owner->business_unit_id)
                                    ->orWhere('business_line_id', '!=', $owner->business_line_id);
                            }),
                            default => $query,
                        };
                    })
                    ->indicateUsing(function (array $data): array {
                        return match ($data['value'] ?? null) {
                            'synced' => ['synced' => 'Sincronizado con afiliación'],
                            'pending' => ['pending' => 'Pendiente de sincronizar'],
                            default => [],
                        };
                    }),
            ])
            ->recordActions([
                ReactivateAffiliationAction::forAffiliate(),
                ActionGroup::make([
                    AffiliateFichaAction::make(AffiliateFichaData::KIND_INDIVIDUAL),
                    Action::make('upload_info_ils')
                        ->label('Voucher ILS')
                        ->color('info')
                        ->icon(Heroicon::Ticket)
                        ->modalWidth(Width::TwoExtraLarge)
                        ->modalHeading('Activar cobertura ILS')
                        ->modalDescription('Indique vigencia y adjunte el comprobante del voucher.')
                        ->form([
                            Section::make('Datos del voucher')
                                ->description('Todos los campos son obligatorios.')
                                ->icon(Heroicon::CheckCircle)
                                ->schema([
                                    Grid::make(2)->schema([
                                        TextInput::make('vaucherIls')
                                            ->label('Vaucher ILS')
                                            ->required(),
                                    ]),
                                    Grid::make(3)->schema([
                                        DatePicker::make('dateInit')
                                            ->label('Desde')
                                            ->live()
                                            ->format('d/m/Y')
                                            ->afterStateUpdated(function (Set $set, Get $get): void {
                                                $days = AffiliateVaucherIlsRemainingDays::remainingDaysUntilEnd($get('dateEnd'));
                                                $set('numberDays', $days ?? 0);
                                            })
                                            ->required(),
                                        DatePicker::make('dateEnd')
                                            ->label('Hasta')
                                            ->live()
                                            ->format('d/m/Y')
                                            ->afterStateUpdated(function (Set $set, Get $get): void {
                                                $days = AffiliateVaucherIlsRemainingDays::remainingDaysUntilEnd($get('dateEnd'));
                                                $set('numberDays', $days ?? 0);
                                            })
                                            ->required(),
                                        TextInput::make('numberDays')
                                            ->label('Dias Restantes')
                                            ->disabled()
                                            ->dehydrated()
                                            ->required(),

                                    ]),
                                    Grid::make(1)->schema([
                                        FileUpload::make('document_ils')
                                            ->label('Documento/Comprobante ILS')
                                            ->required(),
                                    ]),
                                ]),
                        ])
                        ->action(function (Affiliate $record, array $data): void {

                            try {

                                $record->update([
                                    'vaucherIls' => $data['vaucherIls'],
                                    'dateInit' => $data['dateInit'],
                                    'dateEnd' => $data['dateEnd'],
                                    'numberDays' => AffiliateVaucherIlsRemainingDays::remainingDaysUntilEnd($data['dateEnd']) ?? 0,
                                    'document_ils' => $data['document_ils'],
                                ]);

                                Notification::make()
                                    ->success()
                                    ->title('Voucher ILS activado')
                                    ->icon(Heroicon::CheckCircle)
                                    ->send();
                            } catch (DuplicatePersonIdentityException $duplicatePerson) {
                                throw $duplicatePerson;
                            } catch (\Throwable $th) {
                                Notification::make()
                                    ->danger()
                                    ->title('Error al activar ILS')
                                    ->body('No se pudo guardar el voucher. Intente nuevamente.')
                                    ->send();
                            }
                        })
                        ->hidden(fn (Affiliate $record): bool => $record->vaucherIls !== null || ! self::userIsBusinessAdmin()),

                    EditAction::make()
                        ->hidden(fn (): bool => ! self::userIsBusinessAdmin())
                        ->label('Editar')
                        ->icon(Heroicon::PencilSquare)
                        ->color('warning')
                        ->modalWidth(Width::SevenExtraLarge)
                        ->modalHeading('Editar familiar')
                        ->modalDescription('Actualice datos personales, plan y montos. Los cambios recalculan los totales de la afiliación.')
                        ->after(function (Affiliate $record, array $data): void {
                            try {
                                $record->refresh();

                                $annualFee = (float) ($data['fee'] ?? 0);
                                $frequency = (string) ($data['payment_frequency'] ?? 'ANUAL');

                                $recalculatedTotal = $this->totalAmountForPaymentFrequency($annualFee, $frequency);

                                $record->update([
                                    'plan_id' => $data['plan_id'],
                                    'coverage_id' => $data['coverage_id'],
                                    'age_range_id' => $data['age_range_id'],
                                    'fee' => $annualFee,
                                    'total_amount' => $recalculatedTotal,
                                    'payment_frequency' => $frequency,
                                ]);
                                TelemedicinePatientPlanBridge::syncFromAffiliate($record);

                                $owner = $this->getOwnerRecord();
                                $owner->plan_id = (int) $data['plan_id'];
                                $owner->coverage_id = (int) $data['coverage_id'];
                                $owner->payment_frequency = $frequency;
                                $this->recalculateAffiliationTotalsFromAffiliates($owner);

                            } catch (DuplicatePersonIdentityException $duplicatePerson) {
                                throw $duplicatePerson;
                            } catch (\Throwable) {
                                Notification::make()
                                    ->danger()
                                    ->title('Error al actualizar')
                                    ->body('No se pudieron guardar los cambios del familiar.')
                                    ->send();
                            }
                        }),

                    AffiliateMovementActions::exclude(fn (): Affiliation => $this->getOwnerRecord(), 'business.affiliates', fn (): bool => self::userIsBusinessAdmin()),

                    Action::make('asociated_amount_affiliation')
                        ->label('Asociar montos')
                        ->color('success')
                        ->icon(Heroicon::Cog6Tooth)
                        ->requiresConfirmation()
                        ->modalHeading('Asociar montos de la afiliación')
                        ->modalDescription('Asigna plan, cobertura y tarifa según la edad del familiar y la cobertura de la afiliación.')
                        ->action(function (Affiliate $record): void {
                            $affiliation = Affiliation::query()->findOrFail($record->affiliation_id);
                            $calculator = app(AffiliationAffiliateFeeCalculator::class);

                            if (! $calculator->isInitialPlanWithoutCoverage($affiliation) && blank($affiliation->coverage_id)) {
                                Notification::make()
                                    ->danger()
                                    ->title('Cobertura no definida')
                                    ->body('La afiliación no tiene cobertura asociada. Defínala antes de asociar montos.')
                                    ->send();

                                return;
                            }

                            $affiliateAge = $calculator->resolveAffiliateAge($record);

                            if ($affiliateAge === null) {
                                Notification::make()
                                    ->danger()
                                    ->title('Edad no disponible')
                                    ->body('El familiar debe tener edad o fecha de nacimiento para calcular la tarifa.')
                                    ->send();

                                return;
                            }

                            $fee = $calculator->resolveFeeForAffiliateAge($affiliation, $affiliateAge);

                            if ($fee === null) {
                                $context = $calculator->isInitialPlanWithoutCoverage($affiliation)
                                    ? 'plan inicial (sin cobertura)'
                                    : "cobertura #{$affiliation->coverage_id}";

                                Notification::make()
                                    ->danger()
                                    ->title('Tarifa no encontrada')
                                    ->body("No hay tarifa para {$context} y edad {$affiliateAge} años.")
                                    ->send();

                                return;
                            }

                            try {
                                if (! $calculator->applyAmountsToAffiliate($affiliation, $record)) {
                                    Notification::make()
                                        ->danger()
                                        ->title('Error al asociar')
                                        ->body('No se pudieron guardar los montos del familiar.')
                                        ->send();

                                    return;
                                }

                                $calculator->recalculateAffiliationTotalsFromAffiliates($affiliation);

                                $annualFee = (float) $fee->price;
                                $periodAmount = $calculator->totalAmountForPaymentFrequency(
                                    $annualFee,
                                    (string) ($affiliation->payment_frequency ?? 'ANUAL'),
                                );

                                Notification::make()
                                    ->success()
                                    ->title('Montos asociados')
                                    ->body("Tarifa anual US$ {$annualFee} ({$fee->range}) · período US$ {$periodAmount}.")
                                    ->icon(Heroicon::CheckCircle)
                                    ->send();
                            } catch (DuplicatePersonIdentityException $duplicatePerson) {
                                throw $duplicatePerson;
                            } catch (\Throwable) {
                                Notification::make()
                                    ->danger()
                                    ->title('Error al asociar')
                                    ->body('No se pudieron guardar los montos del familiar.')
                                    ->send();
                            }
                        })
                        ->hidden(fn (): bool => ! self::userIsBusinessAdmin()),

                    $this->addUpgradeWithVoucherAction(fn (Affiliate $record): bool => self::userCanManageUpgrades() && $record->status !== 'INACTIVO'),
                    Action::make('remove_upgrades')
                        ->label('Quitar upgrade')
                        ->icon(Heroicon::MinusCircle)
                        ->color('danger')
                        ->modalWidth(Width::TwoExtraLarge)
                        ->modalIcon(Heroicon::MinusCircle)
                        ->modalHeading(fn (Affiliate $record): string => 'Quitar upgrade a '.IndividualAffiliateUpgradeManager::labelFor($record))
                        ->modalDescription('El monto de cada upgrade seleccionado se descuenta de la tarifa anual del afiliado y de los totales de la afiliación; si se había sumado a un aviso que sigue por pagar, se descuenta de él. El upgrade queda inactivo en el historial.')
                        ->modalSubmitActionLabel('Quitar seleccionados')
                        ->form(fn (Affiliate $record): array => [
                            CheckboxList::make('upgrade_ids')
                                ->label('Upgrades activos')
                                ->options(self::activeUpgradeOptions($record))
                                ->required()
                                ->validationMessages(['required' => 'Seleccione al menos un upgrade.'])
                                ->bulkToggleable(),
                        ])
                        ->action(function (array $data): void {
                            $this->runRemoveUpgrades(array_map('intval', (array) ($data['upgrade_ids'] ?? [])));
                        })
                        ->visible(fn (Affiliate $record): bool => self::userCanManageUpgrades()
                            && IndividualAffiliateUpgradeManager::activeTotalFor($record) > 0),

                    $this->changeSpecificBusinessUnitAction(),
                    $this->specificBusinessUnitHistoryAction(),
                ])
                    ->icon(Heroicon::EllipsisVertical)
                    ->hidden(fn (): bool => $this->getOwnerRecord()->status === 'EXCLUIDO'),

            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    CapitationCostColumn::bulkAction(),
                    $this->changeSpecificBusinessUnitBulkAction(),
                    $this->addUpgradeWithVoucherBulkAction(fn (): bool => self::userCanManageUpgrades()),
                    BulkAction::make('remove_upgrade_bulk')
                        ->label('Quitar upgrade')
                        ->icon(Heroicon::MinusCircle)
                        ->color('danger')
                        ->modalWidth(Width::TwoExtraLarge)
                        ->modalIcon(Heroicon::MinusCircle)
                        ->modalHeading('Quitar upgrade a los familiares seleccionados')
                        ->modalDescription('Se quita el upgrade elegido en cada familiar seleccionado que lo tenga activo. Su monto se descuenta de su tarifa anual y de los totales de la afiliación; si se había sumado a un aviso que sigue por pagar, se descuenta de él.')
                        ->modalSubmitActionLabel('Quitar seleccionados')
                        ->form(function (Collection $records): array {
                            $options = collect(IndividualAffiliateUpgradeManager::activeUpgradesAmong($this->getOwnerRecord(), array_map('intval', $records->modelKeys())))
                                ->mapWithKeys(fn (array $row, int $upgradeId): array => [
                                    $upgradeId => $row['name'].' ('.$row['total'].' '.($row['total'] === 1 ? 'familiar' : 'familiares').')',
                                ])
                                ->all();

                            return [
                                CheckboxList::make('upgrade_ids')
                                    ->label('Upgrades activos entre los seleccionados')
                                    ->options($options)
                                    ->required()
                                    ->validationMessages(['required' => 'Seleccione al menos un upgrade.'])
                                    ->helperText($options === [] ? 'Ninguno de los familiares seleccionados tiene upgrades activos.' : null)
                                    ->bulkToggleable(),
                            ];
                        })
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records, array $data): void {
                            $this->runRemoveUpgrades(IndividualAffiliateUpgradeManager::activeAssignmentIdsForUpgrades(
                                $this->getOwnerRecord(),
                                array_map('intval', $records->modelKeys()),
                                (array) ($data['upgrade_ids'] ?? []),
                            ));
                        })
                        ->visible(fn (): bool => self::userCanManageUpgrades()),
                ]),
            ])
            ->headerActions([
                RecalculateIndividualTotalsAction::forOwner(fn (): Affiliation => $this->getOwnerRecord()),
                CreateAction::make()
                    ->label('Agregar familiar')
                    ->icon(Heroicon::UserPlus)
                    ->color('success')
                    ->createAnother(false)
                    ->modalWidth(Width::SevenExtraLarge)
                    ->modalHeading('Nuevo familiar')
                    ->modalDescription('Complete los datos del familiar y el plan. Los totales de la afiliación se actualizarán al guardar.')
                    ->mutateFormDataUsing(function (array $data): array {
                        $owner = $this->getOwnerRecord();
                        $data['business_unit_id'] = $owner->business_unit_id;
                        $data['business_line_id'] = $owner->business_line_id;
                        $data['specific_business_unit'] = $owner->specific_business_unit;

                        return $data;
                    })
                    ->using(function (array $data, CreateAction $action): Affiliate {
                        $owner = $this->getOwnerRecord();

                        try {
                            return DB::transaction(function () use ($data, $owner): Affiliate {
                                $affiliate = new Affiliate;
                                $affiliate->fill(AffiliateMovementActions::strip($data));
                                $affiliate->forceFill(['affiliation_id' => $owner->getKey(), 'status' => 'ACTIVO']);
                                $affiliate->save();
                                AffiliateMovementActions::notifyDone(AffiliateMovementActions::registerInclusion($owner, $affiliate, $data, 'business.affiliates'));

                                return $affiliate;
                            });
                        } catch (\RuntimeException $exception) {
                            if ($exception instanceof DuplicatePersonIdentityException) {
                                throw $exception;
                            }

                            Notification::make()->title('No se incluyó al familiar')->body($exception->getMessage())->danger()->persistent()->send();
                            $action->halt();

                            throw $exception;
                        }
                    })
                    ->successNotification(null)
                    ->hidden(fn (): bool => ! in_array('SUPERADMIN', Auth::user()?->departament ?? [], true)),

            ]);
    }

    public function totalAmountForPaymentFrequency(float $annualFee, string $frequency): float
    {
        return app(AffiliationAffiliateFeeCalculator::class)
            ->totalAmountForPaymentFrequency($annualFee, $frequency);
    }

    public function recalculateAffiliationTotalsFromAffiliates(Affiliation $owner): void
    {
        app(AffiliationAffiliateFeeCalculator::class)
            ->recalculateAffiliationTotalsFromAffiliates($owner);
    }

    private static function userIsBusinessAdmin(): bool
    {
        return (int) (Auth::user()?->is_business_admin ?? 0) === 1;
    }

    /**
     * SUPERADMIN siempre; el resto de analistas de Negocios solo con el permiso asignado.
     */
    private static function userCanManageUpgrades(): bool
    {
        return BusinessFilamentActionAccess::userCan(
            BusinessFilamentActionPermissionRegistry::MANAGE_INDIVIDUAL_AFFILIATE_UPGRADES,
        );
    }

    /**
     * @param  list<int>  $affiliateIds
     * @return array<string, mixed>
     */
    protected function upgradeManagerPreview(array $affiliateIds, mixed $coverageId, ?string $billingChoice = null): array
    {
        return IndividualAffiliateUpgradeManager::preview($this->getOwnerRecord(), $affiliateIds, $coverageId, $billingChoice);
    }

    /**
     * @param  list<int>  $affiliateIds
     * @param  array<int, array<string, mixed>>  $vouchers
     * @return array{affiliates_updated: int, upgrades_created: int, annual_delta: float, collections_adjusted: int, skipped: list<array<string, string>>}
     */
    protected function upgradeManagerAdd(array $affiliateIds, mixed $coverageId, array $vouchers, ?string $billingChoice = null): array
    {
        return IndividualAffiliateUpgradeManager::add($this->getOwnerRecord(), $affiliateIds, [$coverageId], null, $vouchers, $billingChoice);
    }

    protected function upgradeAffiliateLabel(Model $affiliate): string
    {
        return $affiliate instanceof Affiliate ? IndividualAffiliateUpgradeManager::labelFor($affiliate) : 'el afiliado';
    }

    /**
     * @param  list<int>  $upgradeIds
     */
    private function runRemoveUpgrades(array $upgradeIds): void
    {
        $owner = $this->getOwnerRecord();

        try {
            $result = IndividualAffiliateUpgradeManager::deactivate($owner, $upgradeIds);
        } catch (\InvalidArgumentException $exception) {
            Notification::make()->warning()->title('Sin upgrades que quitar')->body($exception->getMessage())->send();

            return;
        } catch (DuplicatePersonIdentityException $duplicatePerson) {
            throw $duplicatePerson;
        } catch (\Throwable $throwable) {
            Log::error('NEGOCIOS-AFILIACIONES-INDIVIDUALES: Error al quitar upgrades.', [
                'affiliation_id' => $owner->getKey(),
                'error' => $throwable->getMessage(),
            ]);

            Notification::make()
                ->danger()
                ->title('No se pudo quitar el upgrade')
                ->body($throwable instanceof \RuntimeException ? $throwable->getMessage() : 'No se aplicó ningún cambio. Intente de nuevo o contacte a soporte.')
                ->send();

            return;
        }

        Notification::make()
            ->success()
            ->title('Upgrade quitado')
            ->body(implode(' ', [
                $result['upgrades_removed'].' '.($result['upgrades_removed'] === 1 ? 'upgrade quitado' : 'upgrades quitados')
                    .' en '.$result['affiliates_updated'].' '.($result['affiliates_updated'] === 1 ? 'familiar' : 'familiares').'.',
                ...self::ownerImpactLines($result),
            ]))
            ->send();
    }

    /**
     * @param  array{annual_delta: float, collections_adjusted: int}  $result
     * @return list<string>
     */
    private static function ownerImpactLines(array $result): array
    {
        $lines = [];

        if (abs($result['annual_delta']) >= 0.01) {
            $lines[] = 'Tarifa anual de la afiliación '.($result['annual_delta'] > 0 ? '+' : '−').UpgradePricing::money(abs($result['annual_delta'])).'.';
        }

        if ($result['collections_adjusted'] > 0) {
            $lines[] = $result['collections_adjusted'].' '.($result['collections_adjusted'] === 1 ? 'cuota por pagar ajustada' : 'cuotas por pagar ajustadas').', con su observación en la cobranza.';
        }

        return $lines;
    }

    /**
     * @return array<int, string>
     */
    private static function activeUpgradeOptions(Affiliate $record): array
    {
        return $record->activeUpgrades()
            ->get()
            ->mapWithKeys(fn (AffiliateUpgrade $upgrade): array => [
                (int) $upgrade->getKey() => $upgrade->name.' · '.UpgradePricing::money((float) $upgrade->amount)
                    .(filled($upgrade->ils_voucher_code) ? ' · voucher '.$upgrade->ils_voucher_code : '')
                    .' · cargado por '.($upgrade->created_by ?: 'sistema')
                    .($upgrade->created_at !== null ? ' el '.$upgrade->created_at->format('d/m/Y') : ''),
            ])
            ->all();
    }

    private static function upgradesBreakdown(Affiliate $record): ?string
    {
        $upgrades = IndividualAffiliateUpgradeManager::activeTotalFor($record);

        if ($upgrades <= 0) {
            return null;
        }

        return 'Plan '.UpgradePricing::money(max(0.0, (float) $record->fee - $upgrades)).' + upgrades '.UpgradePricing::money($upgrades);
    }

    private static function upgradesTooltip(Affiliate $record): ?string
    {
        if (! $record->relationLoaded('activeUpgrades') || $record->activeUpgrades->isEmpty()) {
            return null;
        }

        return $record->activeUpgrades
            ->map(fn (AffiliateUpgrade $upgrade): string => $upgrade->name.': '.UpgradePricing::money((float) $upgrade->amount))
            ->implode(' · ');
    }

    private function affiliateBusinessContextIsSynced(Affiliate $record): bool
    {
        $owner = $this->getOwnerRecord()->fresh();

        if ($owner === null) {
            return false;
        }

        // Una unidad específica fijada a mano no cuenta como desincronizada.
        $specificMatches = AffiliateSpecificBusinessUnitChanger::isLocked($record)
            || (string) ($record->specific_business_unit ?? '') === (string) ($owner->specific_business_unit ?? '');

        if (blank($owner->business_unit_id) || blank($owner->business_line_id)) {
            return blank($record->business_unit_id)
                && blank($record->business_line_id)
                && $specificMatches;
        }

        return (int) $record->business_unit_id === (int) $owner->business_unit_id
            && (int) $record->business_line_id === (int) $owner->business_line_id
            && $specificMatches;
    }

    private function businessContextBadgeColor(mixed $affiliateValue, mixed $ownerValue): string
    {
        $owner = $this->getOwnerRecord()->fresh();

        if (blank($affiliateValue)) {
            return 'gray';
        }

        if ($owner === null || blank($ownerValue)) {
            return 'info';
        }

        return (int) $affiliateValue === (int) $ownerValue ? 'success' : 'warning';
    }

    /**
     * La afiliación dueña ya está cargada en el relation manager: se pasa al cálculo del
     * capitado para no consultarla por cada fila.
     */
    private static function ownerAffiliation(mixed $livewire): ?\App\Models\Affiliation
    {
        $owner = $livewire instanceof RelationManager ? $livewire->getOwnerRecord() : null;

        return $owner instanceof \App\Models\Affiliation ? $owner : null;
    }
}
