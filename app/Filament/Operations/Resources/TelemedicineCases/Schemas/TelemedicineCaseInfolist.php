<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\TelemedicineCases\Schemas;

use App\Models\ObservationCase;
use App\Models\TelemedicineCase;
use App\Support\Filament\PatientAgeDisplay;
use App\Support\Operations\CaseMessagingAuditLog;
use App\Support\Operations\TelemedicineCaseClaimNumber;
use App\Support\Telemedicine\TelemedicineAmdBitacoraCatalog;
use App\Support\Telemedicine\TelemedicineCaseDocumentsCatalog;
use App\Support\Telemedicine\TelemedicineCaseRecordAction;
use App\Support\Telemedicine\TelemedicineMedicalTeam;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\View as ViewFactory;
use Illuminate\Support\HtmlString;

class TelemedicineCaseInfolist
{
    private const IOS_SECTION_CLASS = 'rounded-[1.75rem] border border-slate-200/90 bg-gradient-to-b from-white to-slate-50/95 shadow-[0_12px_40px_-12px_rgba(15,23,42,0.12)] dark:from-gray-900/90 dark:to-slate-950/95 dark:border-white/10 dark:shadow-[0_12px_40px_-12px_rgba(0,0,0,0.45)]';

    private const IOS_INNER_CLASS = 'rounded-[1.25rem] border border-slate-200/80 bg-white/80 p-4 shadow-inner dark:border-white/10 dark:bg-white/5 sm:p-5';

    /** Tarjeta iOS resaltada (mismo tratamiento que consulta telemédica — paciente). */
    private const IOS_PATIENT_HERO_OUTER = 'relative overflow-hidden rounded-[1.75rem] border border-sky-200/75 bg-gradient-to-b from-sky-50/98 via-white to-slate-50/92 shadow-[0_18px_50px_-14px_rgba(14,165,233,0.28),0_1px_0_0_rgba(255,255,255,0.85)_inset] ring-1 ring-sky-300/45 backdrop-blur-[2px] dark:border-sky-500/30 dark:from-sky-950/55 dark:via-gray-900/96 dark:to-slate-950/92 dark:shadow-[0_22px_60px_-18px_rgba(56,189,248,0.14)] dark:ring-sky-400/25';

    private const IOS_PATIENT_HERO_INNER = 'relative rounded-[1.25rem] border border-white/90 bg-white/90 p-5 shadow-[inset_0_1px_0_0_rgba(255,255,255,0.95),0_10px_28px_-10px_rgba(15,23,42,0.1)] backdrop-blur-md dark:border-white/12 dark:bg-white/[0.07] dark:shadow-[inset_0_1px_0_0_rgba(255,255,255,0.05),0_12px_32px_-12px_rgba(0,0,0,0.35)] sm:p-6';

    private const IOS_ADDRESS_CARD = 'rounded-[1.25rem] border border-emerald-200/75 bg-gradient-to-br from-emerald-50/95 via-white to-slate-50/85 p-4 shadow-[inset_0_1px_0_0_rgba(255,255,255,0.92),0_10px_28px_-12px_rgba(16,185,129,0.18)] ring-1 ring-emerald-300/40 dark:border-emerald-500/30 dark:from-emerald-950/35 dark:via-gray-900/90 dark:to-slate-950/90 dark:ring-emerald-400/25 sm:p-5';

    private const TABS_CONTAINER = 'rounded-[1.75rem] border border-slate-200/85 bg-gradient-to-br from-white via-slate-50/90 to-white p-2 shadow-[0_24px_60px_-26px_rgba(15,23,42,0.2)] ring-1 ring-slate-200/55 dark:border-white/10 dark:from-slate-900/95 dark:via-slate-950/95 dark:to-slate-900/95 dark:ring-white/10 dark:shadow-[0_24px_60px_-24px_rgba(0,0,0,0.55)]';

    private static function formatAddress(?string $state): ?string
    {
        if (! filled($state)) {
            return null;
        }

        return trim((string) $state);
    }

    private static function locationSummary(TelemedicineCase $record): ?string
    {
        $line = collect([
            $record->country?->name,
            $record->state?->definition,
            $record->city?->definition,
        ])
            ->filter()
            ->unique()
            ->implode(' · ');

        return filled($line) ? $line : null;
    }

    private static function mapsSearchUrl(TelemedicineCase $record): ?string
    {
        $query = collect([
            self::formatAddress($record->patient_address),
            $record->city?->definition,
            $record->state?->definition,
            $record->country?->name,
        ])
            ->filter()
            ->implode(', ');

        if (! filled($query)) {
            return null;
        }

        return 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($query);
    }

    private static function statusColor(?string $status): string
    {
        return match ($status) {
            'EN SEGUIMIENTO' => 'warning',
            'CONSULTA INICIAL' => 'info',
            'ALTA MEDICA' => 'success',
            default => 'gray',
        };
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Tabs::make('telemedicineCaseInfolistTabs')
                    ->columnSpanFull()
                    ->persistTab()
                    ->extraAttributes([
                        'class' => self::TABS_CONTAINER,
                    ])
                    ->tabs([
                        Tab::make('Paciente en el caso')
                            ->icon(Heroicon::OutlinedUserCircle)
                            ->schema([
                                Section::make('Datos del paciente en el caso')
                                    ->description('Tarjeta resaltada iOS: identidad registrada en el expediente del caso (puede diferir de la ficha maestra).')
                                    ->icon(Heroicon::OutlinedUserCircle)
                                    ->extraAttributes([
                                        'class' => self::IOS_PATIENT_HERO_OUTER,
                                    ])
                                    ->schema([
                                        Grid::make(['default' => 1, 'sm' => 2, 'lg' => 4])
                                            ->extraAttributes([
                                                'class' => self::IOS_PATIENT_HERO_INNER,
                                            ])
                                            ->schema([
                                                TextEntry::make('patient_name')
                                                    ->label('Nombre completo')
                                                    ->icon(Heroicon::OutlinedUser)
                                                    ->weight('bold')
                                                    ->size(TextSize::Large)
                                                    ->color('gray')
                                                    ->formatStateUsing(fn (?string $state): ?string => filled($state) ? mb_strtoupper($state) : null)
                                                    ->placeholder('—'),

                                                TextEntry::make('telemedicinePatient.nro_identificacion')
                                                    ->label('Número de identificación')
                                                    ->prefix('V-')
                                                    ->icon(Heroicon::OutlinedIdentification)
                                                    ->badge()
                                                    ->color('success')
                                                    ->copyable()
                                                    ->placeholder('—'),

                                                TextEntry::make('patient_age')
                                                    ->formatStateUsing(PatientAgeDisplay::formatter('telemedicinePatient.birth_date'))
                                                    ->label('Edad')
                                                    ->icon(Heroicon::OutlinedCalendar)
                                                    ->placeholder('—'),
                                                TextEntry::make('patient_sex')
                                                    ->label('Sexo')
                                                    ->icon(Heroicon::OutlinedUserGroup)
                                                    ->badge()
                                                    ->color('info')
                                                    ->formatStateUsing(fn (?string $state): ?string => filled($state) ? mb_strtoupper($state) : null)
                                                    ->placeholder('—'),
                                                TextEntry::make('patient_phone')
                                                    ->label('Teléfono principal')
                                                    ->icon(Heroicon::OutlinedDevicePhoneMobile)
                                                    ->copyable()
                                                    ->badge()
                                                    ->color('info')
                                                    ->placeholder('—'),
                                                TextEntry::make('patient_phone_2')
                                                    ->label('Teléfono alternativo')
                                                    ->icon(Heroicon::OutlinedPhone)
                                                    ->copyable()
                                                    ->badge()
                                                    ->color('info')
                                                    ->placeholder('—'),
                                                TextEntry::make('city.definition')
                                                    ->label('Ciudad')
                                                    ->icon(Heroicon::OutlinedBuildingOffice2)
                                                    ->badge()
                                                    ->color('success')
                                                    ->placeholder('—'),
                                                TextEntry::make('state.definition')
                                                    ->label('Estado / provincia')
                                                    ->icon(Heroicon::OutlinedMapPin)
                                                    ->badge()
                                                    ->color('success')
                                                    ->placeholder('—'),
                                                TextEntry::make('country.name')
                                                    ->label('País')
                                                    ->icon(Heroicon::OutlinedGlobeAmericas)
                                                    ->badge()
                                                    ->color('success')
                                                    ->placeholder('—'),
                                            ]),
                                        Grid::make(1)
                                            ->extraAttributes([
                                                'class' => self::IOS_ADDRESS_CARD,
                                            ])
                                            ->schema([
                                                TextEntry::make('patient_address')
                                                    ->label('Dirección de residencia')
                                                    ->icon(Heroicon::OutlinedMapPin)
                                                    ->iconColor('success')
                                                    ->weight('semibold')
                                                    ->size(TextSize::Medium)
                                                    ->columnSpanFull()
                                                    ->wrap()
                                                    ->copyable()
                                                    ->copyMessage('Dirección copiada')
                                                    ->formatStateUsing(fn (?string $state): ?string => self::formatAddress($state))
                                                    ->helperText(function (TelemedicineCase $record): ?string {
                                                        $summary = self::locationSummary($record);

                                                        return filled($summary) ? 'Ubicación: '.$summary : null;
                                                    })
                                                    ->placeholder('Sin dirección registrada en el caso'),
                                            ]),
                                    ])
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('Caso de telemedicina')
                            ->icon(Heroicon::OutlinedClipboardDocumentList)
                            ->schema([
                                Section::make('Caso de telemedicina')
                                    ->description('Identificación, estado, fechas y contexto clínico-administrativo.')
                                    ->icon(Heroicon::OutlinedClipboardDocumentList)
                                    ->headerActions([
                                        TelemedicineCaseClaimNumber::action(),
                                    ])
                                    ->extraAttributes([
                                        'class' => self::IOS_SECTION_CLASS,
                                    ])
                                    ->schema([
                                        Grid::make(['default' => 1, 'sm' => 2, 'lg' => 5])
                                            ->extraAttributes([
                                                'class' => self::IOS_INNER_CLASS,
                                            ])
                                            ->schema([
                                                TextEntry::make('code')
                                                    ->label('Número de caso')
                                                    ->icon(Heroicon::OutlinedHashtag)
                                                    ->badge()
                                                    ->color('success')
                                                    ->copyable()
                                                    ->placeholder('—'),
                                                TextEntry::make('claim_number')
                                                    ->label('N.º de siniestro')
                                                    ->icon(Heroicon::OutlinedShieldCheck)
                                                    ->badge()
                                                    ->color(fn (?string $state): string => filled($state) ? 'primary' : 'warning')
                                                    ->copyable()
                                                    ->placeholder('Sin registrar: se imprime en las facturas del caso')
                                                    ->helperText(fn (TelemedicineCase $record): ?string => filled($record->claim_number)
                                                        ? 'Por '.($record->claim_number_set_by_name ?: '—').' el '.$record->claim_number_set_at?->format('d/m/Y H:i')
                                                        : null),
                                                TextEntry::make('status')
                                                    ->label('Estatus del caso')
                                                    ->icon(Heroicon::OutlinedSignal)
                                                    ->badge()
                                                    ->color(fn (?string $state): string => self::statusColor($state))
                                                    ->placeholder('—'),
                                                TextEntry::make('priority.name')
                                                    ->label('Prioridad')
                                                    ->icon(Heroicon::OutlinedExclamationTriangle)
                                                    ->badge()
                                                    ->color('warning')
                                                    ->placeholder('—'),
                                                TextEntry::make('created_at')
                                                    ->label('Fecha de registro')
                                                    ->icon(Heroicon::OutlinedCalendarDays)
                                                    ->dateTime('d/m/Y H:i')
                                                    ->placeholder('—'),
                                                TextEntry::make('updated_at')
                                                    ->label('Última actualización')
                                                    ->icon(Heroicon::OutlinedClock)
                                                    ->dateTime('d/m/Y H:i')
                                                    ->helperText(fn (?TelemedicineCase $record): ?string => $record?->updated_at
                                                        ? 'Relativo: '.$record->updated_at->diffForHumans()
                                                        : null)
                                                    ->placeholder('—'),
                                                TextEntry::make('telemedicinePatient.full_name')
                                                    ->label('Paciente (ficha)')
                                                    ->icon(Heroicon::OutlinedUser)
                                                    ->weight('medium')
                                                    ->placeholder('—'),
                                                TextEntry::make('telemedicinePatient.code')
                                                    ->label('Código del paciente')
                                                    ->icon(Heroicon::OutlinedIdentification)
                                                    ->badge()
                                                    ->color('gray')
                                                    ->copyable()
                                                    ->placeholder('—'),
                                                TextEntry::make('telemedicine_doctor_id')
                                                    ->label('ID médico (FK)')
                                                    ->icon(Heroicon::OutlinedKey)
                                                    ->badge()
                                                    ->color('gray')
                                                    ->placeholder('—'),
                                                TextEntry::make('telemedicineDoctor.full_name')
                                                    ->label('Médico asignado')
                                                    ->icon(Heroicon::OutlinedUserCircle)
                                                    ->weight('medium')
                                                    ->placeholder(fn (?TelemedicineCase $record): string => $record?->assigned_to_medical_team
                                                        ? TelemedicineMedicalTeam::teamLabel($record).' · pendiente por tomar'
                                                        : '—'),
                                                TextEntry::make('telemedicineDoctor.code')
                                                    ->label('Código del médico')
                                                    ->icon(Heroicon::OutlinedIdentification)
                                                    ->badge()
                                                    ->color('info')
                                                    ->placeholder('—'),
                                                TextEntry::make('assigned_by')
                                                    ->label('Asignado por')
                                                    ->icon(Heroicon::OutlinedUserPlus)
                                                    ->placeholder('—'),
                                                TextEntry::make('reason')
                                                    ->label('Motivo / razón del caso')
                                                    ->icon(Heroicon::OutlinedChatBubbleBottomCenterText)
                                                    ->columnSpanFull()
                                                    ->wrap()
                                                    ->placeholder('—'),
                                                TextEntry::make('ambulanceParking')
                                                    ->label('Estacionamiento de ambulancia')
                                                    ->icon(Heroicon::OutlinedTruck)
                                                    ->placeholder('—'),
                                                TextEntry::make('directionAmbulance')
                                                    ->label('Dirección / indicaciones ambulancia')
                                                    ->icon(Heroicon::OutlinedMapPin)
                                                    ->columnSpanFull()
                                                    ->wrap()
                                                    ->placeholder('—'),
                                            ]),
                                    ])
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('Expediente documental')
                            ->icon(Heroicon::OutlinedFolderOpen)
                            ->schema([
                                Section::make('Centro de documentos del caso')
                                    ->description('Toda la documentación generada y cargada: referencias médicas, coordinación, cotizaciones y órdenes de servicio.')
                                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                                    ->headerActions([
                                        TelemedicineCaseRecordAction::make(),
                                    ])
                                    ->extraAttributes([
                                        'class' => self::IOS_SECTION_CLASS,
                                    ])
                                    ->schema([
                                        TextEntry::make('case_documents_hub')
                                            ->hiddenLabel()
                                            ->html()
                                            ->state(function (TelemedicineCase $record): HtmlString {
                                                return new HtmlString(
                                                    ViewFactory::make(
                                                        'filament.operations.telemedicine-cases.case-documents-hub',
                                                        TelemedicineCaseDocumentsCatalog::hubViewContext($record),
                                                    )->render()
                                                );
                                            }),
                                    ])
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('Bitácoras AMD')
                            ->icon(Heroicon::OutlinedDocumentText)
                            ->schema([
                                Section::make('Bitácoras AMD')
                                    ->description('Historial de informes AMD registrados en la consulta, con datos clínicos y documento asociado.')
                                    ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                                    ->extraAttributes([
                                        'class' => self::IOS_SECTION_CLASS,
                                    ])
                                    ->schema([
                                        TextEntry::make('amd_bitacora_hub')
                                            ->hiddenLabel()
                                            ->html()
                                            ->state(function (TelemedicineCase $record): HtmlString {
                                                return new HtmlString(
                                                    ViewFactory::make(
                                                        'filament.telemedicina.cases.amd-bitacora',
                                                        TelemedicineAmdBitacoraCatalog::viewContext($record),
                                                    )->render()
                                                );
                                            }),
                                    ])
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('Bitácora Observaciones')
                            ->icon(Heroicon::OutlinedBookOpen)
                            ->schema([
                                Section::make('Bitácora de observaciones')
                                    ->description('Historial cronológico de notas y seguimiento del caso. De la más reciente a la más antigua.')
                                    ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                                    ->extraAttributes([
                                        'class' => self::IOS_SECTION_CLASS,
                                    ])
                                    ->schema([
                                        Grid::make(['default' => 1, 'sm' => 3])
                                            ->extraAttributes([
                                                'class' => self::IOS_INNER_CLASS,
                                            ])
                                            ->schema([
                                                TextEntry::make('observations_bitacora_total')
                                                    ->label('Total de notas')
                                                    ->icon(Heroicon::OutlinedQueueList)
                                                    ->badge()
                                                    ->color('info')
                                                    ->state(fn (TelemedicineCase $record): int => $record->observations->count()),
                                                TextEntry::make('observations_bitacora_latest_at')
                                                    ->label('Última nota')
                                                    ->icon(Heroicon::OutlinedClock)
                                                    ->badge()
                                                    ->color('success')
                                                    ->state(fn (TelemedicineCase $record): string => $record->observations->first()?->created_at?->format('d/m/Y H:i') ?? '—'),
                                                TextEntry::make('observations_bitacora_latest_author')
                                                    ->label('Último registro por')
                                                    ->icon(Heroicon::OutlinedUser)
                                                    ->badge()
                                                    ->color('gray')
                                                    ->state(fn (TelemedicineCase $record): string => $record->observations->first()?->createdBy?->name
                                                        ?? $record->observations->first()?->created_by
                                                        ?? '—'),
                                            ]),
                                        RepeatableEntry::make('observations')
                                            ->hiddenLabel()
                                            ->placeholder('Aún no hay observaciones registradas en este caso.')
                                            ->table([
                                                TableColumn::make('#')->width('6%'),
                                                TableColumn::make('Fecha y hora')->width('14%'),
                                                TableColumn::make('Observación')->width('44%'),
                                                TableColumn::make('Registrado por')->width('20%'),
                                                TableColumn::make('Actualización')->width('16%'),
                                            ])
                                            ->schema([
                                                TextEntry::make('id')
                                                    ->label('#')
                                                    ->prefix('#')
                                                    ->weight('bold')
                                                    ->color('gray'),
                                                TextEntry::make('created_at')
                                                    ->label('Fecha y hora')
                                                    ->dateTime('d/m/Y H:i')
                                                    ->icon(Heroicon::OutlinedCalendarDays)
                                                    ->helperText(fn (ObservationCase $record): string => $record->created_at?->diffForHumans() ?? '—'),
                                                TextEntry::make('description')
                                                    ->label('Observación')
                                                    ->wrap()
                                                    ->prose()
                                                    ->formatStateUsing(fn (?string $state): string => filled($state)
                                                        ? trim((string) $state)
                                                        : '—')
                                                    ->tooltip(fn (ObservationCase $record): ?string => filled($record->description)
                                                        ? trim((string) $record->description)
                                                        : null),
                                                TextEntry::make('createdBy.name')
                                                    ->label('Registrado por')
                                                    ->extraEntryWrapperAttributes([
                                                        'class' => 'fi-bitacora-author',
                                                    ])
                                                    ->icon(Heroicon::OutlinedUserCircle)
                                                    ->weight('medium')
                                                    ->placeholder('—')
                                                    ->formatStateUsing(fn (?string $state, ObservationCase $record): string => filled($state)
                                                        ? (string) $state
                                                        : (filled($record->created_by) ? 'Usuario #'.$record->created_by : '—'))
                                                    ->helperText(fn (ObservationCase $record): ?string => $record->createdBy?->email),
                                                TextEntry::make('updated_at')
                                                    ->label('Actualización')
                                                    ->dateTime('d/m/Y H:i')
                                                    ->icon(Heroicon::OutlinedArrowPath)
                                                    ->placeholder('—')
                                                    ->helperText(fn (ObservationCase $record): ?string => $record->updated_at && $record->created_at && ! $record->updated_at->equalTo($record->created_at)
                                                        ? 'Editado: '.$record->updated_at->diffForHumans()
                                                        : 'Sin ediciones'),
                                            ])
                                            ->columnSpanFull(),
                                    ])
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('Bitácora Mensajería Interna')
                            ->icon(Heroicon::OutlinedChatBubbleBottomCenterText)
                            ->schema([
                                Section::make('Bitácora de mensajería')
                                    ->description('Historial completo de la conversación entre analistas durante el seguimiento del caso. Interfaz optimizada para consultas de auditoría.')
                                    ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
                                    ->extraAttributes([
                                        'class' => self::IOS_SECTION_CLASS,
                                    ])
                                    ->schema([
                                        TextEntry::make('case_messaging_audit_log')
                                            ->hiddenLabel()
                                            ->html()
                                            ->state(function (TelemedicineCase $record): HtmlString {
                                                return new HtmlString(
                                                    ViewFactory::make(
                                                        'filament.operations.telemedicine-cases.case-messaging-audit-log',
                                                        CaseMessagingAuditLog::viewContext($record),
                                                    )->render()
                                                );
                                            }),
                                    ])
                                    ->columnSpanFull(),
                            ]),
                    ]),
            ]);
    }
}
