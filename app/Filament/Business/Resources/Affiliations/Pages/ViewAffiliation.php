<?php

namespace App\Filament\Business\Resources\Affiliations\Pages;

use App\Filament\Business\Actions\ReactivateAffiliationAction;
use App\Filament\Business\Resources\Affiliations\Actions\AffiliationFichaPdfActions;
use App\Filament\Business\Resources\Affiliations\AffiliationResource;
use App\Filament\Business\Resources\Affiliations\Concerns\OptimizesAffiliationInfolistPerformance;
use App\Filament\Shared\Affiliations\AffiliationDateCorrectionActions;
use App\Filament\Shared\Affiliations\MergeFamilyGroupAction;
use App\Filament\Shared\Affiliations\RevertFamilyMergeAction;
use App\Models\Affiliation;
use App\Support\Filament\FilamentIosActionsMenu;
use App\Support\Filament\FilamentIosButton;
use App\Support\Filament\RecordPageHeader;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class ViewAffiliation extends ViewRecord
{
    use OptimizesAffiliationInfolistPerformance;

    protected static string $resource = AffiliationResource::class;

    public function getRelationManagers(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Volver')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(AffiliationResource::getUrl())
                ->extraAttributes([
                    'class' => FilamentIosButton::extraClassForFilamentColor('gray'),
                ]),
            ReactivateAffiliationAction::forAffiliation(),
            FilamentIosActionsMenu::make([
                Action::make('generateCertificate')
                    ->label('Generar certificado')
                    ->icon(Heroicon::OutlinedDocumentCheck)
                    ->color('success')
                    ->tooltip('Abre el Generador de Certificado con esta afiliación y todos los afiliados que llevan carnet ya seleccionados.')
                    ->url(fn (Affiliation $record): string => AffiliationResource::getUrl('certificate-generator', ['afiliacion' => $record->getKey()]))
                    ->visible(fn (Affiliation $record): bool => CertificateGenerator::canAccess()
                        && in_array(strtoupper(trim((string) $record->status)), CertificateGenerator::CERTIFIABLE_STATUSES, true)),
                Action::make('goToPayments')
                    ->label('Ver pagos realizados')
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->color('primary')
                    ->url(fn (): string => AffiliationResource::getUrl('payments', ['record' => $this->getRecord()])),
                Action::make('attachDocuments')
                    ->label('Adjuntar documentos')
                    ->icon(Heroicon::OutlinedPaperClip)
                    ->color('primary')
                    ->modalHeading('Adjuntar documentos al expediente')
                    ->modalDescription('Puedes cargar uno o varios archivos en PDF o imagen.')
                    ->modalSubmitActionLabel('Adjuntar')
                    ->modalCancelActionLabel('Cancelar')
                    ->modalSubmitAction(
                        fn (Action $action) => $action
                            ->color('primary')
                            ->extraAttributes([
                                'class' => FilamentIosButton::extraClassForFilamentColor('primary'),
                            ])
                    )
                    ->modalCancelAction(
                        fn (Action $action) => $action
                            ->color('gray')
                            ->extraAttributes([
                                'class' => FilamentIosButton::extraClassForFilamentColor('gray'),
                            ])
                    )
                    ->form([
                        FileUpload::make('documents')
                            ->label('Documentos')
                            ->disk('public')
                            ->directory('affiliations/expedientes')
                            ->preserveFilenames()
                            ->multiple()
                            ->acceptedFileTypes([
                                'application/pdf',
                                'image/jpeg',
                                'image/png',
                                'image/webp',
                            ])
                            ->maxFiles(15)
                            ->maxSize(10240)
                            ->downloadable()
                            ->openable()
                            ->required(),
                    ])
                    ->action(function (array $data): void {
                        $files = collect($data['documents'] ?? [])
                            ->filter(fn (mixed $path): bool => is_string($path) && $path !== '')
                            ->values();

                        if ($files->isEmpty()) {
                            return;
                        }

                        $userId = auth()->id();

                        $this->record->affiliationDocuments()->createMany(
                            $files
                                ->map(function (string $path) use ($userId): array {
                                    return [
                                        'file_path' => $path,
                                        'original_name' => basename($path),
                                        'mime_type' => Storage::disk('public')->mimeType($path) ?: null,
                                        'file_size' => Storage::disk('public')->size($path) ?: null,
                                        'uploaded_by' => $userId,
                                    ];
                                })
                                ->all(),
                        );

                        $this->record->load('affiliationDocuments');

                        Notification::make()
                            ->success()
                            ->title('Documentos adjuntados')
                            ->body('El expediente se actualizó correctamente.')
                            ->send();
                    }),
                MergeFamilyGroupAction::make(),
                RevertFamilyMergeAction::make(),
                Action::make('addObservation')
                    ->label('Agregar observación')
                    ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                    ->color('info')
                    ->modalHeading('Registrar observación')
                    ->modalDescription('La observación quedará asociada a esta afiliación y al analista que la registra.')
                    ->modalSubmitActionLabel('Guardar')
                    ->modalCancelActionLabel('Cancelar')
                    ->modalSubmitAction(
                        fn (Action $action) => $action
                            ->color('info')
                            ->extraAttributes([
                                'class' => FilamentIosButton::extraClassForFilamentColor('info'),
                            ])
                    )
                    ->modalCancelAction(
                        fn (Action $action) => $action
                            ->color('gray')
                            ->extraAttributes([
                                'class' => FilamentIosButton::extraClassForFilamentColor('gray'),
                            ])
                    )
                    ->form([
                        Textarea::make('description')
                            ->label('Texto de la observación')
                            ->placeholder('Escriba la nota o seguimiento administrativo…')
                            ->required()
                            ->minLength(2)
                            ->maxLength(5000)
                            ->rows(5),
                    ])
                    ->action(function (array $data): void {
                        $this->record->affiliationObservations()->create([
                            'description' => $data['description'],
                            'created_by' => (string) Auth::id(),
                        ]);

                        $this->record->unsetRelation('affiliationObservations');
                        $this->record->load('affiliationObservations.createdBy:id,name,email');

                        Notification::make()
                            ->success()
                            ->title('Observación guardada')
                            ->send();
                    }),
                Action::make('audit')
                    ->label('Auditoría')
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->color('warning')
                    ->visible(fn (): bool => $this->pendingAuditItems() !== [])
                    ->modalHeading('Auditoría de la afiliación')
                    ->modalDescription('Seleccione uno o varios puntos auditados. Se registrará una observación automática a nombre de INTEGRACORP-AUDITORIA y los puntos auditados se retirarán de la lista.')
                    ->modalSubmitActionLabel('Registrar auditoría')
                    ->modalCancelActionLabel('Cancelar')
                    ->modalSubmitAction(
                        fn (Action $action) => $action
                            ->color('warning')
                            ->extraAttributes([
                                'class' => FilamentIosButton::extraClassForFilamentColor('warning'),
                            ])
                    )
                    ->modalCancelAction(
                        fn (Action $action) => $action
                            ->color('gray')
                            ->extraAttributes([
                                'class' => FilamentIosButton::extraClassForFilamentColor('gray'),
                            ])
                    )
                    ->form([
                        CheckboxList::make('items')
                            ->label('Puntos a auditar')
                            ->options(fn (): array => $this->pendingAuditItemOptions())
                            ->descriptions(fn (): array => $this->pendingAuditItemDescriptions())
                            ->required()
                            ->bulkToggleable()
                            ->columns(1),
                    ])
                    ->action(function (array $data): void {
                        $this->registerAudit($data['items'] ?? []);
                    }),
                AffiliationDateCorrectionActions::correct(),
                AffiliationDateCorrectionActions::revert(),
                EditAction::make()
                    ->label('Editar')
                    ->icon(Heroicon::OutlinedPencil)
                    ->color('primary'),
                AffiliationFichaPdfActions::printIndividualPdfAction(),
            ]),
        ];
    }

    /**
     * Catálogo de puntos auditables: clave => [label, detail].
     *
     * @return array<string, array{label: string, detail: string}>
     */
    public static function auditItemsCatalog(): array
    {
        return [
            'affiliation_info' => [
                'label' => 'Información de la Afiliación',
                'detail' => 'Información de la afiliación (nombre y apellido del titular, cédula de identidad o RIF, correo electrónico y número de teléfono).',
            ],
            'payer_info' => [
                'label' => 'Información completa del Pagador',
                'detail' => 'Información completa del pagador (responsable de pago).',
            ],
            'affiliates_info' => [
                'label' => 'Información del/los Afiliado(s)',
                'detail' => 'Información de los afiliados (nombre y apellido, cédula de identidad o RIF, correo electrónico y número de teléfono).',
            ],
            'medical_record' => [
                'label' => 'Ficha Médica (Afiliación Plan Especial)',
                'detail' => 'Ficha médica de la afiliación (declaración del plan especial).',
            ],
            'main_documents' => [
                'label' => 'Documento principal de la Afiliación y documentos de los Afiliados',
                'detail' => 'Documento principal de la afiliación y los documentos de los afiliados.',
            ],
            'ils_document' => [
                'label' => 'Documento de ILS',
                'detail' => 'Documento de ILS.',
            ],
        ];
    }

    /**
     * Claves ya auditadas para esta afiliación.
     *
     * @return array<int, string>
     */
    private function auditedItemKeys(): array
    {
        return array_values(array_filter(
            (array) ($this->record->audit_items ?? []),
            fn (mixed $key): bool => is_string($key) && array_key_exists($key, self::auditItemsCatalog()),
        ));
    }

    /**
     * Ítems del catálogo que aún no han sido auditados.
     *
     * @return array<string, array{label: string, detail: string}>
     */
    private function pendingAuditItems(): array
    {
        return array_diff_key(self::auditItemsCatalog(), array_flip($this->auditedItemKeys()));
    }

    /**
     * @return array<string, string>
     */
    private function pendingAuditItemOptions(): array
    {
        return array_map(fn (array $item): string => $item['label'], $this->pendingAuditItems());
    }

    /**
     * @return array<string, string>
     */
    private function pendingAuditItemDescriptions(): array
    {
        return array_map(fn (array $item): string => $item['detail'], $this->pendingAuditItems());
    }

    /**
     * @param  array<int, string>  $selectedKeys
     */
    private function registerAudit(array $selectedKeys): void
    {
        $catalog = self::auditItemsCatalog();

        $validKeys = array_values(array_filter(
            $selectedKeys,
            fn (mixed $key): bool => is_string($key) && array_key_exists($key, $catalog) && ! in_array($key, $this->auditedItemKeys(), true),
        ));

        if ($validKeys === []) {
            return;
        }

        $analyst = Auth::user()?->name ?? 'Analista';
        $auditedAt = now()->format('d/m/Y H:i');

        $lines = array_map(
            fn (string $key): string => '• '.$catalog[$key]['detail'],
            $validKeys,
        );

        $description = 'Auditoría registrada por el analista '.$analyst.' el '.$auditedAt.'.'.PHP_EOL
            .'Puntos auditados:'.PHP_EOL
            .implode(PHP_EOL, $lines);

        $this->record->affiliationObservations()->create([
            'description' => $description,
            'created_by' => 'INTEGRACORP-AUDITORIA',
        ]);

        $this->record->audit_items = array_values(array_unique([
            ...$this->auditedItemKeys(),
            ...$validKeys,
        ]));
        $this->record->save();

        $this->record->unsetRelation('affiliationObservations');
        $this->record->load('affiliationObservations.createdBy:id,name,email');

        Notification::make()
            ->success()
            ->title('Auditoría registrada')
            ->body('Se registró la observación de auditoría con los puntos seleccionados.')
            ->send();
    }

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return 'Afiliación '.($this->getRecord()->code ?? '');
    }

    /**
     * Mismo encabezado que la ficha de Administración ({@see RecordPageHeader}).
     */
    public function getHeading(): string|\Illuminate\Contracts\Support\Htmlable
    {
        /** @var \App\Models\Affiliation $affiliation */
        $affiliation = $this->getRecord();

        return RecordPageHeader::render(
            eyebrow: 'Afiliación individual · '.($affiliation->code ?? 'Sin código'),
            title: (string) ($affiliation->full_name_ti ?: 'Sin nombre de titular'),
            status: RecordPageHeader::statusFor($affiliation->status),
            chips: [
                filled($affiliation->plan?->description) ? RecordPageHeader::tag((string) $affiliation->plan->description) : null,
                filled($affiliation->payment_frequency) ? RecordPageHeader::tag('Pago '.mb_strtolower((string) $affiliation->payment_frequency), RecordPageHeader::TONE_NEUTRAL) : null,
                filled($affiliation->white_company_id) ? RecordPageHeader::tag('Empresa aliada', RecordPageHeader::TONE_VIOLET) : null,
            ],
            facts: [
                'Cédula titular' => $affiliation->nro_identificacion_ti,
                'Tarifa anual' => RecordPageHeader::money($affiliation->fee_anual, hideZero: true),
                'Monto por cuota' => RecordPageHeader::money($affiliation->total_amount, hideZero: true),
            ],
        );
    }
}
