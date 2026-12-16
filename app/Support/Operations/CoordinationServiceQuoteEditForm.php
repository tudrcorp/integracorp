<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Filament\Operations\Resources\OperationCoordinationServices\Tables\OperationCoordinationServicesTable;
use App\Models\OperationCoordinationService;
use App\Models\OperationQuoteGenerator;
use App\Models\Supplier;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

final class CoordinationServiceQuoteEditForm
{
    /**
     * @return array<int, mixed>
     */
    public static function schema(): array
    {
        return [
            Section::make('Parámetros de cotización')
                ->description('Ajuste proveedor, precios, % de utilidad por ítem, factura y observaciones. Los cambios se reflejan en el PDF al guardar.')
                ->icon(Heroicon::OutlinedCalculator)
                ->iconColor('warning')
                ->schema([
                    Grid::make(1)
                        ->schema([
                            ManageQuoteSupplierCreator::configureSelect(
                                Select::make('edit_quote_supplier_id')
                                    ->label('Proveedor')
                                    ->options(fn (): array => Supplier::query()
                                        ->orderBy('name')
                                        ->pluck('name', 'id')
                                        ->all())
                                    ->searchable()
                                    ->preload()
                                    ->required()
                                    ->live()
                                    ->native(false)
                                    ->prefixIcon(Heroicon::OutlinedBuildingOffice2)
                                    ->afterStateUpdated(function (mixed $state, Set $set): void {
                                        $set(
                                            'edit_quote_supplier_address',
                                            CoordinationServiceItemsManager::resolveManageQuoteSupplierAddress($state)
                                        );
                                        $set(
                                            'edit_quote_supplier_phone',
                                            CoordinationServiceItemsManager::resolveManageQuoteSupplierPhone($state)
                                        );
                                    })
                                    ->helperText('Seleccione el proveedor. Si no aparece en la lista, créelo con la acción del campo.'),
                            ),
                            Grid::make(['default' => 1, 'md' => 2])
                                ->schema([
                                    TextInput::make('edit_quote_supplier_address')
                                        ->label('Dirección del proveedor')
                                        ->readOnly()
                                        ->dehydrated()
                                        ->placeholder('Se completa al seleccionar el proveedor')
                                        ->prefixIcon(Heroicon::OutlinedMapPin),
                                    TextInput::make('edit_quote_supplier_phone')
                                        ->label('Teléfono del proveedor')
                                        ->tel()
                                        ->readOnly()
                                        ->dehydrated()
                                        ->placeholder('Se completa al seleccionar el proveedor')
                                        ->prefixIcon(Heroicon::OutlinedPhone),
                                ]),
                        ])
                        ->columnSpanFull(),
                    TextInput::make('edit_quote_bcv_rate')
                        ->label('Tasa BCV del día')
                        ->prefix('Bs.')
                        ->numeric()
                        ->readOnly()
                        ->dehydrated()
                        ->helperText('Referencia usada al crear la cotización.')
                        ->extraAttributes(['class' => 'fi-manage-quote-readonly-field'])
                        ->columnSpanFull(),
                    Hidden::make('edit_quote_id')->dehydrated(false),
                    self::addItemBlock(),
                    QuoteLineItemsTable::make('edit_quote_line_items', '../../edit_quote_bcv_rate', editableItems: true),
                    Hidden::make('edit_quote_is_courtesy')->dehydrated(false),
                    Placeholder::make('edit_quote_summary_panel')
                        ->hiddenLabel()
                        ->content(fn (Get $get): HtmlString => self::summaryPanel($get))
                        ->columnSpanFull(),
                    QuoteInvoiceFormFields::make(
                        'edit_quote_',
                        fn (Get $get): bool => ! (bool) $get('edit_quote_is_courtesy')
                            && QuoteInvoiceFormFields::lineItemsAreInvoiceable(is_array($get('edit_quote_line_items')) ? $get('edit_quote_line_items') : []),
                    ),
                    Textarea::make('edit_quote_observations')
                        ->label('Observaciones de la cotización')
                        ->rows(4)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                ])
                ->columnSpanFull(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(OperationQuoteGenerator $quote): array
    {
        $items = is_array($quote->items) ? $quote->items : [];
        $usesItemPricing = QuoteLinePricing::usesItemPricing($items);
        $legacyPercentage = (float) ($quote->porcentaje_ganancia ?? 0) > 0 ? $quote->porcentaje_ganancia : null;

        return [
            'edit_quote_id' => (int) $quote->getKey(),
            'edit_quote_bcv_rate' => CoordinationServiceQuoteManager::resolveBcvRateFromQuote($quote),
            'edit_quote_supplier_id' => $quote->supplier_id,
            'edit_quote_supplier_address' => $quote->supplier_address
                ?? CoordinationServiceItemsManager::resolveManageQuoteSupplierAddress($quote->supplier_id),
            'edit_quote_supplier_phone' => CoordinationServiceItemsManager::resolveManageQuoteSupplierPhone($quote->supplier_id),
            'edit_quote_line_items' => collect($items)
                ->map(fn (array $item): array => [
                    'key' => $item['key'] ?? null,
                    'category' => $item['category'] ?? null,
                    'label' => $item['label'] ?? '—',
                    // Un medicamento de una cotización anterior a la cantidad abre con 1, así su total no cambia.
                    QuoteLinePricing::QUANTITY_KEY => QuoteLinePricing::quantityApplies($item['key'] ?? null)
                        ? (QuoteLinePricing::quantity($item) ?? (array_key_exists(QuoteLinePricing::QUANTITY_KEY, $item) ? null : 1))
                        : 1,
                    'unit_price_usd' => OperationCoordinationServicesTable::decimalOrNull($item['unit_price_usd'] ?? null),
                    'unit_price_ves' => OperationCoordinationServicesTable::decimalOrNull($item['unit_price_ves'] ?? null),
                    // Una cotización anterior al % por ítem aplicaba un % global: se reparte igual en
                    // cada ítem, así el total no cambia al abrirla.
                    'profit_percentage' => $usesItemPricing
                        ? QuoteLinePricing::percentage($item['profit_percentage'] ?? null)
                        : QuoteLinePricing::percentage($legacyPercentage),
                ])
                ->values()
                ->all(),
            'edit_quote_is_courtesy' => (bool) $quote->is_courtesy,
            'edit_quote_generates_invoice' => (bool) $quote->generates_invoice,
            'edit_quote_invoice_payer_type' => $quote->invoice_payer_type,
            'edit_quote_invoice_payer_address' => $quote->invoice_payer_address,
            'edit_quote_invoice_payer_phone' => $quote->invoice_payer_phone,
            'edit_quote_invoice_payer_email' => $quote->invoice_payer_email,
            'edit_quote_observations' => $quote->observations,
        ];
    }

    /**
     * «Agregar ítem»: busca en la coordinación y, si la cotización lo permite, en el catálogo (o un
     * medicamento a mano, con cantidad e indicaciones). La fila se suma a la tabla; el servidor
     * vuelve a validar al guardar ({@see QuoteItemsEditor::apply()}).
     */
    private static function addItemBlock(): Fieldset
    {
        $isNewMedication = fn (Get $get): bool => str_starts_with((string) $get('edit_quote_add_item'), QuoteItemsEditor::OPTION_MANUAL);

        return Fieldset::make('Agregar ítem a la cotización')
            ->columns(['default' => 1, 'md' => 6])
            ->columnSpanFull()
            ->schema([
                Select::make('edit_quote_add_item')
                    ->label('Ítem')
                    ->placeholder('Busque un ítem de la coordinación o del catálogo')
                    ->searchable()
                    ->native(false)
                    ->searchDebounce(300)
                    ->searchPrompt(fn (Get $get, mixed $livewire): string => self::searchPrompt($get, $livewire))
                    ->searchingMessage('Buscando…')
                    ->noSearchResultsMessage('Nada disponible con ese nombre.')
                    ->options(fn (Get $get, mixed $livewire): array => ($context = self::context($get, $livewire)) !== null
                        ? collect(QuoteItemsEditor::addableExisting($context['record'], $context['quote'], QuoteItemsEditor::rowKeys($get('edit_quote_line_items'))->all()))
                            ->map(fn (string $label): string => $label.' · de esta coordinación')
                            ->all()
                        : [])
                    ->getSearchResultsUsing(fn (string $search, Get $get, mixed $livewire): array => ($context = self::context($get, $livewire)) !== null
                        ? QuoteItemsEditor::search($context['record'], $context['quote'], $search, QuoteItemsEditor::rowKeys($get('edit_quote_line_items'))->all())
                        : [])
                    ->getOptionLabelUsing(fn (mixed $value): ?string => self::optionLabel($value))
                    ->helperText('Lo que quite de la tabla vuelve a pendiente en la coordinación. Nada se guarda hasta pulsar «Guardar cotización».')
                    ->live()
                    ->dehydrated(false)
                    ->columnSpan(['default' => 1, 'md' => 6]),
                TextInput::make('edit_quote_add_quantity')
                    ->label('Cantidad')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(QuoteLinePricing::MAX_QUANTITY)
                    ->default(1)
                    ->visible($isNewMedication)
                    ->dehydrated(false)
                    ->columnSpan(['default' => 1, 'md' => 1]),
                TextInput::make('edit_quote_add_duration')
                    ->label('Duración (días)')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(QuoteItemsEditor::DURATION_MAX)
                    ->placeholder('Opcional')
                    ->visible($isNewMedication)
                    ->dehydrated(false)
                    ->columnSpan(['default' => 1, 'md' => 1]),
                TextInput::make('edit_quote_add_indications')
                    ->label('Indicaciones')
                    ->placeholder('Ej.: 1 tableta cada 8 horas')
                    ->maxLength(QuoteItemsEditor::INDICATIONS_MAX)
                    ->visible($isNewMedication)
                    ->dehydrated(false)
                    ->columnSpan(['default' => 1, 'md' => 4]),
                Actions::make([
                    Action::make('addQuoteLine')
                        ->label('Agregar a la cotización')
                        ->icon(Heroicon::OutlinedPlus)
                        ->color('primary')
                        ->disabled(fn (Get $get): bool => blank($get('edit_quote_add_item')))
                        ->action(fn (Get $get, Set $set, mixed $livewire) => self::addLine($get, $set, $livewire)),
                ])->key('editQuoteAddItemActions')->columnSpanFull(),
            ]);
    }

    private static function addLine(Get $get, Set $set, mixed $livewire): void
    {
        $context = self::context($get, $livewire);
        $option = (string) $get('edit_quote_add_item');

        if ($context === null || $option === '') {
            return;
        }

        $rows = is_array($get('edit_quote_line_items')) ? $get('edit_quote_line_items') : [];

        try {
            $row = QuoteItemsEditor::rowFor($context['record'], $context['quote'], $option, QuoteItemsEditor::rowKeys($rows)->all(), [
                'quantity' => $get('edit_quote_add_quantity'),
                'indications' => $get('edit_quote_add_indications'),
                'duration' => $get('edit_quote_add_duration'),
            ]);
        } catch (ServiceOrderFlowException $exception) {
            Notification::make()->title('No se agregó el ítem')->body($exception->getMessage())->warning()->send();

            return;
        }

        $rate = OperationCoordinationServicesTable::decimalOrNull($get('edit_quote_bcv_rate'));
        $usd = OperationCoordinationServicesTable::decimalOrNull($row['unit_price_usd'] ?? null);
        $row['unit_price_ves'] = $row['unit_price_ves'] ?? (($rate !== null && $usd !== null) ? round($usd * $rate, 2) : null);
        $rows[(string) Str::uuid()] = $row;

        $set('edit_quote_line_items', $rows);
        $set('edit_quote_add_item', null);
        $set('edit_quote_add_quantity', 1);
        $set('edit_quote_add_duration', null);
        $set('edit_quote_add_indications', null);

        Notification::make()
            ->title('Ítem agregado')
            ->body('«'.$row['label'].'» está en la tabla: complete su precio y pulse «Guardar cotización».')
            ->success()
            ->send();
    }

    /**
     * @return array{record: OperationCoordinationService, quote: OperationQuoteGenerator}|null
     */
    private static function context(Get $get, mixed $livewire): ?array
    {
        $record = QuoteInvoiceFormFields::record($livewire);
        $quoteId = (int) $get('edit_quote_id');

        if ($record === null || $quoteId <= 0) {
            return null;
        }

        $quote = OperationQuoteGenerator::query()->find($quoteId);

        if (! $quote instanceof OperationQuoteGenerator
            || (int) $quote->operation_coordination_service_id !== (int) $record->getKey()
            || ! CoordinationServiceQuoteManager::isQuotePendingForApproval($quote)) {
            return null;
        }

        return ['record' => $record, 'quote' => $quote];
    }

    private static function searchPrompt(Get $get, mixed $livewire): string
    {
        $context = self::context($get, $livewire);

        if ($context === null || ! QuoteItemsEditor::allowsNewItems($context['record'], $context['quote'])) {
            return 'Escriba para buscar entre los ítems pendientes de esta coordinación.';
        }

        return QuoteItemsEditor::kind($context['quote']) === 'medication'
            ? 'Escriba el nombre: elija uno de la coordinación o «➕ Agregar» para uno nuevo (mínimo 3 letras).'
            : 'Escriba el nombre: elija uno de la coordinación o uno nuevo del catálogo.';
    }

    private static function optionLabel(mixed $value): ?string
    {
        $value = (string) $value;

        if (str_starts_with($value, QuoteItemsEditor::OPTION_MANUAL)) {
            return '➕ '.substr($value, strlen(QuoteItemsEditor::OPTION_MANUAL)).' (nuevo, escrito a mano)';
        }

        if (str_starts_with($value, QuoteItemsEditor::OPTION_CATALOG)) {
            [$kind, $id] = array_pad(explode(':', substr($value, strlen(QuoteItemsEditor::OPTION_CATALOG)), 2), 2, '');
            $entry = ClinicalServiceCatalog::find($kind, $id);

            return $entry !== null ? '➕ '.trim((string) $entry->getAttribute('name')).' · nuevo del catálogo' : null;
        }

        return $value !== '' ? $value : null;
    }

    public static function summaryPanel(Get $get): HtmlString
    {
        return QuoteSummaryPanel::render(
            is_array($get('edit_quote_line_items')) ? $get('edit_quote_line_items') : [],
            OperationCoordinationServicesTable::decimalOrNull($get('edit_quote_bcv_rate')),
        );
    }
}
