<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\ObservationCase;
use App\Models\OperationAccountsPayable;
use App\Models\OperationCoordinationService;
use App\Models\OperationQuoteGenerator;
use App\Models\OperationServiceOrder;
use App\Models\OperationServiceOrderItem;
use App\Models\Supplier;
use App\Models\TelemedicinePriority;
use App\Models\User;
use App\Support\SecurityAudit;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\TextInput;
use Filament\Actions\Action;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * Corrección de una orden de servicio por un analista de Operaciones.
 *
 * Se corrigen datos descriptivos (proveedor, descripción, observaciones, tipo, prioridad, cita, fecha de entrega
 * del medicamento) e ítems. No se tocan montos, tasa, moneda, método de pago ni estados: salen de la cotización y
 * de los pagos. El motivo es obligatorio y cada edición deja en la bitácora del caso, en la traza de la orden y en
 * la auditoría qué cambió (antes → después), quién y por qué. Las órdenes anuladas no se editan.
 */
final class ServiceOrderEditor
{
    public const AUDIT_EDITED = 'AUDIT_OPERATIONS_SERVICE_ORDER_EDITED';

    public const AUDIT_ROUTE = 'operations.service-orders.edit';

    public const BITACORA_PREFIX = 'ORDEN DE SERVICIO EDITADA';

    public const REASON_MIN = 10;

    public const SERVICE_TYPES = ['MEDICAMENTOS', 'LABORATORIOS', 'IMAGENOLOGIA', 'ESPECIALISTA'];

    private const FINALIZED = 'FINALIZADO';

    private const MAX_ITEMS = 100;

    public static function canEdit(OperationServiceOrder $order): bool
    {
        return mb_strtoupper(trim((string) $order->status)) !== ServiceOrderAnnulment::STATUS_ANNULLED;
    }

    /**
     * Ya hay una cuenta por pagar vigente al proveedor: cambiarlo descuadraría la factura.
     */
    public static function supplierLocked(OperationServiceOrder $order): bool
    {
        return OperationAccountsPayable::currentForOrder((int) $order->getKey()) instanceof OperationAccountsPayable;
    }

    /**
     * Ítem ligado al inventario en una orden finalizada: su cantidad ya se descontó y no se cambia ni se quita.
     */
    public static function itemLocked(OperationServiceOrder $order, OperationServiceOrderItem $item): bool
    {
        return self::isFinalized($order) && filled($item->operation_inventory_id);
    }

    /**
     * @return array<string, mixed>
     */
    public static function fillData(OperationServiceOrder $order): array
    {
        $order->loadMissing('operationServiceOrderItems');

        return [
            'version' => self::version($order),
            'supplier_id' => $order->supplier_id,
            'supplier_external' => $order->supplier_external,
            'description' => $order->description,
            'observations' => $order->observations,
            'service_type' => $order->service_type,
            'telemedicine_priority_id' => $order->telemedicine_priority_id,
            'appointment_at' => $order->appointment_at?->format('Y-m-d H:i:s'),
            'medication_delivered_on' => $order->medication_delivered_on?->toDateString(),
            'items' => $order->operationServiceOrderItems->sortBy('id')->map(fn (OperationServiceOrderItem $item): array => [
                'id' => $item->getKey(),
                'item_name' => $item->item_name,
                'category' => $item->category,
                'item_unit' => $item->item_unit,
                'quantity' => $item->quantity,
                'dosage_instruction' => $item->dosage_instruction,
                ServiceOrderQuoteSync::ROW_KEY => null,
            ])->values()->all(),
            'quote_lines' => [],
            'summary_html' => '',
            'reason' => null,
        ];
    }

    /**
     * Los 4 pasos del modal: Orden → Ítems → Cotización (solo si cambia el monto) → Revisar y guardar.
     *
     * @return list<Step>
     */
    public static function formSteps(OperationServiceOrder $order): array
    {
        $order->loadMissing('operationServiceOrderItems');
        $quote = ServiceOrderQuoteSync::quoteFor($order);
        $blockReason = $quote instanceof OperationQuoteGenerator ? ServiceOrderQuoteSync::blockReason($quote) : null;
        $courtesy = (bool) $quote?->is_courtesy;
        $quoteLabel = $quote instanceof OperationQuoteGenerator ? ServiceOrderFlowTrace::quoteLabel($quote) : '';
        $original = self::fillData($order);
        $lockedIds = $order->operationServiceOrderItems->filter(fn (OperationServiceOrderItem $item): bool => self::itemLocked($order, $item))
            ->map(fn (OperationServiceOrderItem $item): int => (int) $item->getKey())->values()->all();
        $plan = fn (Get $get): array => ServiceOrderQuoteSync::plan($order, $quote, self::rows($get('items')));
        $affects = fn (Get $get): bool => $plan($get)['affects'];

        return [
            Step::make('Orden')
                ->icon(Heroicon::OutlinedClipboardDocumentList)
                ->description('Proveedor, servicio, cita')
                ->schema([
                    ...self::orderSchema($order, $original),
                    Callout::make(fn (Get $get): string => 'La cotización '.$quoteLabel.' también pasará a '.self::providerLabel($get('supplier_id'), $get('supplier_external')))
                        ->key('quote_provider_notice')
                        ->description('Se actualizan su proveedor y la dirección del proveedor, y se regenera su PDF. Los precios no cambian: si el nuevo proveedor cobra distinto, ajústelos en «Ítems».')
                        ->info()
                        ->icon(Heroicon::OutlinedArrowPath)
                        ->visible(fn (Get $get): bool => $quote !== null && $quote->annulled_at === null && blank($order->doctor_nurse_id)
                            && ((filled($get('supplier_id')) ? (int) $get('supplier_id') : null) !== (filled($quote->supplier_id) ? (int) $quote->supplier_id : null)
                                || (blank($get('supplier_id')) && trim((string) $get('supplier_external')) !== trim((string) $quote->supplier_external)))),
                ]),

            Step::make('Ítems')
                ->icon(Heroicon::OutlinedListBullet)
                ->description(fn (Get $get): string => $affects($get) ? 'Afecta la cotización' : 'Agregar, quitar, cantidades')
                ->schema([
                    Callout::make(fn (): string => 'La cotización '.$quoteLabel.' debe actualizarse')
                        ->description(fn (Get $get): string => implode(' · ', $plan($get)['reasons']).'. Eso cambia el monto: lo ajusta en el paso «Cotización», sin salir de aquí.')
                        ->warning()
                        ->icon(Heroicon::OutlinedExclamationTriangle)
                        ->visible(fn (Get $get): bool => $quote !== null && $blockReason === null && $affects($get)),
                    Callout::make('Estos cambios modifican el monto, pero la cotización '.$quoteLabel.' no se puede cambiar')
                        ->key('quote_blocked_notice')
                        ->description(fn (Get $get): string => ($blockReason ?? '').' Bloqueados: '.implode(' · ', $plan($get)['reasons']).'. Deshágalos para poder guardar; los demás cambios sí se guardan.')
                        ->danger()
                        ->icon(Heroicon::OutlinedLockClosed)
                        ->actions([
                            Action::make('undo_amount_changes')
                                ->label('Deshacer estos cambios')
                                ->color('danger')
                                ->action(fn (Get $get, Set $set) => $set('items', self::undoAmountChanges($original['items'], self::rows($get('items'))))),
                        ])
                        ->visible(fn (Get $get): bool => $blockReason !== null && $affects($get)),
                    Callout::make('Estos cambios también se aplicarán a la cotización '.$quoteLabel)
                        ->key('quote_descriptions_notice')
                        ->description('Nombres e indicaciones de los ítems quedarán iguales en la cotización y en su PDF. Los precios no cambian.')
                        ->info()
                        ->icon(Heroicon::OutlinedArrowPath)
                        ->visible(fn (Get $get): bool => $quote !== null && $quote->annulled_at === null && ! $affects($get)
                            && self::descriptionsEdited($original['items'], self::rows($get('items')))),
                    Callout::make('Esta orden no tiene cotización asociada')
                        ->description('Puede corregir los ítems; no hay montos que ajustar.')
                        ->info()
                        ->visible($quote === null),
                    Repeater::make('items')
                        ->hiddenLabel()
                        ->live()
                        ->schema([
                            Hidden::make('id'),
                            Hidden::make(ServiceOrderQuoteSync::ROW_KEY)->default(fn (): string => ServiceOrderQuoteSync::newRowKey()),
                            Grid::make(['default' => 1, 'md' => 6])->schema([
                                TextInput::make('item_name')->label('Ítem')->required()->maxLength(255)->live(onBlur: true)->columnSpan(['md' => 3]),
                                TextInput::make('quantity')->label('Cantidad')->integer()->minValue(1)->maxValue(100000)->required()
                                    ->live(onBlur: true)
                                    ->readOnly(fn (Get $get): bool => in_array((int) $get('id'), $lockedIds, true))
                                    ->helperText(fn (Get $get): ?string => in_array((int) $get('id'), $lockedIds, true) ? 'Ya se descontó del inventario: no cambia.' : null)
                                    ->columnSpan(['md' => 1]),
                                TextInput::make('item_unit')->label('Unidad')->maxLength(250)->columnSpan(['md' => 1]),
                                Select::make('category')->label('Categoría')->options(array_combine(self::SERVICE_TYPES, self::SERVICE_TYPES))
                                    ->default(fn (): ?string => in_array((string) $order->service_type, self::SERVICE_TYPES, true) ? (string) $order->service_type : null)
                                    ->native(false)->required()->columnSpan(['md' => 1]),
                            ]),
                            Textarea::make('dosage_instruction')->label('Indicación / posología')->rows(2)->maxLength(2000),
                        ])
                        ->minItems(1)
                        ->maxItems(self::MAX_ITEMS)
                        ->addActionLabel('Agregar ítem')
                        ->reorderable(false)
                        ->collapsible()
                        ->itemLabel(fn (array $state): string => (filled($state['item_name'] ?? null) ? (string) $state['item_name'] : 'Nuevo ítem')
                            .(blank($state['id'] ?? null) ? '  ·  Nuevo' : '')
                            .(in_array((int) ($state['id'] ?? 0), $lockedIds, true) ? '  ·  Descontado del inventario' : '')),
                    Html::make(new HtmlString('<p style="margin:0;font-size:13px;opacity:.75">Cambiar el nombre, la unidad o la indicación no afecta la cotización. Agregar, quitar o cambiar la cantidad de un medicamento sí.</p>')),
                ])
                ->afterValidation(function (Get $get, Set $set) use ($order, $quote): void {
                    $set('quote_lines', self::quoteLinesFor($order, $quote, self::rows($get('items')), self::rows($get('quote_lines'))));
                }),

            Step::make('Cotización')
                ->icon(Heroicon::OutlinedCalculator)
                ->description(fn (Get $get): string => match (true) {
                    $quote === null => 'Sin cotización',
                    ! $affects($get) => 'No hace falta',
                    $blockReason !== null => 'Bloqueada: factura o cobro',
                    default => 'Requerida',
                })
                ->schema([
                    Html::make(fn (): HtmlString => new HtmlString('<p style="margin:0;font-size:14px">'.($quote === null
                        ? 'Esta orden no tiene cotización asociada: no hay montos que ajustar.'
                        : 'Los cambios de ítems no cambian el monto de la cotización '.e($quoteLabel).'. Puede continuar.').'</p>'))
                        ->visible(fn (Get $get): bool => $quote === null || ! $affects($get)),
                    Callout::make('No se puede cambiar el monto de la cotización '.$quoteLabel)
                        ->description(($blockReason ?? '').' Vuelva al paso «Ítems» y use «Deshacer estos cambios».')
                        ->danger()
                        ->icon(Heroicon::OutlinedLockClosed)
                        ->visible(fn (Get $get): bool => $blockReason !== null && $affects($get)),
                    Callout::make('Cotización de cortesía')
                        ->description('Los ítems se actualizan en la cotización sin montos.')
                        ->info()
                        ->visible(fn (Get $get): bool => $courtesy && $blockReason === null && $affects($get)),
                    Html::make(fn (): HtmlString => self::quoteHeader($quote))
                        ->visible(fn (Get $get): bool => $quote !== null && ! $courtesy && $blockReason === null && $affects($get)),
                    Repeater::make('quote_lines')
                        ->hiddenLabel()
                        ->addable(false)
                        ->deletable(false)
                        ->reorderable(false)
                        ->table([
                            TableColumn::make('Ítem'),
                            TableColumn::make('Cant.'),
                            TableColumn::make('Costo unitario USD'),
                            TableColumn::make('Ganancia %'),
                        ])
                        ->schema([
                            TextInput::make('label')->disabled()->dehydrated(),
                            TextInput::make('quantity')->disabled()->dehydrated(),
                            TextInput::make('unit_price_usd')
                                ->numeric()
                                ->minValue(0.01)
                                ->maxValue(1000000)
                                ->prefix('$')
                                ->live(onBlur: true)
                                ->required(fn (Get $get): bool => (bool) $get('is_new'))
                                ->validationMessages(['required' => 'Indique el costo unitario del ítem nuevo.']),
                            TextInput::make('profit_percentage')->disabled()->dehydrated()->suffix('%'),
                            Hidden::make('line_key'),
                            Hidden::make(ServiceOrderQuoteSync::ROW_KEY),
                            Hidden::make('is_new'),
                        ])
                        ->visible(fn (Get $get): bool => $quote !== null && ! $courtesy && $blockReason === null && $affects($get)),
                    Html::make(fn (Get $get): HtmlString => self::quoteTotalsHtml($order, $quote, self::rows($get('items')), self::rows($get('quote_lines'))))
                        ->visible(fn (Get $get): bool => $quote !== null && ! $courtesy && $blockReason === null && $affects($get)),
                ])
                ->afterValidation(function (Get $get, Set $set) use ($order): void {
                    $set('summary_html', self::summaryHtml($order, self::formData($get)));
                }),

            Step::make('Revisar y guardar')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->description('Motivo obligatorio')
                ->schema([
                    Hidden::make('summary_html'),
                    Html::make(fn (Get $get): HtmlString => new HtmlString((string) ($get('summary_html') ?: ''))),
                    Textarea::make('reason')
                        ->label('Motivo de la edición')
                        ->placeholder('Ej.: El récipe indicaba 2 cajas y faltaba un medicamento.')
                        ->helperText('Obligatorio. Queda en la bitácora del caso, en la traza de la orden y en la auditoría.')
                        ->required()
                        ->minLength(self::REASON_MIN)
                        ->maxLength(1000)
                        ->rows(3)
                        ->validationMessages([
                            'required' => 'Indique el motivo de la edición.',
                            'min' => 'Explique el motivo con al menos '.self::REASON_MIN.' caracteres.',
                        ]),
                    Html::make(new HtmlString('<p style="margin:0;font-size:13px;opacity:.75">Al guardar queda registrado en la bitácora del caso, en la traza de la orden (y de la cotización si cambió) y en la auditoría. Los PDF se regeneran.</p>')),
                ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $original
     * @return list<mixed>
     */
    private static function orderSchema(OperationServiceOrder $order, array $original): array
    {
        $supplierLocked = self::supplierLocked($order);
        $byDoctor = filled($order->doctor_nurse_id);
        $medicationFinalized = OperationServiceOrderDocuments::isMedicationOrder($order) && self::isFinalized($order);
        $was = fn (string $field, ?string $help, ?\Closure $display = null): \Closure => function (Get $get) use ($field, $help, $original, $display): ?string {
            $before = $original[$field] ?? null;
            $now = $get($field);

            if ((string) ($before ?? '') === (string) ($now ?? '')) {
                return $help;
            }

            $show = $display ?? fn (mixed $value): string => self::show($value);

            return 'Antes: '.$show($before);
        };
        $priorityName = fn (mixed $id): string => filled($id) ? (string) (TelemedicinePriority::query()->whereKey($id)->value('name') ?? '—') : '—';
        $dateTime = fn (mixed $value): string => filled($value) ? Carbon::parse((string) $value)->format('d/m/Y h:i A') : '—';

        return [
            Section::make('Proveedor y servicio')
                ->icon(Heroicon::OutlinedBuildingOffice2)
                ->schema([
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        Select::make('supplier_id')
                            ->label('Proveedor de la red')
                            ->options(fn (): array => Supplier::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->searchable()
                            ->preload()
                            ->native(false)
                            ->live()
                            ->disabled($supplierLocked)
                            ->helperText($supplierLocked
                                ? 'No se puede cambiar: la orden ya tiene una cuenta por pagar vigente a este proveedor. Anúlela primero en Cuentas por pagar.'
                                : $was('supplier_id', 'Déjelo vacío si el servicio lo presta un proveedor externo.', fn (mixed $id): string => self::supplierName($id)))
                            ->visible(! $byDoctor),
                        TextInput::make('supplier_external')
                            ->label('Proveedor externo')
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->disabled($supplierLocked)
                            ->helperText($was('supplier_external', null))
                            ->visible(! $byDoctor),
                        Select::make('service_type')
                            ->label('Tipo de servicio')
                            ->options(array_combine(self::SERVICE_TYPES, self::SERVICE_TYPES))
                            ->native(false)
                            ->live()
                            ->helperText($was('service_type', null))
                            ->required(),
                        Select::make('telemedicine_priority_id')
                            ->label('Prioridad')
                            ->options(fn (): array => TelemedicinePriority::query()->orderBy('id')->pluck('name', 'id')->all())
                            ->native(false)
                            ->live()
                            ->helperText($was('telemedicine_priority_id', null, $priorityName)),
                        DateTimePicker::make('appointment_at')
                            ->label('Fecha y hora de la cita')
                            ->native(false)
                            ->seconds(false)
                            ->live()
                            ->displayFormat('d/m/Y h:i A')
                            ->helperText($was('appointment_at', null, $dateTime)),
                        DatePicker::make('medication_delivered_on')
                            ->label('Fecha de entrega del medicamento')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->live()
                            ->minDate(fn (): string => OperationServiceOrderDocuments::medicationDeliveryMinDate($order)->toDateString())
                            ->maxDate(fn (): string => now()->toDateString())
                            ->required($medicationFinalized)
                            ->helperText($was('medication_delivered_on', 'Entre el '.OperationServiceOrderDocuments::medicationDeliveryMinDate($order)->format('d/m/Y').' (creación de la orden) y hoy.',
                                fn (mixed $value): string => filled($value) ? Carbon::parse((string) $value)->format('d/m/Y') : '—'))
                            ->visible($medicationFinalized),
                    ]),
                ]),
            Section::make('Descripción y observaciones')
                ->icon(Heroicon::OutlinedDocumentText)
                ->schema([
                    TextInput::make('description')
                        ->label('Descripción')
                        ->maxLength(255)
                        ->live(onBlur: true)
                        ->helperText($was('description', null)),
                    Textarea::make('observations')
                        ->label('Observaciones')
                        ->rows(3)
                        ->maxLength(5000)
                        ->live(onBlur: true)
                        ->helperText($was('observations', null)),
                ]),
        ];
    }

    /**
     * Filas del paso «Cotización» a partir de los ítems; conserva los costos que el analista ya escribió.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $current
     * @return list<array<string, mixed>>
     */
    public static function quoteLinesFor(OperationServiceOrder $order, ?OperationQuoteGenerator $quote, array $rows, array $current): array
    {
        $typed = collect($current)->filter(fn (mixed $line): bool => is_array($line) && filled($line['unit_price_usd'] ?? null));

        return array_map(function (array $line) use ($typed): array {
            $match = $typed->first(fn (array $old): bool => ($line['line_key'] !== null && ($old['line_key'] ?? null) === $line['line_key'])
                || ($line[ServiceOrderQuoteSync::ROW_KEY] !== null && ($old[ServiceOrderQuoteSync::ROW_KEY] ?? null) === $line[ServiceOrderQuoteSync::ROW_KEY]));

            return [
                'label' => $line['label'],
                'quantity' => $line['quantity'],
                'unit_price_usd' => is_array($match) ? $match['unit_price_usd'] : $line['unit_price_usd'],
                'profit_percentage' => $line['profit_percentage'],
                'line_key' => $line['line_key'],
                ServiceOrderQuoteSync::ROW_KEY => $line[ServiceOrderQuoteSync::ROW_KEY],
                'is_new' => $line['is_new'],
            ];
        }, ServiceOrderQuoteSync::plan($order, $quote, $rows)['lines']);
    }

    /**
     * Ítems del formulario de vuelta a como estaban en lo que cambia el monto: sin ítems nuevos, con las
     * cantidades originales y con los ítems quitados de nuevo en la lista.
     *
     * @param  list<array<string, mixed>>  $originalRows
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    public static function undoAmountChanges(array $originalRows, array $rows): array
    {
        $originals = collect($originalRows)->keyBy(fn (array $row): int => (int) $row['id']);
        $kept = [];

        foreach ($rows as $row) {
            $id = filled($row['id'] ?? null) ? (int) $row['id'] : null;

            if ($id === null || ! $originals->has($id)) {
                continue;
            }

            $kept[$id] = [...$row, 'quantity' => $originals->get($id)['quantity']];
        }

        foreach ($originals as $id => $row) {
            $kept[$id] ??= $row;
        }

        ksort($kept);

        $result = [];

        foreach (array_values($kept) as $row) {
            $result['item-'.$row['id']] = $row;
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(mixed $state): array
    {
        return is_array($state) ? array_values(array_filter($state, 'is_array')) : [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function formData(Get $get): array
    {
        $data = [];

        foreach (['version', 'supplier_id', 'supplier_external', 'description', 'observations', 'service_type', 'telemedicine_priority_id', 'appointment_at', 'medication_delivered_on'] as $field) {
            $data[$field] = $get($field);
        }

        $data['items'] = self::rows($get('items'));
        $data['quote_lines'] = self::rows($get('quote_lines'));

        return $data;
    }

    private static function quoteHeader(?OperationQuoteGenerator $quote): HtmlString
    {
        if (! $quote instanceof OperationQuoteGenerator) {
            return new HtmlString('');
        }

        $rate = ServiceOrderQuoteSync::rate($quote);

        return new HtmlString('<div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;font-size:13px">'
            .'<span style="'.self::CHIP.'">Cotización '.e(ServiceOrderFlowTrace::quoteLabel($quote)).' · '.e((string) $quote->status).'</span>'
            .'<span style="'.self::CHIP.'">Tasa BCV de la cotización: Bs. '.e(ServiceOrderQuoteSync::money($rate)).'</span>'
            .'<span style="opacity:.75">Escriba el costo unitario; la venta y los bolívares se calculan solos con la ganancia de la cotización.</span>'
            .'</div>');
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $lines
     */
    private static function quoteTotalsHtml(OperationServiceOrder $order, ?OperationQuoteGenerator $quote, array $rows, array $lines): HtmlString
    {
        if (! $quote instanceof OperationQuoteGenerator) {
            return new HtmlString('');
        }

        $preview = ServiceOrderQuoteSync::preview($order, $quote, $rows, $lines);
        $money = fn (?float $value): string => ServiceOrderQuoteSync::money($value);
        $row = fn (string $label, ?float $before, ?float $after, string $prefix): string => '<div style="display:flex;justify-content:space-between;gap:12px;padding:6px 0">'
            .'<span style="opacity:.75">'.$label.'</span>'
            .'<span style="font-variant-numeric:tabular-nums"><s style="opacity:.6">'.$prefix.$money($before).'</s> → <strong>'.$prefix.$money($after).'</strong></span></div>';
        $diff = $preview['after']['total'] !== null && $preview['before']['total'] !== null ? round($preview['after']['total'] - $preview['before']['total'], 2) : null;
        $missing = $preview['missing'] !== []
            ? '<p style="margin:8px 0 0;font-size:13px;color:#d97706;font-weight:600">Falta el costo de: '.e(implode(', ', $preview['missing'])).'</p>'
            : '';

        return new HtmlString('<div style="'.self::BOX.'">'
            .'<strong style="font-size:14px">Totales de la cotización</strong>'
            .$row('Costo USD', $preview['before']['cost'], $preview['after']['cost'], '$')
            .$row('Total USD', $preview['before']['total'], $preview['after']['total'], '$')
            .$row('Total Bs.', $preview['before']['ves'], $preview['after']['ves'], 'Bs. ')
            .($diff !== null ? '<div style="display:flex;justify-content:space-between;margin-top:6px;padding:8px 12px;border-radius:12px;background:rgba(217,119,6,.12);color:#d97706;font-weight:700"><span>Diferencia</span><span>'.($diff >= 0 ? '+ $' : '− $').$money(abs($diff)).'</span></div>' : '')
            .$missing
            .'<p style="margin:8px 0 0;font-size:12px;opacity:.75">La cotización sigue '.e((string) $quote->status).'. La cuenta por cobrar sin cobros pasa al nuevo total y el PDF se regenera.</p>'
            .'</div>');
    }

    /**
     * Resumen del paso «Revisar y guardar»: los mismos cambios que se guardarían, agrupados.
     *
     * @param  array<string, mixed>  $data
     */
    private static function summaryHtml(OperationServiceOrder $order, array $data): string
    {
        $preview = self::preview($order, $data);

        if ($preview['error'] !== null) {
            return '<div style="'.self::BOX.'border-color:rgba(220,38,38,.45);color:#dc2626"><strong>No se podrá guardar así:</strong> '.e($preview['error']).'</div>';
        }

        if ($preview['changes'] === []) {
            return '<div style="'.self::BOX.'">No hay cambios respecto a la orden actual. Si cierra, no se registra nada.</div>';
        }

        $groups = ['Orden' => [], 'Ítems' => [], 'Cotización' => []];

        foreach ($preview['changes'] as $change) {
            $group = str_starts_with($change, 'Ítem') ? 'Ítems' : (str_starts_with($change, 'Cotización') ? 'Cotización' : 'Orden');
            $groups[$group][] = $change;
        }

        $html = '<div style="display:flex;flex-direction:column;gap:10px">';

        foreach ($groups as $title => $lines) {
            if ($lines === []) {
                continue;
            }

            $html .= '<div style="'.self::BOX.'"><strong style="font-size:14px">'.e($title).' · '.count($lines).' '.(count($lines) === 1 ? 'cambio' : 'cambios').'</strong>'
                .'<ul style="margin:6px 0 0;padding-left:18px;font-size:13px;line-height:1.6">'
                .implode('', array_map(fn (string $line): string => '<li>'.e($line).'</li>', $lines))
                .'</ul></div>';
        }

        return $html.'</div>';
    }

    private const BOX = 'border:1px solid rgba(127,127,127,.25);border-radius:14px;padding:12px 16px;';

    private const CHIP = 'display:inline-flex;align-items:center;height:26px;padding:0 10px;border-radius:999px;background:rgba(127,127,127,.12);font-weight:600;';

    /**
     * Aplica la corrección (orden, ítems y, si cambia el monto, la cotización). Devuelve la lista de cambios
     * (vacía si no cambió nada).
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     *
     * @throws OperationServiceOrderFinalizationException
     */
    public static function apply(OperationServiceOrder $order, array $data, User $user): array
    {
        $reason = trim((string) ($data['reason'] ?? ''));

        if (mb_strlen($reason) < self::REASON_MIN) {
            throw new OperationServiceOrderFinalizationException('Indique el motivo de la edición (al menos '.self::REASON_MIN.' caracteres).');
        }

        $userName = filled($user->name) ? (string) $user->name : 'SISTEMA';
        $result = DB::transaction(fn (): array => self::run($order, $data, $reason, $userName, persist: true));

        if ($result['changes'] === []) {
            return [];
        }

        if ($result['quote'] instanceof OperationQuoteGenerator) {
            ServiceOrderQuoteSync::refreshPdf($result['order'], $result['quote']);
        }

        SecurityAudit::log(self::AUDIT_EDITED, self::AUDIT_ROUTE, [
            'operation_service_order_id' => $order->getKey(),
            'order_number' => $result['order']->order_number,
            'operation_quote_generator_id' => $result['quote']?->getKey(),
            'reason' => $reason,
            'changes' => $result['changes'],
        ], $user);

        return $result['changes'];
    }

    /**
     * Los cambios que se guardarían, sin guardar nada (todo se revierte). Para el resumen antes de guardar.
     *
     * @param  array<string, mixed>  $data
     * @return array{changes: list<string>, error: string|null}
     */
    public static function preview(OperationServiceOrder $order, array $data): array
    {
        DB::beginTransaction();

        try {
            $result = self::run($order, $data, 'Vista previa', 'Vista previa', persist: false);

            return ['changes' => $result['changes'], 'error' => null];
        } catch (OperationServiceOrderFinalizationException $exception) {
            return ['changes' => [], 'error' => $exception->getMessage()];
        } catch (Throwable $exception) {
            report($exception);

            return ['changes' => [], 'error' => 'No se pudo calcular el resumen. Revise los datos e intente de nuevo.'];
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{changes: list<string>, order: OperationServiceOrder, quote: OperationQuoteGenerator|null}
     */
    private static function run(OperationServiceOrder $order, array $data, string $reason, string $userName, bool $persist): array
    {
        /** @var OperationServiceOrder $locked */
        $locked = OperationServiceOrder::query()->with('operationServiceOrderItems')->lockForUpdate()->findOrFail($order->getKey());

        if (! self::canEdit($locked)) {
            throw new OperationServiceOrderFinalizationException('La orden está anulada y no se puede editar.');
        }

        if (filled($data['version'] ?? null) && (string) $data['version'] !== self::version($locked)) {
            throw new OperationServiceOrderFinalizationException('Otra persona modificó esta orden o su cotización mientras usted la editaba. Cierre el formulario y vuelva a abrirlo para ver los datos actuales.');
        }

        $rows = self::rows($data['items'] ?? null);
        $quote = ServiceOrderQuoteSync::quoteFor($locked);
        $quote = $quote instanceof OperationQuoteGenerator ? OperationQuoteGenerator::query()->lockForUpdate()->find($quote->getKey()) : null;
        $plan = ServiceOrderQuoteSync::plan($locked, $quote, $rows);

        if ($plan['affects'] && $quote instanceof OperationQuoteGenerator && ($blocked = ServiceOrderQuoteSync::blockReason($quote)) !== null) {
            throw new OperationServiceOrderFinalizationException('La cotización '.ServiceOrderFlowTrace::quoteLabel($quote).' no se puede cambiar: '.$blocked
                .' Deshaga en «Ítems» los cambios que modifican el monto ('.implode('; ', $plan['reasons']).').');
        }

        $original = clone $locked;
        $original->setRelation('operationServiceOrderItems', $locked->operationServiceOrderItems->map(fn (OperationServiceOrderItem $item): OperationServiceOrderItem => clone $item));
        // Qué línea de la cotización es cada ítem y su indicación, antes de editar (un nombre cambiado ya no empareja).
        $lineMap = $quote instanceof OperationQuoteGenerator ? ServiceOrderQuoteSync::lineMap($original, $quote) : [];
        $previousInstructions = $locked->operationServiceOrderItems
            ->mapWithKeys(fn (OperationServiceOrderItem $item): array => [(int) $item->getKey() => $item->dosage_instruction])->all();

        $changes = [];
        $traceChanges = [];
        self::applyOrderFields($locked, $data, $changes, $traceChanges);
        $items = self::applyItems($locked, $rows, $userName, $changes, $traceChanges);
        $quoteChanged = false;

        if ($plan['affects'] && $quote instanceof OperationQuoteGenerator) {
            $changes = [...$changes, ...ServiceOrderQuoteSync::apply($original, $quote, $rows, self::rows($data['quote_lines'] ?? null), $items['created'], $userName)];
            $traceChanges['cotizacion'] = ['antes' => null, 'despues' => $quote->only(['id', 'subtotal', 'total', 'costo_bolivares'])];
            $quoteChanged = true;
        }

        // Nombres e indicaciones de los ítems: la cotización dice lo mismo que la orden (sin tocar precios).
        if ($quote instanceof OperationQuoteGenerator) {
            $descriptionChanges = ServiceOrderQuoteSync::syncDescriptions($locked, $quote, $lineMap, $previousInstructions);

            if ($descriptionChanges !== []) {
                $changes = [...$changes, ...$descriptionChanges];
                $traceChanges['cotizacion_items'] = ['antes' => null, 'despues' => $descriptionChanges];
                $quoteChanged = true;
            }
        }

        // El proveedor de la orden manda: su cotización pasa al mismo (sin tocar precios).
        if ($quote instanceof OperationQuoteGenerator) {
            $providerBefore = ['supplier_id' => $quote->supplier_id, 'supplier_external' => $quote->supplier_external];
            $providerChange = ServiceOrderQuoteSync::syncProvider($locked, $quote);

            if ($providerChange !== null) {
                $changes[] = $providerChange;
                $traceChanges['cotizacion_proveedor'] = ['antes' => $providerBefore, 'despues' => $quote->only(['supplier_id', 'supplier_external'])];
                $quoteChanged = true;
            }
        }

        if ($changes === []) {
            return ['changes' => [], 'order' => $locked, 'quote' => null];
        }

        if ($items['changed']) {
            $locked->load('operationServiceOrderItems');
            $locked->total_items = $locked->operationServiceOrderItems->count();
            $locked->total_items_unit = mb_strtoupper((string) $locked->service_type) === 'MEDICAMENTOS'
                ? (int) $locked->operationServiceOrderItems->sum(fn (OperationServiceOrderItem $item): int => max(1, (int) $item->quantity))
                : $locked->operationServiceOrderItems->count();
        }

        $locked->updated_by = $userName;
        $locked->save();

        if ($persist) {
            self::writeBitacora($locked, self::bitacora($locked, $changes, $reason, $userName), $userName);

            ServiceOrderFlowTrace::record(
                ServiceOrderFlowTrace::ORDER_EDITED,
                sprintf('Se editó la orden %s: %s.', ServiceOrderFlowTrace::orderLabel($locked), implode('; ', $changes)),
                ['order' => $locked, 'quote' => $quoteChanged ? $quote : null],
                $reason,
                $traceChanges,
            );
        }

        return ['changes' => $changes, 'order' => $locked, 'quote' => $quoteChanged ? $quote : null];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $changes
     * @param  array<string, array{antes: mixed, despues: mixed}>  $traceChanges
     */
    private static function applyOrderFields(OperationServiceOrder $order, array $data, array &$changes, array &$traceChanges): void
    {
        $byDoctor = filled($order->doctor_nurse_id);

        if (! $byDoctor && ! self::supplierLocked($order)) {
            $supplierId = filled($data['supplier_id'] ?? null) ? (int) $data['supplier_id'] : null;

            if ($supplierId !== null && ! Supplier::query()->whereKey($supplierId)->exists()) {
                throw new OperationServiceOrderFinalizationException('El proveedor seleccionado no existe.');
            }

            $external = self::text($data['supplier_external'] ?? null, 255);

            if ($supplierId === null && $external === null && (filled($order->supplier_id) || filled($order->supplier_external))) {
                throw new OperationServiceOrderFinalizationException('Indique un proveedor de la red o un proveedor externo.');
            }

            self::set($order, 'supplier_id', $supplierId, 'Proveedor', $changes, $traceChanges, fn (mixed $id): string => self::supplierName($id));
            self::set($order, 'supplier_external', $external, 'Proveedor externo', $changes, $traceChanges);
        }

        $serviceType = mb_strtoupper(trim((string) ($data['service_type'] ?? $order->service_type)));

        if (! in_array($serviceType, self::SERVICE_TYPES, true)) {
            throw new OperationServiceOrderFinalizationException('El tipo de servicio no es válido.');
        }

        $priority = filled($data['telemedicine_priority_id'] ?? null) ? (int) $data['telemedicine_priority_id'] : null;

        if ($priority !== null && ! TelemedicinePriority::query()->whereKey($priority)->exists()) {
            throw new OperationServiceOrderFinalizationException('La prioridad seleccionada no existe.');
        }

        $appointment = filled($data['appointment_at'] ?? null) ? Carbon::parse((string) $data['appointment_at'])->startOfMinute() : null;

        self::set($order, 'service_type', $serviceType, 'Tipo de servicio', $changes, $traceChanges);
        self::set($order, 'telemedicine_priority_id', $priority, 'Prioridad', $changes, $traceChanges,
            fn (mixed $id): string => filled($id) ? (string) (TelemedicinePriority::query()->whereKey($id)->value('name') ?? '#'.$id) : '—');
        self::set($order, 'description', self::text($data['description'] ?? null, 255), 'Descripción', $changes, $traceChanges);
        self::set($order, 'observations', self::text($data['observations'] ?? null, 5000), 'Observaciones', $changes, $traceChanges);

        $currentAppointment = $order->appointment_at?->copy()->startOfMinute();

        if (($currentAppointment?->toDateTimeString()) !== ($appointment?->toDateTimeString())) {
            $changes[] = 'Cita: '.($currentAppointment?->format('d/m/Y h:i A') ?? '—').' → '.($appointment?->format('d/m/Y h:i A') ?? '—');
            $traceChanges['appointment_at'] = ['antes' => $currentAppointment?->toDateTimeString(), 'despues' => $appointment?->toDateTimeString()];
            $order->appointment_at = $appointment;
        }

        if (OperationServiceOrderDocuments::isMedicationOrder($order) && self::isFinalized($order) && filled($data['medication_delivered_on'] ?? null)) {
            $deliveredOn = OperationServiceOrderDocuments::resolveMedicationDeliveryDate(
                $order,
                Carbon::parse((string) $data['medication_delivered_on']),
                OperationServiceOrderDocuments::ORIGIN_ORDER_VIEW,
            );
            $current = $order->medication_delivered_on?->toDateString();

            if ($current !== $deliveredOn->toDateString()) {
                $changes[] = 'Fecha de entrega del medicamento: '.($order->medication_delivered_on?->format('d/m/Y') ?? '—').' → '.$deliveredOn->format('d/m/Y');
                $traceChanges['medication_delivered_on'] = ['antes' => $current, 'despues' => $deliveredOn->toDateString()];
                $order->medication_delivered_on = $deliveredOn;
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $changes
     * @param  array<string, array{antes: mixed, despues: mixed}>  $traceChanges
     * @return array{changed: bool, created: array<string, int>}
     */
    private static function applyItems(OperationServiceOrder $order, array $rows, string $userName, array &$changes, array &$traceChanges): array
    {
        if ($rows === []) {
            throw new OperationServiceOrderFinalizationException('La orden debe tener al menos un ítem.');
        }

        if (count($rows) > self::MAX_ITEMS) {
            throw new OperationServiceOrderFinalizationException('La orden no puede tener más de '.self::MAX_ITEMS.' ítems.');
        }

        $existing = $order->operationServiceOrderItems->keyBy(fn (OperationServiceOrderItem $item): int => (int) $item->getKey());
        $kept = [];
        $created = [];
        $changed = false;
        $before = count($changes);

        foreach (array_values($rows) as $row) {
            $name = self::text($row['item_name'] ?? null, 255);
            $quantity = (int) ($row['quantity'] ?? 0);

            if ($name === null || $quantity < 1) {
                throw new OperationServiceOrderFinalizationException('Cada ítem necesita nombre y una cantidad mayor que cero.');
            }

            $values = [
                'item_name' => $name,
                'quantity' => $quantity,
                'item_unit' => self::text($row['item_unit'] ?? null, 250),
                'category' => self::text($row['category'] ?? null, 255) ?? (string) $order->service_type,
                'dosage_instruction' => self::text($row['dosage_instruction'] ?? null, 2000),
            ];
            $id = filled($row['id'] ?? null) ? (int) $row['id'] : null;

            if ($id !== null && ! $existing->has($id)) {
                throw new OperationServiceOrderFinalizationException('Uno de los ítems ya no pertenece a esta orden. Vuelva a abrir el formulario.');
            }

            if ($id === null) {
                $newItem = $order->operationServiceOrderItems()->create([...$values, 'created_by' => $userName, 'updated_by' => $userName]);
                $created[(string) ($row[ServiceOrderQuoteSync::ROW_KEY] ?? '')] = (int) $newItem->getKey();
                $changes[] = 'Ítem agregado: '.self::itemText($values);
                $changed = true;

                continue;
            }

            /** @var OperationServiceOrderItem $item */
            $item = $existing->get($id);
            $kept[] = $id;

            if (self::itemLocked($order, $item) && (int) $item->quantity !== $quantity) {
                throw new OperationServiceOrderFinalizationException('La cantidad de «'.$item->item_name.'» ya se descontó del inventario al finalizar y no se puede cambiar.');
            }

            $diff = [];

            foreach ($values as $field => $value) {
                $old = $field === 'quantity' ? (int) $item->{$field} : self::text($item->{$field}, 5000);

                if ($old !== $value) {
                    $diff[] = self::itemFieldLabel($field).': '.self::show($old).' → '.self::show($value);
                    $item->{$field} = $value;
                }
            }

            if ($diff !== []) {
                $item->updated_by = $userName;
                $item->save();
                $changes[] = 'Ítem «'.$name.'»: '.implode(', ', $diff);
                $changed = true;
            }
        }

        foreach ($existing as $id => $item) {
            if (in_array($id, $kept, true)) {
                continue;
            }

            if (self::itemLocked($order, $item)) {
                throw new OperationServiceOrderFinalizationException('«'.$item->item_name.'» ya se descontó del inventario al finalizar y no se puede quitar.');
            }

            $changes[] = 'Ítem quitado: '.self::itemText($item->only(['item_name', 'quantity', 'item_unit']));
            $item->delete();
            $changed = true;
        }

        if ($changed) {
            $traceChanges['items'] = ['antes' => null, 'despues' => array_slice($changes, $before)];
        }

        return ['changed' => $changed, 'created' => $created];
    }

    /**
     * @param  list<string>  $changes
     * @param  array<string, array{antes: mixed, despues: mixed}>  $traceChanges
     */
    private static function set(OperationServiceOrder $order, string $field, mixed $value, string $label, array &$changes, array &$traceChanges, ?\Closure $display = null): void
    {
        $old = $order->getAttribute($field);
        $normalizedOld = is_string($old) ? (trim($old) === '' ? null : trim($old)) : $old;

        if ((string) ($normalizedOld ?? '') === (string) ($value ?? '')) {
            return;
        }

        $show = $display ?? fn (mixed $v): string => self::show($v);
        $changes[] = $label.': '.$show($normalizedOld).' → '.$show($value);
        $traceChanges[$field] = ['antes' => $normalizedOld, 'despues' => $value];
        $order->setAttribute($field, $value);
    }

    /**
     * @param  list<string>  $changes
     */
    public static function bitacora(OperationServiceOrder $order, array $changes, string $reason, string $userName): string
    {
        return self::BITACORA_PREFIX
            ."\n".'Orden: '.OperationServiceOrderDocuments::orderLabel($order)
            ."\n".'Editada por: '.$userName.' el '.now()->format('d/m/Y h:i A')
            ."\n".'Motivo: '.$reason
            ."\n".'Cambios:'
            ."\n".implode("\n", array_map(static fn (string $line): string => '- '.$line, $changes));
    }

    private static function writeBitacora(OperationServiceOrder $order, string $bitacora, string $userName): void
    {
        $coordination = $order->operationCoordinationService()->lockForUpdate()->first();

        if (! $coordination instanceof OperationCoordinationService) {
            return;
        }

        $previous = trim((string) ($coordination->observations ?? ''));
        $coordination->observations = $previous !== '' ? $previous."\n\n".$bitacora : $bitacora;
        $coordination->updated_by = $userName;
        $coordination->save();

        if (filled($coordination->telemedicine_case_id)) {
            ObservationCase::query()->create([
                'telemedicine_case_id' => $coordination->telemedicine_case_id,
                'description' => $bitacora,
                'created_by' => (string) (auth()->id() ?? $userName),
            ]);
        }
    }

    private static function version(OperationServiceOrder $order): string
    {
        $itemsStamp = $order->operationServiceOrderItems()->max('updated_at');

        $quote = ServiceOrderQuoteSync::quoteFor($order);

        return sha1((string) $order->updated_at?->toDateTimeString().'|'.(string) $itemsStamp.'|'.$order->operationServiceOrderItems()->count()
            .'|'.($quote?->getKey() ?? 0).'|'.(string) $quote?->updated_at?->toDateTimeString());
    }

    private static function isFinalized(OperationServiceOrder $order): bool
    {
        return mb_strtoupper(trim((string) $order->status)) === self::FINALIZED;
    }

    /**
     * ¿Algún ítem existente cambió de nombre o de indicación en el formulario?
     *
     * @param  list<array<string, mixed>>  $originalRows
     * @param  list<array<string, mixed>>  $rows
     */
    private static function descriptionsEdited(array $originalRows, array $rows): bool
    {
        $before = collect($originalRows)->keyBy(fn (array $row): int => (int) ($row['id'] ?? 0));

        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);

            if ($id > 0 && $before->has($id)
                && (trim((string) ($row['item_name'] ?? '')) !== trim((string) ($before[$id]['item_name'] ?? ''))
                    || trim((string) ($row['dosage_instruction'] ?? '')) !== trim((string) ($before[$id]['dosage_instruction'] ?? '')))) {
                return true;
            }
        }

        return false;
    }

    private static function providerLabel(mixed $supplierId, mixed $external): string
    {
        if (filled($supplierId)) {
            return self::supplierName($supplierId);
        }

        return filled($external) ? trim((string) $external).' (externo)' : 'sin proveedor';
    }

    private static function supplierName(mixed $id): string
    {
        return filled($id) ? ServiceOrderFlowTrace::supplierName($id) : '—';
    }

    private static function text(mixed $value, int $max): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    private static function show(mixed $value): string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? '—' : (mb_strlen($text) > 120 ? mb_substr($text, 0, 117).'…' : $text);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function itemText(array $values): string
    {
        return trim(($values['item_name'] ?? '').' × '.($values['quantity'] ?? '').' '.($values['item_unit'] ?? ''));
    }

    private static function itemFieldLabel(string $field): string
    {
        return match ($field) {
            'item_name' => 'nombre',
            'quantity' => 'cantidad',
            'item_unit' => 'unidad',
            'category' => 'categoría',
            'dosage_instruction' => 'indicación',
            default => $field,
        };
    }
}
