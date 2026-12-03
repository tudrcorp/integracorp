<?php

namespace App\Filament\Business\Resources\AffiliationCorporates\Tables;

use App\Filament\Business\Actions\ReactivateAffiliationAction;
use App\Exceptions\CorporatePaymentFrequencyChangeBlockedException;
use App\Filament\Business\Resources\AffiliationCorporates\Actions\RecalculateCorporateTotalsAction;
use App\Filament\Business\Resources\AffiliationCorporates\AffiliationCorporateResource;
use App\Filament\Exports\AffiliationCorporateExporter;
use App\Filament\Shared\Affiliations\AffiliationDateCorrectionActions;
use App\Filament\Shared\Affiliations\AffiliationDeletionActions;
use App\Http\Controllers\AffiliateCorporateExportCsvController;
use App\Http\Controllers\AffiliationCorporateController;
use App\Http\Controllers\AffiliationCorporateExportCsvController;
use App\Http\Controllers\AffiliationCorporatePopulationExportCsvController;
use App\Mail\UploadPayment;
use App\Models\AffiliationCorporate;
use App\Models\Agency;
use App\Models\User;
use App\Services\AffiliationCorporateBusinessDocumentsService;
use App\Support\AffiliationCorporates\ActivePopulationTotals;
use App\Support\AffiliationCorporates\AffiliationCorporatesRankingQuery;
use App\Support\AffiliationCorporates\CorporatePaymentFrequency;
use App\Support\AffiliationCorporates\CorporatePaymentFrequencyChanger;
use App\Support\AffiliationCorporates\CorporatePaymentUploadAvailability;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use App\Support\SecurityAudit;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ExportBulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;

class AffiliationCorporatesTable
{
    private const COLUMN_GROUP_HEADER_CLASS = '[&_th]:bg-gradient-to-r [&_th]:from-slate-100/95 [&_th]:via-slate-50/90 [&_th]:to-transparent dark:[&_th]:from-white/[0.08] dark:[&_th]:via-white/[0.04] dark:[&_th]:to-transparent [&_th]:font-semibold [&_th]:text-slate-800 dark:[&_th]:text-slate-100 [&_th]:border-b [&_th]:border-slate-200/80 dark:[&_th]:border-white/10';

    public static function configure(Table $table): Table
    {
        return $table
            // ->query(AffiliationCorporate::query()->where('ownerAccountManagers', Auth::user()->id))
            ->query(function (Builder $query) {
                if (Auth::user()->is_accountManagers) {
                    return ActivePopulationTotals::applyToQuery(AffiliationCorporate::query()->where('ownerAccountManagers', Auth::user()->id));
                }

                return ActivePopulationTotals::applyToQuery(AffiliationCorporate::query());
            })
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'agency',
                'agent',
                'accountManager',
                'city',
                'state',
                'country',
            ]))
            ->deferLoading()
            ->defaultSort('created_at', 'desc')
            ->heading('Afiliaciones corporativas')
            ->description('Contratante, agencia, montos, ILS y estatus. El código resalta en verde estilo iOS cuando la afiliación está ACTIVA y el alta es hoy.')
            ->emptyStateHeading('Sin afiliaciones corporativas')
            ->emptyStateDescription('No hay registros o no coinciden con la búsqueda y los filtros aplicados.')
            ->extraAttributes([
                'id' => 'affiliation-corporates-main-table',
            ])
            ->columns([
                TextColumn::make('view_affiliates')
                    ->label('')
                    ->state(fn ($record): ?string => $record->trashed() ? null : 'Ver afiliado(s)')
                    ->badge()
                    ->color('primary')
                    ->icon('heroicon-m-user-group')
                    ->tooltip('Gestionar los afiliados de esta afiliación sin abrir el formulario')
                    ->url(fn ($record): ?string => $record->trashed() ? null : \App\Filament\Business\Resources\AffiliationCorporates\AffiliationCorporateResource::getUrl('affiliates', ['record' => $record]))
                    ->extraCellAttributes(['class' => 'w-1 whitespace-nowrap']),
                TextColumn::make('code')
                    ->label('Código')
                    ->icon(function ($record) {
                        $now = Carbon::today();
                        if ($record->status == 'ACTIVA' && $record->created_at >= $now) {
                            return 'heroicon-c-star';
                        }

                        return 'heroicon-s-user-group';
                    })
                    ->iconColor(function ($record) {
                        $now = Carbon::today();
                        // Forzamos el color del icono a rojo (danger) solo cuando el if es true
                        if ($record->status == 'ACTIVA' && $record->created_at >= $now) {
                            return 'danger';
                        }

                        return null; // Color por defecto (blanco por el estilo extraAttributes)
                    })
                    ->badge(function ($record) {
                        $now = Carbon::today();
                        if ($record->status == 'ACTIVA' && $record->created_at >= $now) {
                            return false;
                        }

                        return true;
                    })
                    ->color(function ($record) {
                        return 'success';
                    })
                    ->searchable()
                    ->extraAttributes(function ($record) {

                        /**
                         * Diseño optimizado con estilo iOS System Green.
                         * Utilizamos el verde oficial de Apple (#34C759) para máximo resaltado.
                         */
                        $iosGreen = '#34C759';
                        $iosGreenDark = '#248A3D'; // Para el texto, asegurando legibilidad

                        $now = Carbon::today();
                        // dd($now->diffInDays($record->created_at));

                        if ($record->status == 'ACTIVA' && $record->created_at >= $now) {
                            $iosGreen = '#34C759';
                            $iosGreenDark = '#248A3D';

                            return [
                                'style' => "
                                            background-color: {$iosGreen} !important;
                                            color: #ffffff !important;
                                            font-family: -apple-system, BlinkMacSystemFont, 'SF Pro Display', sans-serif;
                                            font-weight: 700;
                                            font-size: 0.85rem;
                                            letter-spacing: -0.02em;
                                            padding: 0.2rem 0.8rem;
                                            border-radius: 20px;
                                            box-shadow: 0 4px 12px rgba(52, 199, 89, 0.35);
                                            border: 1px solid rgba(255, 255, 255, 0.2);
                                            text-shadow: 0px 1px 2px rgba(0, 0, 0, 0.1);
                                            display: inline-flex;
                                            align-items: center;
                                            margin-left: 2px;
                                        ",
                            ];
                        }

                        return [];
                    })
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name_corporate')
                    ->label('Cliente corporativo')
                    ->icon(Heroicon::OutlinedBuildingOffice2)
                    ->weight('semibold')
                    ->badge()
                    ->color('azulOscuro')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('agency.name_corporative')
                    ->default(fn ($record): string => $record->code_agency == 'TDG-100' ? 'TuDrEnCasa' : ($record->agency?->name_corporative ?? '—'))
                    ->label('Agencia')
                    ->badge()
                    ->color('azulOscuro')
                    ->icon(Heroicon::OutlinedBuildingLibrary)
                    ->searchable()
                    ->wrap(),
                TextColumn::make('agent.name')
                    ->default(fn ($record): string => $record->agent_id == null ? 'TuDrEnCasa' : ($record->agent?->name ?? '—'))
                    ->label('Agente')
                    ->badge()
                    ->color('azulOscuro')
                    ->icon(Heroicon::OutlinedUser)
                    ->searchable()
                    ->wrap(),
                // TextColumn::make('accountManager.name')
                //     ->label('Account manager')
                //     ->icon(Heroicon::OutlinedShieldCheck)
                //     ->badge()
                //     ->color('warning')
                //     ->placeholder('—')
                //     ->searchable(),

                ColumnGroup::make('Plan afiliado', [
                    TextColumn::make('payment_frequency')
                        ->label('Frecuencia de pago')
                        ->alignCenter()
                        ->badge()
                        ->color('success')
                        ->searchable(),
                    TextColumn::make('poblation')
                        ->label('Población')
                        ->tooltip(fn (AffiliationCorporate $record): string => self::activeTotalsTooltip($record))
                        ->state(fn (AffiliationCorporate $record): int => ActivePopulationTotals::forRecord($record)['persons'])
                        ->alignCenter()
                        ->suffix(' pers.')
                        ->badge()
                        ->icon(fn (AffiliationCorporate $record): ?string => ActivePopulationTotals::forRecord($record)['differs'] || ActivePopulationTotals::forRecord($record)['without_fee'] > 0 ? 'heroicon-m-exclamation-triangle' : null)
                        ->color(fn (mixed $state): string => (int) $state > 0 ? 'warning' : 'danger')
                        ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('active_population', $direction)),
                    TextColumn::make('fee_anual')
                        ->label('Tarifa anual')
                        ->tooltip(fn (AffiliationCorporate $record): string => self::activeTotalsTooltip($record))
                        ->state(fn (AffiliationCorporate $record): float => ActivePopulationTotals::forRecord($record)['fee_anual'])
                        ->alignCenter()
                        ->money('USD')
                        ->color(fn (mixed $state): string => (float) $state > 0 ? 'warning' : 'danger')
                        ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('active_fee_anual', $direction)),
                    TextColumn::make('total_amount')
                        ->label('Total a pagar')
                        ->tooltip(fn (AffiliationCorporate $record): string => self::activeTotalsTooltip($record))
                        ->state(fn (AffiliationCorporate $record): float => ActivePopulationTotals::forRecord($record)['total_amount'])
                        ->alignCenter()
                        ->money('USD')
                        ->weight('semibold')
                        ->color(fn (mixed $state): string => (float) $state > 0 ? 'warning' : 'danger')
                        ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('active_fee_anual', $direction)),
                ])
                    ->extraHeaderAttributes([
                        'class' => self::COLUMN_GROUP_HEADER_CLASS,
                    ]),

                // TextColumn::make('rif')
                //     ->label('RIF')
                //     ->prefix('J-')
                //     ->icon(Heroicon::OutlinedIdentification)
                //     ->badge()
                //     ->color('verde')
                //     ->copyable()
                //     ->copyMessage('RIF copiado')
                //     ->searchable(),
                // TextColumn::make('email')
                //     ->label('Correo contratante')
                //     ->icon(Heroicon::OutlinedEnvelope)
                //     ->copyable()
                //     ->copyMessage('Correo copiado')
                //     ->searchable(),
                // TextColumn::make('phone')
                //     ->label('Teléfono contratante')
                //     ->icon(Heroicon::OutlinedPhone)
                //     ->copyable()
                //     ->copyMessage('Teléfono copiado')
                //     ->searchable(),
                // TextColumn::make('address')
                //     ->label('Dirección')
                //     ->icon(Heroicon::OutlinedMapPin)
                //     ->searchable()
                //     ->wrap()
                //     ->lineClamp(2)
                //     ->tooltip(fn (AffiliationCorporate $record): string => trim((string) $record->address))
                //     ->sortable()
                //     ->extraCellAttributes(fn (): array => [
                //         'class' => 'min-w-52 sm:min-w-64 lg:min-w-72 max-w-[28rem] align-top',
                //     ]),
                // TextColumn::make('city.definition')
                //     ->label('Ciudad')
                //     ->icon(Heroicon::OutlinedBuildingOffice2)
                //     ->searchable(),
                // TextColumn::make('state.definition')
                //     ->label('Estado')
                //     ->icon(Heroicon::OutlinedMap)
                //     ->searchable(),
                // TextColumn::make('country.name')
                //     ->label('País')
                //     ->icon(Heroicon::OutlinedGlobeAmericas)
                //     ->searchable(),

                // ColumnGroup::make('Información ILS', [
                //     TextColumn::make('vaucher_ils')
                //         ->label('Voucher ILS')
                //         ->badge()
                //         ->alignCenter()
                //         ->color('success')
                //         ->searchable()
                //         ->copyable()
                //         ->copyMessage('Voucher copiado'),
                //     TextColumn::make('date_payment_initial_ils')
                //         ->label('Pago ILS desde')
                //         ->icon(Heroicon::OutlinedCalendarDays)
                //         ->alignCenter()
                //         ->formatStateUsing(function (mixed $state): ?string {
                //             if (blank($state)) {
                //                 return null;
                //             }
                //             try {
                //                 return Carbon::parse($state)->format('d/m/Y');
                //             } catch (\Throwable) {
                //                 return (string) $state;
                //             }
                //         })
                //         ->placeholder('—')
                //         ->searchable(),
                //     TextColumn::make('date_payment_final_ils')
                //         ->label('Pago ILS hasta')
                //         ->icon(Heroicon::OutlinedCalendarDays)
                //         ->alignCenter()
                //         ->formatStateUsing(function (mixed $state): ?string {
                //             if (blank($state)) {
                //                 return null;
                //             }
                //             try {
                //                 return Carbon::parse($state)->format('d/m/Y');
                //             } catch (\Throwable) {
                //                 return (string) $state;
                //             }
                //         })
                //         ->placeholder('—')
                //         ->searchable(),
                // ])
                //     ->extraHeaderAttributes([
                //         'class' => self::COLUMN_GROUP_HEADER_CLASS,
                //     ]),
                // TextColumn::make('created_by')
                //     ->label('Creado por')
                //     ->icon(Heroicon::OutlinedUserPlus)
                //     ->searchable(),

                // Solo lectura: se cambian con «Corregir emisión y vigencia», que arrastra avisos y renovación.
                TextColumn::make('activated_at')
                    ->label('Fecha de emisión')
                    ->icon(Heroicon::OutlinedCalendarDays)
                    ->placeholder('—')
                    ->tooltip('Para corregirla use «Corregir emisión y vigencia» en la afiliación.')
                    ->searchable(),

                TextColumn::make('effective_date')
                    ->label('Fecha de vigencia')
                    ->icon(Heroicon::OutlinedCalendar)
                    ->placeholder('—')
                    ->tooltip('Para corregirla use «Corregir emisión y vigencia» en la afiliación.')
                    ->searchable(),

                TextColumn::make('status')
                    ->label('Estatus')
                    ->badge()
                    ->color(function (mixed $state): string {
                        return match ($state) {
                            'PRE-APROBADA' => 'success',
                            'ACTIVA' => 'success',
                            'PENDIENTE' => 'warning',
                            'EXCLUIDO' => 'danger',
                            default => 'gray',
                        };
                    })
                    ->searchable()
                    ->sortable()
                    ->icon(function (mixed $state): ?string {
                        return match ($state) {
                            'PRE-APROBADA' => 'heroicon-c-information-circle',
                            'ACTIVA' => 'heroicon-s-check-circle',
                            'PENDIENTE' => 'heroicon-s-exclamation-circle',
                            'EXCLUIDO' => 'heroicon-c-x-circle',
                            default => null,
                        };
                    }),
            ])
            ->filters([
                AffiliationDeletionActions::deletedFilter(),
                SelectFilter::make('code_agency')
                    ->label('Agencia')
                    ->options(fn (): array => Agency::query()->orderBy('name_corporative')->pluck('name_corporative', 'code')->all())
                    ->searchable()
                    ->preload()
                    ->native(false),
                Filter::make('created_at')
                    ->form([
                        DatePicker::make('desde'),
                        DatePicker::make('hasta'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['desde'] ?? null,
                                fn (Builder $query, $date): Builder => $query->whereDate('created_at', '>=', $date),
                            )
                            ->when(
                                $data['hasta'] ?? null,
                                fn (Builder $query, $date): Builder => $query->whereDate('created_at', '<=', $date),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['desde'] ?? null) {
                            $indicators['desde'] = 'Venta desde '.Carbon::parse($data['desde'])->toFormattedDateString();
                        }
                        if ($data['hasta'] ?? null) {
                            $indicators['hasta'] = 'Venta hasta '.Carbon::parse($data['hasta'])->toFormattedDateString();
                        }

                        return $indicators;
                    }),
                SelectFilter::make('agent_id')
                    ->label('Agente')
                    ->relationship('agent', 'name')
                    ->searchable()
                    ->preload()
                    ->native(false),
                Filter::make('without_agent')
                    ->label('Sin agente')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => AffiliationCorporatesRankingQuery::constrainWithoutAgent($query)),
                SelectFilter::make('person_plan')
                    ->label('Plan (afiliados)')
                    ->options(fn (): array => DB::table('plans')->orderBy('description')->pluck('description', 'id')->all())
                    ->searchable()
                    ->native(false)
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereExists(fn ($sub) => $sub->selectRaw('1')
                            ->from('affiliate_corporates')
                            ->whereColumn('affiliate_corporates.affiliation_corporate_id', 'affiliation_corporates.id')
                            ->whereNull('affiliate_corporates.deleted_at')
                            ->where('affiliate_corporates.plan_id', (int) $data['value']))),
                SelectFilter::make('company_state')
                    ->label('Estado de la empresa')
                    ->options(fn (): array => DB::table('states')->where('country_id', 189)->orderBy('definition')->pluck('definition', 'id')->all())
                    ->searchable()
                    ->native(false)
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->where('affiliation_corporates.state_id', (int) $data['value'])),
                SelectFilter::make('structure_master')
                    ->label('Estructura (master)')
                    ->options(fn (): array => ['TDG-100' => 'Tu Dr Group · casa matriz'] + Agency::query()->where('agency_type_id', 1)->orderBy('name_corporative')->pluck('name_corporative', 'code')->all())
                    ->searchable()
                    ->native(false)
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereRaw("COALESCE(NULLIF(affiliation_corporates.owner_code, ''), affiliation_corporates.code_agency) = ?", [(string) $data['value']])),
                SelectFilter::make('payment_frequency')
                    ->label('Frecuencia de pago')
                    ->options([
                        'ANUAL' => 'ANUAL',
                        'TRIMESTRAL' => 'TRIMESTRAL',
                        'SEMESTRAL' => 'SEMESTRAL',
                        'MENSUAL' => 'MENSUAL',
                    ])
                    ->placeholder('Todas'),
                SelectFilter::make('status')
                    ->label('Estatus')
                    ->options([
                        'PRE-APROBADA' => 'PRE-APROBADA',
                        'ACTIVA' => 'ACTIVA',
                        'PENDIENTE' => 'PENDIENTE',
                        'EXCLUIDO' => 'EXCLUIDO',
                    ])
                    ->placeholder('Todos'),
            ])
            ->filtersTriggerAction(
                fn (Action $action) => $action
                    ->button()
                    ->label('Filtros')
                    ->icon(Heroicon::OutlinedFunnel),
            )
            ->checkIfRecordIsSelectableUsing(fn ($record): bool => ! $record->trashed())
            ->recordActions([
                ActionGroup::make([
                    RecalculateCorporateTotalsAction::make(),
                    /**REGENERAR CERTIFICADO Y CARNETS */
                    Action::make('regenerate')
                        ->label('Regenerar Documentos')
                        ->icon('heroicon-o-arrow-path')
                        ->color('info')
                        ->modalHeading('Certificado y carnets corporativos')
                        ->modalWidth(Width::SevenExtraLarge)
                        ->modalIcon('heroicon-o-arrow-path')
                        ->modalDescription('Se genera el certificado corporativo con la lista de afiliados y un PDF con todos los carnets. En poblaciones grandes el proceso continúa en segundo plano y puede cerrar la ventana.')
                        ->modalContent(function (AffiliationCorporate $record): ViewContract {
                            try {
                                Log::info('NEGOCIOS-AFILIACIONES-CORPORATIVAS: Modal de regeneración de documentos abierto.', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_code' => $record->code,
                                    'agent_id' => $record->agent_id,
                                    'status' => $record->status,
                                ]);

                                self::audit('AUDIT_BUSINESS_AFFILIATION_CORPORATE_DOCUMENTS_REGENERATE_OPENED', 'business.affiliation-corporates.regenerate-documents', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_code' => $record->code,
                                    'agent_id' => $record->agent_id,
                                    'status' => $record->status,
                                ]);
                            } catch (\Throwable $th) {
                                self::audit('AUDIT_BUSINESS_AFFILIATION_CORPORATE_DOCUMENTS_REGENERATE_OPEN_FAILED', 'business.affiliation-corporates.regenerate-documents', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_code' => $record->code,
                                    'error' => $th->getMessage(),
                                ]);

                                Log::error('NEGOCIOS-AFILIACIONES-CORPORATIVAS: Error al abrir modal de regeneración de documentos.', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_code' => $record->code,
                                    'error' => $th->getMessage(),
                                ]);
                            }

                            return View::make('filament.business.affiliation-corporates.affiliation-corporate-documents-preview-modal', [
                                'affiliationCorporate' => $record,
                            ]);
                        })
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Cerrar')
                        ->action(fn () => null),

                    Action::make('download')
                        ->label('Descargar Certificado')
                        ->icon('heroicon-s-arrow-down-on-square-stack')
                        ->color('verde')
                        ->requiresConfirmation()
                        ->modalHeading('DESCARGAR CERTIFICADO')
                        ->modalWidth(Width::ExtraLarge)
                        ->modalIcon('heroicon-s-arrow-down-on-square-stack')
                        ->modalDescription('Descargará un archivo PDF al hacer clic en confirmar!.')
                        ->action(function (AffiliationCorporate $record): mixed {
                            try {
                                $path = AffiliationCorporateBusinessDocumentsService::resolveCertificateAbsolutePath($record);

                                if ($path === null) {
                                    throw new \RuntimeException('No se encontró el certificado. Use «Regenerar Documentos» para generarlo nuevamente.');
                                }

                                Log::info('NEGOCIOS-AFILIACIONES-CORPORATIVAS: Descarga de certificado iniciada.', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'path' => $path,
                                ]);
                                self::audit('AUDIT_BUSINESS_AFFILIATION_CORPORATE_CERTIFICATE_DOWNLOADED', 'business.affiliation-corporates.download-certificate', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'path' => $path,
                                ]);

                                return response()->download($path);
                            } catch (\Throwable $throwable) {
                                self::audit('AUDIT_BUSINESS_AFFILIATION_CORPORATE_CERTIFICATE_DOWNLOAD_FAILED', 'business.affiliation-corporates.download-certificate', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'error' => $throwable->getMessage(),
                                ]);
                                Notification::make()
                                    ->title('ERROR EN LA DESCARGA')
                                    ->body($throwable->getMessage())
                                    ->icon('heroicon-s-x-circle')
                                    ->iconColor('danger')
                                    ->danger()
                                    ->send();
                            }

                            return null;
                        }),

                    Action::make('downloadTarjeta')
                        ->label('Descargar Tarjeta')
                        ->icon('heroicon-s-arrow-down-on-square-stack')
                        ->color('verde')
                        ->requiresConfirmation()
                        ->modalHeading('DESCARGAR TARJETA DEL AFILIADO')
                        ->modalWidth(Width::ExtraLarge)
                        ->modalIcon('heroicon-s-arrow-down-on-square-stack')
                        ->modalDescription('Descargará la tarjeta del primer afiliado corporativo disponible. Use «Regenerar Documentos» para actualizar todas las tarjetas.')
                        ->action(function (AffiliationCorporate $record): mixed {
                            try {
                                $path = AffiliationCorporateBusinessDocumentsService::resolvePrimaryTarjetaAbsolutePath($record);

                                if ($path === null) {
                                    throw new \RuntimeException('No se encontró la tarjeta generada. Use «Regenerar Documentos» para crearla nuevamente.');
                                }

                                Log::info('NEGOCIOS-AFILIACIONES-CORPORATIVAS: Descarga de tarjeta iniciada.', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'path' => $path,
                                ]);
                                self::audit('AUDIT_BUSINESS_AFFILIATION_CORPORATE_CARD_DOWNLOADED', 'business.affiliation-corporates.download-card', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'path' => $path,
                                ]);

                                return response()->download($path);
                            } catch (\Throwable $throwable) {
                                self::audit('AUDIT_BUSINESS_AFFILIATION_CORPORATE_CARD_DOWNLOAD_FAILED', 'business.affiliation-corporates.download-card', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'error' => $throwable->getMessage(),
                                ]);
                                Notification::make()
                                    ->title('ERROR EN LA DESCARGA')
                                    ->body($throwable->getMessage())
                                    ->icon('heroicon-s-x-circle')
                                    ->iconColor('danger')
                                    ->danger()
                                    ->send();
                            }

                            return null;
                        }),

                    Action::make('upload')
                        ->label('Comprobante de Pago')
                        ->color('azul')
                        ->icon('heroicon-s-cloud-arrow-up')
                        ->modalWidth(Width::FourExtraLarge)
                        ->form([

                            /** INFORMACION PRINCIPAL */
                            Fieldset::make('INFORMACION PRINCIPAL')
                                ->schema([
                                    Grid::make(2)->schema([
                                        TextInput::make('total_amount')
                                            ->label('Total a pagar')
                                            ->prefix('US$')
                                            ->default(fn (AffiliationCorporate $record): float => \App\Support\Upgrades\UpgradeFirstPaymentBilling::suggestedProofAmount($record))
                                            ->helperText(fn (AffiliationCorporate $record): ?string => \App\Support\Upgrades\UpgradeFirstPaymentBilling::proofAmountHint($record))
                                            ->numeric()
                                            ->live(),
                                        DatePicker::make('date_payment_voucher')
                                            ->label('Fecha del Comprobante de Pago')
                                            ->required()
                                            ->format('d/m/Y'),
                                    ])->columnSpanFull(),
                                ])->columnSpanFull(),

                            /**FORMA DE PAGO */
                            Fieldset::make('FORMA DE PAGO')
                                ->schema([

                                    /**SELECCION DEL METODO DE PAGO */
                                    Grid::make()
                                        ->schema([
                                            Select::make('payment_method')
                                                ->native(false)
                                                ->label('Método de pago')
                                                ->options([
                                                    'ZELLE' => 'ZELLE',
                                                    'TRANSFERENCIA US$' => 'TRANSFERENCIA(US$)',
                                                    'EFECTIVO US$' => 'EFECTIVO US$',
                                                    'MULTIPLE' => 'MULTIPLE',
                                                    'PAGO MOVIL VES' => 'PAGO MOVIL(VES)',
                                                    'TRANSFERENCIA VES' => 'TRANSFERENCIA(VES)',

                                                ])
                                                ->live()
                                                ->required()
                                                ->validationMessages([
                                                    'required' => 'Seleccione un tipo de pago',
                                                ]),
                                            TextInput::make('tasa_bcv')
                                                ->live()
                                                ->label('Tasa BCV')
                                                ->helperText('Punto(.) para separar decimales. Ejemplo: 123.45')
                                                ->prefix('VES')
                                                ->numeric()
                                                ->required()
                                                ->validationMessages([
                                                    'required' => 'Campo requerido',
                                                    'numeric' => 'El campo es numerico',
                                                ])
                                                ->afterStateUpdated(function (?string $state, Get $get, Set $set) {
                                                    if ($get('payment_method') == 'PAGO MOVIL VES' || $get('payment_method') == 'TRANSFERENCIA VES') {
                                                        $set('pay_amount_ves', $state * $get('total_amount'));
                                                    }

                                                    return $state;
                                                })
                                                ->hidden(function ($state, $set, Get $get) {
                                                    if ($get('payment_method') == 'MULTIPLE' || $get('payment_method') == 'PAGO MOVIL VES' || $get('payment_method') == 'TRANSFERENCIA VES') {
                                                        return false;
                                                    }

                                                    return true;
                                                }),
                                        ])->columnSpan(3),

                                    /* PAGO EN DOLARES ZELLE */
                                    Fieldset::make('INFORMACION DE PAGO EN ZELLE (US$)')
                                        ->schema([
                                            TextInput::make('name_ti_usd')
                                                ->label('Nombre del Titular')
                                                ->helperText('Debe colocar Nombre y Apellido')
                                                ->prefixIcon('heroicon-s-pencil')
                                                ->required()
                                                ->validationMessages([
                                                    'required' => 'Seleccione un tipo de pago',
                                                ]),
                                            TextInput::make('reference_payment_usd')
                                                ->label('Nro. de Referencia')
                                                ->helperText('Debe colocar el número de referencia completo')
                                                ->prefix('#')
                                                ->regex('/^[A-Za-z0-9\-]+$/')
                                                ->helperText('Solo se permiten letras, números y el guion (-)')
                                                ->required()
                                                ->validationMessages([
                                                    'regex' => 'Solo se permite el guion (-)',
                                                    'required' => 'Seleccione un tipo de pago',
                                                ]),

                                            Grid::make(1)->schema([
                                                FileUpload::make('document_usd')
                                                    ->label('Comprobante(US$)')
                                                    ->uploadingMessage('Cargando...')
                                                    ->required(),
                                            ]),
                                        ])->columnSpanFull()->hidden(function (Get $get) {
                                            if ($get('payment_method') == 'ZELLE') {
                                                return false;
                                            }

                                            return true;
                                        }),

                                    /** PAGO EN TRANSFERENCIA US$ */
                                    Fieldset::make('INFORMACIÓN DE PAGO EN TRANSFERENCIA (US$)')
                                        ->schema([
                                            Grid::make()->schema([
                                                TextInput::make('name_ti_usd')
                                                    ->label('Nombre del Titular')
                                                    ->helperText('Debe colocar Nombre y Apellido')
                                                    ->prefixIcon('heroicon-s-pencil')
                                                    ->required()
                                                    ->validationMessages([
                                                        'required' => 'Campo requerido',
                                                    ]),

                                                Select::make('bank_usd')
                                                    ->native(false)
                                                    ->label('Banco')
                                                    ->live()
                                                    ->required()
                                                    ->validationMessages([
                                                        'required' => 'Seleccione un banco',
                                                    ])
                                                    ->options([
                                                        'CHASE BANK' => 'CHASE BANK',
                                                        'BANK OF AMERICA' => 'BANK OF AMERICA',
                                                        'EL BANCO MERCANTIL PANAMÁ' => 'EL BANCO MERCANTIL PANAMÁ',
                                                        'ENCORE BANK' => 'ENCORE BANK',
                                                        'BANESCO, S.A-US$' => 'BANESCO, S.A - US$',
                                                        'BANCAMIGA - US$' => 'BANCAMIGA - US$',
                                                        'BANCO DE VENEZUELA - US$' => 'BANCO DE VENEZUELA - US$',
                                                    ])
                                                    ->searchable()
                                                    ->live()
                                                    ->prefixIcon('heroicon-s-globe-europe-africa'),

                                                Grid::make(1)->schema([
                                                    FileUpload::make('document_usd')
                                                        ->label('Comprobante(US$)')
                                                        ->uploadingMessage('Cargando...')
                                                        ->required(),
                                                ]),
                                            ])->columnSpanFull(),
                                        ])->columnSpanFull()->hidden(function (Get $get) {
                                            if ($get('payment_method') == 'TRANSFERENCIA US$') {
                                                return false;
                                            }

                                            return true;
                                        }),

                                    /** PAGO EN EFECTIVO US$ */
                                    Fieldset::make('INFORMACIÓN DE PAGO EN EFECTIVO (US$)')
                                        ->schema([
                                            Grid::make(2)->schema([
                                                Select::make('bank_usd')
                                                    ->native(false)
                                                    ->label('Banco')
                                                    ->live()
                                                    ->required()
                                                    ->validationMessages([
                                                        'required' => 'Seleccione un banco',
                                                    ])
                                                    ->options([
                                                        'BANCAMIGA - US$' => 'BANCAMIGA - US$',
                                                        'BANCO DE VENEZUELA - US$' => 'BANCO DE VENEZUELA - US$',
                                                    ])
                                                    ->searchable()
                                                    ->live()
                                                    ->prefixIcon('heroicon-s-globe-europe-africa'),

                                                Grid::make()->schema([
                                                    FileUpload::make('document_usd')
                                                        ->label('Comprobante(US$)')
                                                        ->uploadingMessage('Cargando...')
                                                        ->required(),
                                                ])->columnSpanFull(),
                                            ])->hidden(function (Get $get) {
                                                if ($get('payment_method') == 'EFECTIVO US$') {
                                                    return false;
                                                }

                                                return true;
                                            })->columnSpanFull(),

                                        ])->columnSpanFull()->hidden(function (Get $get) {
                                            if ($get('payment_method') == 'EFECTIVO US$') {
                                                return false;
                                            }

                                            return true;
                                        }),

                                    /* PAGO MOVIL Y TRANSFERENCIA */
                                    Fieldset::make('INFORMACIÓN DE PAGO EN MONEDA NACIONAL (VES)')
                                        ->schema([
                                            Grid::make(2)->schema([

                                                TextInput::make('pay_amount_ves')
                                                    ->inputMode('numeric') // activa teclado numérico en móvil
                                                    ->live()
                                                    ->label('Monto a pagar en VES')
                                                    ->helperText('Punto(.) para separar decimales')
                                                    ->prefix('VES')
                                                    ->numeric()
                                                    ->disabled()
                                                    ->dehydrated(),
                                                Select::make('bank_ves')
                                                    ->native(false)
                                                    ->label('Banco')
                                                    ->live()
                                                    ->options([
                                                        'BANCAMIGA(VES)' => 'BANCAMIGA',
                                                        'BANCO DE VENEZUELA(VES)' => 'BANCO DE VENEZUELA',
                                                    ])
                                                    ->searchable()
                                                    ->live()
                                                    ->prefixIcon('heroicon-s-globe-europe-africa')
                                                    ->preload(),
                                                TextInput::make('reference_payment_ves')
                                                    ->label('Referencia de pago(VES)')
                                                    ->live()
                                                    ->inputMode('numeric') // activa teclado numérico en móvil
                                                    ->helperText('Últimos 6 dígitos del comprobante de pago')
                                                    ->mask('999999')
                                                    ->maxLength(6)
                                                    ->rules([
                                                        'regex:/^\d{1,6}$/', // Acepta de 1 a 6 dígitos
                                                    ])
                                                    ->prefix('Ref:'),
                                                Grid::make(1)->schema([
                                                    FileUpload::make('document_ves')
                                                        ->label('Comprobante de pago(VES)')
                                                        ->disk('public')
                                                        ->uploadingMessage('Cargando...')
                                                        ->required(),
                                                ]),

                                            ])->columnSpanFull(),
                                        ])->columnSpanFull()->hidden(function (Get $get) {
                                            if ($get('payment_method') == 'TRANSFERENCIA VES' || $get('payment_method') == 'PAGO MOVIL VES' && $get('tasa_bcv') > 0) {
                                                return false;
                                            }

                                            return true;
                                        }),

                                    /** PAGO MULTIPLE */
                                    Fieldset::make('INFORMACIÓN DE PAGO MULTIPLE EN BOLIVARES (VES) Y DOLARES (US$)')
                                        ->schema([
                                            Grid::make(2)->schema([

                                                /* PAGO EN DOLARES(USD)) */
                                                Fieldset::make('PAGO EN DOLARES (US$)')
                                                    ->schema([
                                                        /**Metodo de pago en US$ */
                                                        Select::make('payment_method_usd')
                                                            ->live()
                                                            ->native(false)
                                                            ->label('Método de pago en dólares(US$)')
                                                            ->options([
                                                                'ZELLE' => 'ZELLE',
                                                                'TRANSFERENCIA US$' => 'TRANSFERENCIA(US$)',
                                                                'EFECTIVO US$' => 'EFECTIVO US$',
                                                            ])
                                                            ->required()
                                                            ->validationMessages([
                                                                'required' => 'Seleccione un tipo de pago',
                                                            ]),

                                                        TextInput::make('pay_amount_usd')
                                                            ->inputMode('numeric') // activa teclado numérico en móvil
                                                            ->live(onBlur: true)
                                                            ->label('Monto US$:')
                                                            ->helperText('Punto(.) para separar decimales. Ingresa el monto en dólares(US$).')
                                                            ->prefix('US$')
                                                            ->numeric()
                                                            ->afterStateUpdated(function (Set $set, Get $get, $state) {
                                                                $res = $get('total_amount') - $state;
                                                                $set('pay_amount_ves', $res * $get('tasa_bcv'));
                                                            }),

                                                        TextInput::make('name_ti_usd')
                                                            ->label('Nombre del Titular')
                                                            ->helperText('Debe colocar Nombre y Apellido')
                                                            ->prefixIcon('heroicon-s-pencil')
                                                            ->required()
                                                            ->validationMessages([
                                                                'required' => 'Seleccione un tipo de pago',
                                                            ])
                                                            ->hidden(function (Get $get) {
                                                                if ($get('payment_method_usd') == 'TRANSFERENCIA US$' || $get('payment_method_usd') == 'ZELLE') {
                                                                    return false;
                                                                }

                                                                return true;
                                                            }),

                                                        /**Banco US$ */
                                                        Select::make('bank_usd')
                                                            ->native(false)
                                                            ->label('Banco Moneda Extranjera(US$)')
                                                            ->live()
                                                            ->options([
                                                                'CHASE BANK' => 'CHASE BANK',
                                                                'BANK OF AMERICA' => 'BANK OF AMERICA',
                                                                'EL BANCO MERCANTIL PANAMÁ' => 'EL BANCO MERCANTIL PANAMÁ',
                                                                'ENCORE BANK' => 'ENCORE BANK',
                                                                'BANESCO, S.A-US$' => 'BANESCO, S.A - US$',
                                                                'BANCAMIGA - US$' => 'BANCAMIGA - US$',
                                                                'BANCO DE VENEZUELA - US$' => 'BANCO DE VENEZUELA - US$',
                                                            ])
                                                            ->searchable()
                                                            ->prefixIcon('heroicon-s-globe-europe-africa'),

                                                        TextInput::make('reference_payment_usd')
                                                            ->label('Nro. de Referencia')
                                                            ->helperText('Debe colocar el número de referencia completo')
                                                            ->prefix('#')
                                                            ->regex('/^[A-Za-z0-9\-]+$/')
                                                            ->helperText('Solo se permiten letras, números y el guion (-)')
                                                            ->required()
                                                            ->validationMessages([
                                                                'regex' => 'Solo se permite el guion (-)',
                                                                'required' => 'Seleccione un tipo de pago',
                                                            ])
                                                            ->hidden(function (Get $get) {
                                                                if ($get('payment_method_usd') == 'ZELLE') {
                                                                    return false;
                                                                }

                                                                return true;
                                                            }),

                                                        FileUpload::make('document_usd')
                                                            ->label('Comprobante de pago(US$)')
                                                            ->disk('public')
                                                            ->uploadingMessage('Cargando...'),

                                                    ])->columns(1),

                                                /* PAGO EN BOLIVARES (VES) */
                                                Fieldset::make('PAGO EN BOLIVARES (VES)')
                                                    ->schema([
                                                        /**Metodo de pago en VES */
                                                        Select::make('payment_method_ves')
                                                            ->native(false)
                                                            ->label('Método de pago en bolivares(VES)')
                                                            ->options([
                                                                'PAGO MOVIL VES' => 'PAGO MOVIL(VES)',
                                                                'TRANSFERENCIA VES' => 'TRANSFERENCIA(VES)',
                                                            ])
                                                            ->required()
                                                            ->validationMessages([
                                                                'required' => 'Seleccione un tipo de pago',
                                                            ]),

                                                        TextInput::make('pay_amount_ves')
                                                            ->inputMode('numeric') // activa teclado numérico en móvil
                                                            ->label('Monto VES:')
                                                            ->helperText('Punto(.) para separar decimales. El Sistema calcula el restante en bolivares.')
                                                            ->prefix('VES')
                                                            ->numeric()
                                                            ->disabled()
                                                            ->dehydrated(),

                                                        /**Banco VES */
                                                        Select::make('bank_ves')
                                                            ->native(false)
                                                            ->label('Banco Moneda Nacional(VES)')
                                                            ->options([
                                                                'BANCAMIGA - VES' => 'BANCAMIGA - VES',
                                                                'BANCO DE VENEZUELA - VES' => 'BANCO DE VENEZUELA - VES',
                                                            ])
                                                            ->searchable()
                                                            ->required()
                                                            ->validationMessages([
                                                                'required' => 'Seleccione un banco',
                                                            ])
                                                            ->prefixIcon('heroicon-s-globe-europe-africa'),

                                                        TextInput::make('reference_payment_ves')
                                                            ->label('Referencia de pago(VES)')
                                                            ->inputMode('numeric') // activa teclado numérico en móvil
                                                            ->helperText('Ultimos 6 dígitos del comprobante de pago')
                                                            ->mask('999999')
                                                            ->maxLength(6)
                                                            ->rules([
                                                                'regex:/^\d{1,6}$/', // Acepta de 1 a 6 dígitos
                                                            ])
                                                            ->required()
                                                            ->validationMessages([
                                                                'required' => 'Campo requerido',
                                                            ])
                                                            ->prefix('Ref:'),
                                                        FileUpload::make('document_ves')
                                                            ->label('Comprobante de pago(VES)')
                                                            ->disk('public')
                                                            ->uploadingMessage('Cargando...')
                                                            ->required()
                                                            ->validationMessages([
                                                                'required' => 'El comprobante es requerido',
                                                            ]),
                                                    ])->columns(1),

                                            ])->columnSpanFull(),
                                        ])->columnSpanFull()->hidden(function (Get $get) {
                                            if ($get('payment_method') == 'MULTIPLE' && $get('tasa_bcv') > 0) {
                                                return false;
                                            }

                                            return true;
                                        }),

                                ]),

                            /**OBSERVACIONES */
                            Grid::make(1)->schema([
                                Textarea::make('observations_payment')
                                    ->label('Observaciones')
                                    ->rows(2)
                                    ->autosize()
                                    ->dehydrated(),
                            ]),
                        ])
                        ->action(function (AffiliationCorporate $record, array $data): void {

                            try {

                                $upload = AffiliationCorporateController::uploadPayment($record, $data, 'AGENTE');

                                if ($upload) {
                                    Notification::make()
                                        ->title('NOTIFICACION')
                                        ->body('El comprobante de pago se ha registrado con exito')
                                        ->icon('heroicon-m-user-plus')
                                        ->iconColor('success')
                                        ->success()
                                        ->seconds(5)
                                        ->send();

                                    // Notificacion para Admin
                                    $recipient = User::where('is_admin', 1)->get();
                                    foreach ($recipient as $user) {
                                        Notification::make()
                                            ->title('REGISTRO DE COMPROBANTE')
                                            ->body('Se ha registrado un nuevo comprobante de pago de forma exitosa. Afiliacion Nro. '.$record->code)
                                            ->icon('heroicon-m-user-plus')
                                            ->iconColor('success')
                                            ->success()
                                            ->actions([
                                                Action::make('view')
                                                    ->label('Ver detalle de pago')
                                                    ->button()
                                                    ->url(AffiliationCorporateResource::getUrl('edit', ['record' => $record->id], panel: 'admin').'?activeRelationManager=1'),
                                            ])
                                            ->sendToDatabase($user);
                                    }

                                    $info = [
                                        'code' => $record->code,
                                        'email' => config('parameters.EMAIL_ADMINISTRACION'),
                                    ];
                                    Mail::to($info['email'])->send(new UploadPayment($info));
                                } else {
                                    Notification::make()
                                        ->title('No se registró el comprobante')
                                        ->body('El comprobante no se guardó. Revise el método de pago, la frecuencia y los datos del voucher e intente de nuevo.')
                                        ->danger()
                                        ->persistent()
                                        ->send();
                                }

                                Log::info('NEGOCIOS-AFILIACIONES-CORP: Comprobante cargado desde tabla de afiliaciones corporativas.', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'uploaded' => (bool) $upload,
                                    'payment_method' => $data['payment_method'] ?? null,
                                    'updated_by' => Auth::user()?->id,
                                ]);
                                self::audit('AUDIT_BUSINESS_AFFILIATION_CORPORATE_PAYMENT_UPLOAD', 'business.affiliation-corporates.upload-payment', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'uploaded' => (bool) $upload,
                                    'payment_method' => $data['payment_method'] ?? null,
                                ]);
                            } catch (\Throwable $th) {
                                Log::error($th);
                                self::audit('AUDIT_BUSINESS_AFFILIATION_CORPORATE_PAYMENT_UPLOAD_FAILED', 'business.affiliation-corporates.upload-payment', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'payment_method' => $data['payment_method'] ?? null,
                                    'error' => $th->getMessage(),
                                ]);
                                Notification::make()
                                    ->title('ERROR')
                                    ->body('Ocurrio un error al registrar el comprobante de pago')
                                    ->danger()
                                    ->send();
                            }
                        })
                        ->hidden(fn (AffiliationCorporate $record): bool => CorporatePaymentUploadAvailability::isFullyPaid($record)),

                    /** EDITAR FRECUENCIA DE PAGO (igual que afiliaciones individuales) */
                    Action::make('edit_frequency')
                        ->label('Editar Frecuencia de Pago')
                        ->icon('heroicon-m-pencil')
                        ->color('info')
                        ->requiresConfirmation()
                        ->modalHeading('EDITAR FRECUENCIA DE PAGO')
                        ->modalWidth(Width::ExtraLarge)
                        ->modalIcon('heroicon-m-pencil')
                        ->modalDescription('Este procedimiento permitirá editar la frecuencia de pago y posteriormente se actualizará el monto a pagar de la afiliación.')
                        ->fillForm(fn (AffiliationCorporate $record): array => [
                            'payment_frequency' => $record->payment_frequency,
                        ])
                        ->form([
                            Fieldset::make('payment_frequency')
                                ->label('Selecciona la frecuencia de pago')
                                ->schema([
                                    Select::make('payment_frequency')
                                        ->label('Frecuencia de pago')
                                        ->options([
                                            'MENSUAL' => 'MENSUAL',
                                            'TRIMESTRAL' => 'TRIMESTRAL',
                                            'SEMESTRAL' => 'SEMESTRAL',
                                            'ANUAL' => 'ANUAL',
                                        ])
                                        ->required(),
                                ])
                                ->columnSpanFull(),
                        ])
                        ->action(function (AffiliationCorporate $record, array $data): void {
                            try {
                                $record->payment_frequency = $data['payment_frequency'];

                                if ($data['payment_frequency'] == 'ANUAL') {
                                    $record->total_amount = $record->fee_anual;
                                }

                                if ($data['payment_frequency'] == 'SEMESTRAL') {
                                    $record->total_amount = $record->fee_anual / 2;
                                }

                                if ($data['payment_frequency'] == 'TRIMESTRAL') {
                                    $record->total_amount = $record->fee_anual / 4;
                                }

                                if ($data['payment_frequency'] == 'MENSUAL') {
                                    $record->total_amount = $record->fee_anual / 12;
                                }

                                $record->save();

                                self::audit('AUDIT_BUSINESS_AFFILIATION_CORPORATE_PAYMENT_FREQUENCY_UPDATED', 'business.affiliation-corporates.edit-frequency', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'payment_frequency' => $data['payment_frequency'] ?? null,
                                    'total_amount' => $record->total_amount,
                                ]);

                                Notification::make()
                                    ->title('Actualización exitosa')
                                    ->body('La frecuencia de pago se ha actualizado con éxito.')
                                    ->icon('heroicon-s-check-circle')
                                    ->success()
                                    ->send();
                            } catch (\Throwable $th) {
                                Log::error($th->getMessage());
                                self::audit('AUDIT_BUSINESS_AFFILIATION_CORPORATE_PAYMENT_FREQUENCY_UPDATE_FAILED', 'business.affiliation-corporates.edit-frequency', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'payment_frequency' => $data['payment_frequency'] ?? null,
                                    'error' => $th->getMessage(),
                                ]);
                                Notification::make()
                                    ->title('Error al actualizar frecuencia de pago')
                                    ->body($th->getMessage())
                                    ->icon('heroicon-s-x-circle')
                                    ->iconColor('danger')
                                    ->danger()
                                    ->send();
                            }
                        })
                        ->hidden(fn (): bool => ! in_array('SUPERADMIN', Auth::user()->departament)),

                    Action::make('change_status')
                        ->label('Actualizar estatus')
                        ->color('azulOscuro')
                        ->icon('heroicon-s-check-circle')
                        ->requiresConfirmation()
                        ->modalWidth(Width::ExtraLarge)
                        ->modalHeading('ACCIONES')
                        ->form([
                            Section::make()
                                ->heading('ACCIONES')
                                ->description('Seleccione la accion que desea realizar')
                                ->icon('heroicon-s-check-circle')
                                ->schema([
                                    Grid::make(2)->schema([
                                        Radio::make('action')
                                            ->label('Que accion deseas realizar?')
                                            ->options([
                                                'observation' => 'Anadir observaciones',
                                                'status' => 'Actualizar estatus',
                                                'exclude' => 'Excluir Afiliación',
                                            ])
                                            ->live()
                                            ->required(),
                                        // ->inline()
                                    ]),

                                    Grid::make(1)->schema([
                                        Textarea::make('description')
                                            ->label('Observaciones')
                                            ->autosize()
                                            ->afterStateUpdated(function (Set $set, $state) {
                                                $set('description', strtoupper($state));
                                            }),
                                    ])->hidden(fn (Get $get) => $get('action') != 'observation'),

                                    Grid::make(1)->schema([
                                        Select::make('status')
                                            ->label('Estatus')
                                            ->options([
                                                'PENDIENTE' => 'PENDIENTE',
                                            ])
                                            ->searchable()
                                            ->preload(),
                                        Textarea::make('description')
                                            ->autosize()
                                            ->afterStateUpdated(function (Set $set, $state) {
                                                $set('description', strtoupper($state));
                                            }),
                                    ])->hidden(fn (Get $get) => $get('action') != 'status'),

                                    Grid::make(1)->schema([
                                        DatePicker::make('date_egress')
                                            ->label('Fecha de egreso')
                                            ->format('d-m-Y'),
                                        Textarea::make('description')
                                            ->label('Observaciones')
                                            ->autosize()
                                            ->afterStateUpdated(function (Set $set, $state) {
                                                $set('description', strtoupper($state));
                                            }),
                                    ])->hidden(fn (Get $get) => $get('action') != 'exclude'),
                                ]),
                        ])
                        ->action(function (AffiliationCorporate $record, array $data): void {
                            if ($data['action'] == 'observation') {
                                $record->status_log_corporate_affiliations()->create([
                                    'affiliation_corporate_id' => $record->id,
                                    'action' => 'AGREGO OBSERVACION',
                                    'observation' => $data['description'],
                                    'updated_by' => Auth::user()->name,
                                ]);
                                self::audit('AUDIT_BUSINESS_AFFILIATION_CORPORATE_OBSERVATION_ADDED', 'business.affiliation-corporates.change-status', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'action' => $data['action'],
                                    'description' => $data['description'] ?? null,
                                ]);
                                Notification::make()
                                    ->title('AFILIACION ACTUALIZADA')
                                    ->success()
                                    ->send();

                                return;
                            }

                            if ($data['action'] == 'status') {
                                $record->update([
                                    'status' => $data['status'],
                                ]);
                                $record->status_log_corporate_affiliations()->create([
                                    'affiliation_corporate_id' => $record->id,
                                    'action' => 'CAMBIO ESTATUS A: '.$data['status'],
                                    'observation' => $data['description'],
                                    'updated_by' => Auth::user()->name,
                                ]);
                                self::audit('AUDIT_BUSINESS_AFFILIATION_CORPORATE_STATUS_UPDATED', 'business.affiliation-corporates.change-status', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'action' => $data['action'],
                                    'status' => $data['status'] ?? null,
                                    'description' => $data['description'] ?? null,
                                ]);
                                Notification::make()
                                    ->title('AFILIACION ACTUALIZADA')
                                    ->success()
                                    ->send();

                                return;
                            }

                            if ($data['action'] == 'exclude') {
                                // dd($data, $record);
                                $record->update([
                                    'status' => 'EXCLUIDO',
                                    'fee_anual' => 0.0,
                                    'activated_at' => null,
                                    'total_amount' => 0.0,
                                    'poblation' => 0,
                                ]);
                                $record->corporateAffiliates()->update([
                                    'status' => 'EXCLUIDO',
                                ]);
                                $record->status_log_corporate_affiliations()->create([
                                    'affiliation_corporate_id' => $record->id,
                                    'action' => 'EXCLUYO AFILIACION, FECHA DE EGRESO: '.$data['date_egress'],
                                    'observation' => $data['description'],
                                    'updated_by' => Auth::user()->name,
                                ]);
                                self::audit('AUDIT_BUSINESS_AFFILIATION_CORPORATE_EXCLUDED', 'business.affiliation-corporates.change-status', [
                                    'affiliation_corporate_id' => $record->id,
                                    'affiliation_corporate_code' => $record->code,
                                    'action' => $data['action'],
                                    'date_egress' => $data['date_egress'] ?? null,
                                    'description' => $data['description'] ?? null,
                                ]);
                                Notification::make()
                                    ->title('AFILIACION ACTUALIZADA')
                                    ->success()
                                    ->send();

                                return;
                            }

                            Notification::make()
                                ->title('AFILIACION ACTUALIZADA')
                                ->success()
                                ->send();
                        })
                        ->hidden(fn () => ! in_array('SUPERADMIN', (array) (Auth::user()?->departament ?? []))),
                    self::changePaymentFrequencyAction(),
                    ...AffiliationDateCorrectionActions::tableActions(),
                ])->hidden(fn ($record) => $record->status == 'EXCLUIDO' || $record->trashed()),
                ReactivateAffiliationAction::forAffiliation(),
                ...AffiliationDeletionActions::recordActions(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    ExportBulkAction::make()->exporter(AffiliationCorporateExporter::class)->label('Exportar XLS')->color('info')->deselectRecordsAfterCompletion(),
                    BulkAction::make('exportPopulationCsv')
                        ->label('Exportar CSV con población')
                        ->icon('heroicon-o-users')
                        ->color('success')
                        ->action(function (Collection $records) {
                            if ($records->isEmpty()) {
                                Notification::make()
                                    ->warning()
                                    ->title('Selecciona al menos una afiliación')
                                    ->body('Marca los registros que deseas exportar o usa «Seleccionar todos» en la tabla.')
                                    ->send();

                                return;
                            }

                            $ids = $records->pluck('id')->all();
                            $token = AffiliationCorporatePopulationExportCsvController::storeIdsAndGetToken($ids);

                            return redirect()->route('business.affiliation-corporates.export-population-csv', ['token' => $token]);
                        }),
                    BulkAction::make('exportAffiliationCorporatesCsv')
                        ->label('Exportar Afiliaciones')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->color('success')
                        ->action(function (Collection $records) {
                            if ($records->isEmpty()) {
                                Notification::make()
                                    ->warning()
                                    ->title('Selecciona al menos una afiliación')
                                    ->body('Marca los registros que deseas exportar o usa «Seleccionar todos» en la tabla.')
                                    ->send();

                                return;
                            }

                            $token = AffiliationCorporateExportCsvController::storeFiltersAndGetToken([
                                'affiliation_corporate_ids' => $records->pluck('id')->all(),
                            ], 'business');

                            return redirect()->route('business.affiliation-corporates.export-csv', ['token' => $token]);
                        }),
                    BulkAction::make('exportAffiliateCorporatesCsv')
                        ->label('Exportar Afiliados')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->color('success')
                        ->action(function (Collection $records) {
                            if ($records->isEmpty()) {
                                Notification::make()
                                    ->warning()
                                    ->title('Selecciona al menos una afiliación')
                                    ->body('Marca los registros que deseas exportar o usa «Seleccionar todos» en la tabla.')
                                    ->send();

                                return;
                            }

                            $token = AffiliateCorporateExportCsvController::storeFiltersAndGetToken([
                                'affiliation_corporate_ids' => $records->pluck('id')->all(),
                            ], 'business');

                            return redirect()->route('business.affiliate-corporates.export-csv', ['token' => $token]);
                        }),
                    self::changePaymentFrequencyBulkAction(),
                    AffiliationDeletionActions::deleteBulkAction(),
                ]),
            ])
            ->striped();
    }

    private static function userCanChangePaymentFrequency(): bool
    {
        return BusinessFilamentActionAccess::userCan(
            BusinessFilamentActionPermissionRegistry::CHANGE_CORPORATE_PAYMENT_FREQUENCY,
        );
    }

    private static function paymentFrequencyField(?string $currentFrequency = null): ToggleButtons
    {
        $current = CorporatePaymentFrequency::normalize($currentFrequency);

        return ToggleButtons::make('payment_frequency')
            ->label('Nueva frecuencia de pago')
            ->options(CorporatePaymentFrequency::options())
            ->icons([
                CorporatePaymentFrequency::ANUAL => Heroicon::CalendarDays,
                CorporatePaymentFrequency::SEMESTRAL => Heroicon::CalendarDateRange,
                CorporatePaymentFrequency::TRIMESTRAL => Heroicon::Calendar,
                CorporatePaymentFrequency::MENSUAL => Heroicon::Clock,
            ])
            ->disableOptionWhen(fn (string $value): bool => $current !== null && $value === $current)
            ->inline()
            ->required()
            ->live()
            ->validationMessages([
                'required' => 'Seleccione la nueva frecuencia de pago.',
            ]);
    }

    private static function changePaymentFrequencyAction(): Action
    {
        return Action::make('change_payment_frequency')
            ->label('Cambiar frecuencia de pago')
            ->icon(Heroicon::ArrowsRightLeft)
            ->color('warning')
            ->modalIcon(Heroicon::ArrowsRightLeft)
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Cambiar frecuencia de pago')
            ->modalDescription(fn (AffiliationCorporate $record): string => 'Frecuencia actual: '.CorporatePaymentFrequency::label($record->payment_frequency)
                .' · Tarifa anual: '.self::money((float) $record->fee_anual)
                .'. Los avisos de cobro pendientes se anulan y se reemplazan por otros con la nueva frecuencia, por el mismo saldo. '
                .'Administración recibe el aviso por WhatsApp, correo y panel, y puede revertir el cambio.')
            ->modalSubmitActionLabel('Cambiar frecuencia')
            ->form(fn (AffiliationCorporate $record): array => [
                self::paymentFrequencyField($record->payment_frequency),
                Placeholder::make('payment_frequency_preview')
                    ->label('Qué va a pasar')
                    ->content(fn (Get $get): HtmlString => self::paymentFrequencyPreview($record, $get('payment_frequency'))),
            ])
            ->action(function (AffiliationCorporate $record, array $data): void {
                try {
                    $result = CorporatePaymentFrequencyChanger::change($record, (string) ($data['payment_frequency'] ?? ''));
                } catch (CorporatePaymentFrequencyChangeBlockedException|InvalidArgumentException $exception) {
                    Notification::make()->warning()->title('No se cambió la frecuencia')->body($exception->getMessage())->send();

                    return;
                } catch (\Throwable $throwable) {
                    Log::error('NEGOCIOS-AFILIACIONES-CORPORATIVAS: Error al cambiar la frecuencia de pago.', [
                        'affiliation_corporate_id' => $record->getKey(),
                        'error' => $throwable->getMessage(),
                    ]);
                    Notification::make()->danger()->title('No se pudo cambiar la frecuencia')
                        ->body('No se aplicó ningún cambio. Intente de nuevo o contacte a soporte.')->send();

                    return;
                }

                if (! $result['changed']) {
                    Notification::make()->info()->title('Sin cambios')
                        ->body('La afiliación ya tiene frecuencia '.CorporatePaymentFrequency::label($result['frequency']).'.')->send();

                    return;
                }

                $body = 'De '.CorporatePaymentFrequency::label($result['previous']).' a '.CorporatePaymentFrequency::label($result['frequency'])
                    .'. Monto por período: '.self::money($result['period_amount']).'.';

                if ($result['cancelled'] > 0) {
                    $body .= ' '.$result['cancelled'].' '.($result['cancelled'] === 1 ? 'aviso pendiente anulado' : 'avisos pendientes anulados')
                        .' y '.$result['created'].' '.($result['created'] === 1 ? 'aviso nuevo generado' : 'avisos nuevos generados')
                        .'; los PDF se generan en segundo plano.';
                }

                $body .= ' Se avisó a Administración para su validación.';

                Notification::make()->success()->title('Frecuencia de pago actualizada')->body($body)->send();
            })
            ->visible(fn (AffiliationCorporate $record): bool => self::userCanChangePaymentFrequency()
                && ! in_array(mb_strtoupper(trim((string) $record->status), 'UTF-8'), CorporatePaymentFrequencyChanger::BLOCKED_AFFILIATION_STATUSES, true));
    }

    private static function changePaymentFrequencyBulkAction(): BulkAction
    {
        return BulkAction::make('change_payment_frequency_bulk')
            ->label('Cambiar frecuencia de pago')
            ->icon(Heroicon::ArrowsRightLeft)
            ->color('warning')
            ->modalIcon(Heroicon::ArrowsRightLeft)
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Cambiar frecuencia de pago de las afiliaciones seleccionadas')
            ->modalDescription(fn (Collection $records): string => 'Se procesarán '.$records->count().' '.($records->count() === 1 ? 'afiliación' : 'afiliaciones')
                .' por separado. En cada una se recalcula el monto por período y sus avisos de cobro pendientes se reemplazan por otros con la nueva frecuencia, por el mismo saldo. '
                .'Las excluidas, las que ya tienen esa frecuencia y las que tengan un comprobante por aprobar no se modifican. '
                .'Administración recibe un solo aviso consolidado y puede revertir cada cambio por separado.')
            ->modalSubmitActionLabel('Cambiar frecuencia')
            ->form([
                self::paymentFrequencyField(),
            ])
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data): void {
                try {
                    $summary = CorporatePaymentFrequencyChanger::changeMany($records, (string) ($data['payment_frequency'] ?? ''));
                } catch (InvalidArgumentException $exception) {
                    Notification::make()->warning()->title('No se cambió la frecuencia')->body($exception->getMessage())->send();

                    return;
                }

                $lines = [];

                if ($summary['changed'] !== []) {
                    $lines[] = count($summary['changed']).' '.(count($summary['changed']) === 1 ? 'afiliación actualizada' : 'afiliaciones actualizadas').'.';
                }

                if ($summary['created'] > 0) {
                    $lines[] = $summary['cancelled'].' avisos pendientes anulados y '.$summary['created'].' nuevos generados; los PDF se generan en segundo plano.';
                }

                if ($summary['change_ids'] !== []) {
                    $lines[] = 'Se avisó a Administración para su validación.';
                }

                if ($summary['unchanged'] !== []) {
                    $lines[] = count($summary['unchanged']).' ya '.(count($summary['unchanged']) === 1 ? 'tenía' : 'tenían').' esa frecuencia.';
                }

                foreach (array_slice($summary['blocked'], 0, 10) as $blocked) {
                    $lines[] = $blocked['name'].': '.$blocked['reason'];
                }

                if (count($summary['blocked']) > 10) {
                    $lines[] = 'Y '.(count($summary['blocked']) - 10).' más sin cambios.';
                }

                $notification = Notification::make()
                    ->title($summary['changed'] !== [] ? 'Frecuencia de pago actualizada' : 'No se actualizó ninguna afiliación')
                    ->body(implode(' ', $lines));

                $summary['blocked'] === [] && $summary['changed'] !== []
                    ? $notification->success()
                    : $notification->warning();

                $notification->persistent()->send();
            })
            ->visible(fn (): bool => self::userCanChangePaymentFrequency());
    }

    private static function paymentFrequencyPreview(AffiliationCorporate $record, mixed $frequency): HtmlString
    {
        if (CorporatePaymentFrequency::normalize(is_string($frequency) ? $frequency : null) === null) {
            return new HtmlString('<span class="text-sm text-gray-500 dark:text-gray-400">Elija una frecuencia para ver el nuevo monto y los avisos que se generarán.</span>');
        }

        $preview = CorporatePaymentFrequencyChanger::preview($record, (string) $frequency);

        if ($preview['blocked'] !== null) {
            return new HtmlString('<span class="text-sm font-medium text-danger-600 dark:text-danger-400">'.e($preview['blocked']).'</span>');
        }

        if ($preview['unchanged']) {
            return new HtmlString('<span class="text-sm text-gray-500 dark:text-gray-400">Es la frecuencia actual; no hay cambios.</span>');
        }

        $html = '<div class="space-y-2 text-sm text-gray-700 dark:text-gray-200">'
            .'<p>Monto por período: <strong>'.e(self::money($preview['period_amount'])).'</strong> '
            .'('.e(CorporatePaymentFrequency::installmentsPerYear($preview['target'])).' '
            .e(CorporatePaymentFrequency::installmentsPerYear($preview['target']) === 1 ? 'cuota' : 'cuotas').' al año).</p>';

        if ($preview['pending_count'] === 0) {
            return new HtmlString($html.'<p>No hay avisos de cobro pendientes: la nueva frecuencia rige en los próximos cobros.</p></div>');
        }

        $html .= '<p>Se anularán <strong>'.e($preview['pending_count']).'</strong> '
            .e($preview['pending_count'] === 1 ? 'aviso pendiente' : 'avisos pendientes')
            .' (saldo '.e(self::money($preview['pending_balance'])).') y se generarán:</p><ul class="list-disc ps-5">';

        foreach ($preview['schedule'] as $installment) {
            $html .= '<li>'.e($installment['date']).' — '.e(self::money($installment['amount']))
                .($installment['months'] < CorporatePaymentFrequency::monthsPerInstallment($preview['target'])
                    ? ' (prorrateado: '.e($installment['months']).' '.($installment['months'] === 1 ? 'mes' : 'meses').')'
                    : '')
                .'</li>';
        }

        return new HtmlString($html.'</ul></div>');
    }

    private static function money(float $amount): string
    {
        return number_format($amount, 2, ',', '.').' US$';
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private static function audit(string $event, string $route, array $context = []): void
    {
        SecurityAudit::log($event, $route, [
            'panel' => 'business',
            'module' => 'affiliation_corporates',
            ...$context,
        ]);
    }

    /**
     * Detalle de los totales vivos frente a lo guardado en la afiliación.
     */
    private static function activeTotalsTooltip(AffiliationCorporate $record): string
    {
        $totals = ActivePopulationTotals::forRecord($record);
        $lines = ['Calculado con '.$totals['persons'].' afiliado(s) activo(s).'];

        if ($totals['differs']) {
            $lines[] = 'Guardado en la afiliación: '.$totals['stored']['persons'].' pers. · US$ '.number_format($totals['stored']['fee_anual'], 2, ',', '.').' anual · US$ '.number_format($totals['stored']['total_amount'], 2, ',', '.').' por cuota. Pendiente de alinear con la población activa: use «Recalcular totales».';
        }

        if ($totals['without_fee'] > 0) {
            $lines[] = $totals['without_fee'].' afiliado(s) activo(s) sin tarifa.';
        }

        return implode(' ', $lines);
    }
}
