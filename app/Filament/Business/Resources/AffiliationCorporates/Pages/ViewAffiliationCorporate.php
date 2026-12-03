<?php

namespace App\Filament\Business\Resources\AffiliationCorporates\Pages;

use App\Filament\Business\Actions\ReactivateAffiliationAction;
use App\Filament\Business\Resources\AffiliationCorporates\Actions\AffiliationCorporateFichaPdfActions;
use App\Filament\Business\Resources\AffiliationCorporates\AffiliationCorporateResource;
use App\Filament\Business\Resources\AffiliationCorporates\Concerns\OptimizesAffiliationCorporateInfolistPerformance;
use App\Filament\Shared\Affiliations\AffiliationDateCorrectionActions;
use App\Models\AffiliationCorporate;
use App\Models\AffiliationCorporateDocument;
use App\Support\AffiliationCorporates\ExpedienteDocumentDeletion;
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

class ViewAffiliationCorporate extends ViewRecord
{
    use OptimizesAffiliationCorporateInfolistPerformance;

    protected static string $resource = AffiliationCorporateResource::class;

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
                ->url(AffiliationCorporateResource::getUrl())
                ->extraAttributes([
                    'class' => FilamentIosButton::extraClassForFilamentColor('gray'),
                ]),
            ReactivateAffiliationAction::forAffiliation(),
            FilamentIosActionsMenu::make([
                Action::make('generateCertificate')
                    ->label('Generar certificado')
                    ->icon(Heroicon::OutlinedDocumentCheck)
                    ->color('success')
                    ->tooltip('Abre el Generador de Certificado con esta afiliación y todos los afiliados vigentes ya seleccionados.')
                    ->url(fn (AffiliationCorporate $record): string => AffiliationCorporateResource::getUrl('certificate-generator', ['afiliacion' => $record->getKey()]))
                    ->visible(fn (AffiliationCorporate $record): bool => CorporateCertificateGenerator::canAccess()
                        && in_array(strtoupper(trim((string) $record->status)), CorporateCertificateGenerator::CERTIFIABLE_STATUSES, true)),
                Action::make('updatePopulation')
                    ->label('Actualizar población')
                    ->icon(Heroicon::OutlinedUserGroup)
                    ->color('primary')
                    ->tooltip('Subir el archivo de población de la empresa: el sistema propone altas, reactivaciones y bajas, y usted aprueba con OTP.')
                    ->url(fn (AffiliationCorporate $record): string => AffiliationCorporateResource::getUrl('population', ['record' => $record->getKey()]))
                    ->visible(fn (): bool => CorporatePopulationUpdates::canAccess()),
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
                            ->directory('affiliation-corporates/expedientes')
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

                        $this->record->affiliationCorporateDocuments()->createMany(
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

                        $this->record->load('affiliationCorporateDocuments');

                        Notification::make()
                            ->success()
                            ->title('Documentos adjuntados')
                            ->body('El expediente se actualizó correctamente.')
                            ->send();
                    }),
                Action::make('addObservation')
                    ->label('Agregar observación')
                    ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                    ->color('info')
                    ->modalHeading('Registrar observación')
                    ->modalDescription('La observación quedará asociada a esta afiliación corporativa y al analista que la registra.')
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
                        $this->record->affiliationCorporateObservations()->create([
                            'description' => $data['description'],
                            'created_by' => (string) Auth::id(),
                        ]);

                        $this->record->unsetRelation('affiliationCorporateObservations');
                        $this->record->load('affiliationCorporateObservations.createdBy:id,name,email');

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
                    ->modalHeading('Auditoría de la afiliación corporativa')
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
                AffiliationCorporateFichaPdfActions::printCorporatePdfAction(),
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
                'label' => 'Información de la Afiliación Corporativa',
                'detail' => 'Información de la afiliación corporativa (razón social, RIF, correo electrónico y número de teléfono).',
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
                'detail' => 'Documento principal de la afiliación corporativa y los documentos de los afiliados.',
            ],
            'ils_document' => [
                'label' => 'Documento de ILS',
                'detail' => 'Documento de ILS.',
            ],
        ];
    }

    /**
     * Claves ya auditadas para esta afiliación corporativa.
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

        $this->record->affiliationCorporateObservations()->create([
            'description' => $description,
            'created_by' => 'INTEGRACORP-AUDITORIA',
        ]);

        $this->record->audit_items = array_values(array_unique([
            ...$this->auditedItemKeys(),
            ...$validKeys,
        ]));
        $this->record->save();

        $this->record->unsetRelation('affiliationCorporateObservations');
        $this->record->load('affiliationCorporateObservations.createdBy:id,name,email');

        Notification::make()
            ->success()
            ->title('Auditoría registrada')
            ->body('Se registró la observación de auditoría con los puntos seleccionados.')
            ->send();
    }

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return 'Afiliación corporativa '.($this->getRecord()->code ?? '');
    }

    /**
     * Mismo encabezado que la ficha de Administración ({@see RecordPageHeader}).
     */
    public function getHeading(): string|\Illuminate\Contracts\Support\Htmlable
    {
        /** @var \App\Models\AffiliationCorporate $affiliation */
        $affiliation = $this->getRecord();

        return RecordPageHeader::render(
            eyebrow: 'Afiliación corporativa · '.($affiliation->code ?? 'Sin código'),
            title: (string) ($affiliation->name_corporate ?: 'Sin razón social'),
            status: RecordPageHeader::statusFor($affiliation->status),
            chips: [
                filled($affiliation->payment_frequency) ? RecordPageHeader::tag('Pago '.mb_strtolower((string) $affiliation->payment_frequency), RecordPageHeader::TONE_NEUTRAL) : null,
                filled($affiliation->white_company_id) ? RecordPageHeader::tag('Empresa aliada', RecordPageHeader::TONE_VIOLET) : null,
            ],
            facts: [
                'RIF' => $affiliation->rif,
                'Tarifa anual' => RecordPageHeader::money($affiliation->fee_anual, hideZero: true),
                'Monto por cuota' => RecordPageHeader::money($affiliation->total_amount, hideZero: true),
            ],
        );
    }

    /**
     * Descarga un documento del expediente digital. Es una acción de la página (no de la
     * fila): la ficha construye solo la pestaña activa y una acción anidada en la tabla
     * no se puede volver a ubicar en la petición siguiente.
     */
    public function downloadExpedienteDocumentAction(): Action
    {
        return Action::make('downloadExpedienteDocument')
            ->action(function (array $arguments) {
                $document = $this->expedienteDocumentFromArguments($arguments);

                if ($document === null || blank($document->file_path) || ! Storage::disk('public')->exists($document->file_path)) {
                    Notification::make()
                        ->title('No se encontró el archivo')
                        ->body('El documento ya no está disponible. Recargue la página.')
                        ->danger()
                        ->send();

                    return null;
                }

                return response()->download(
                    Storage::disk('public')->path($document->file_path),
                    ExpedienteDocumentDeletion::displayName($document),
                );
            });
    }

    /**
     * Elimina un documento del expediente con motivo obligatorio y traza completa
     * (observación en la bitácora, auditoría y archivo resguardado en privado).
     */
    public function deleteExpedienteDocumentAction(): Action
    {
        return Action::make('deleteExpedienteDocument')
            ->modalHeading(fn (array $arguments): string => 'Eliminar «'.(($document = $this->expedienteDocumentFromArguments($arguments)) ? ExpedienteDocumentDeletion::displayName($document) : 'documento').'»')
            ->modalDescription('El documento sale del expediente y deja de verse aquí. El archivo no se destruye: queda resguardado en el archivo privado del sistema, y en la pestaña Observaciones queda la nota con quién lo eliminó, cuándo y por qué.')
            ->modalIcon(Heroicon::OutlinedTrash)
            ->modalIconColor('danger')
            ->modalSubmitActionLabel('Sí, eliminar documento')
            ->color('danger')
            ->schema([
                Textarea::make('reason')
                    ->label('Motivo de la eliminación')
                    ->placeholder('Ej.: el cliente envió una versión corregida de la factura')
                    ->required()
                    ->minLength(ExpedienteDocumentDeletion::MIN_REASON_LENGTH)
                    ->maxLength(500)
                    ->rows(3),
            ])
            ->action(function (array $data, array $arguments): void {
                $document = $this->expedienteDocumentFromArguments($arguments);

                if ($document === null) {
                    Notification::make()->title('El documento ya no existe')->body('Quizá otra persona lo eliminó. Recargue la página.')->warning()->send();

                    return;
                }

                try {
                    $result = ExpedienteDocumentDeletion::delete($this->record, (int) $document->getKey(), (string) $data['reason'], Auth::user());
                } catch (\InvalidArgumentException $exception) {
                    Notification::make()->title('No se eliminó el documento')->body($exception->getMessage())->danger()->send();

                    return;
                }

                $this->record->unsetRelation('affiliationCorporateDocuments');
                $this->record->unsetRelation('affiliationCorporateObservations');
                $this->record->load(['affiliationCorporateDocuments', 'affiliationCorporateObservations.createdBy:id,name,email']);

                Notification::make()
                    ->title('Documento eliminado')
                    ->body('«'.$result['document'].'» salió del expediente. La nota quedó en Observaciones.')
                    ->success()
                    ->send();
            });
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function expedienteDocumentFromArguments(array $arguments): ?AffiliationCorporateDocument
    {
        $id = (int) ($arguments['document'] ?? 0);

        if ($id <= 0) {
            return null;
        }

        return AffiliationCorporateDocument::query()
            ->whereKey($id)
            ->where('affiliation_corporate_id', $this->record->getKey())
            ->first();
    }
}
