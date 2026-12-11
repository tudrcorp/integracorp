<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\ObservationCase;
use App\Models\OperationAccountsPayable;
use App\Models\OperationCoordinationService;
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
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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
            ])->values()->all(),
            'reason' => null,
        ];
    }

    /**
     * @return list<mixed>
     */
    public static function formSchema(OperationServiceOrder $order): array
    {
        $supplierLocked = self::supplierLocked($order);
        $byDoctor = filled($order->doctor_nurse_id);
        $medicationFinalized = OperationServiceOrderDocuments::isMedicationOrder($order) && self::isFinalized($order);

        return [
            Hidden::make('version'),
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
                            ->disabled($supplierLocked)
                            ->helperText($supplierLocked
                                ? 'No se puede cambiar: la orden ya tiene una cuenta por pagar vigente a este proveedor. Anúlela primero en Cuentas por pagar.'
                                : 'Déjelo vacío si el servicio lo presta un proveedor externo.')
                            ->visible(! $byDoctor),
                        TextInput::make('supplier_external')
                            ->label('Proveedor externo')
                            ->maxLength(255)
                            ->disabled($supplierLocked)
                            ->visible(! $byDoctor),
                        Select::make('service_type')
                            ->label('Tipo de servicio')
                            ->options(array_combine(self::SERVICE_TYPES, self::SERVICE_TYPES))
                            ->native(false)
                            ->required(),
                        Select::make('telemedicine_priority_id')
                            ->label('Prioridad')
                            ->options(fn (): array => TelemedicinePriority::query()->orderBy('id')->pluck('name', 'id')->all())
                            ->native(false),
                        DateTimePicker::make('appointment_at')
                            ->label('Fecha y hora de la cita')
                            ->native(false)
                            ->seconds(false)
                            ->displayFormat('d/m/Y h:i A'),
                        DatePicker::make('medication_delivered_on')
                            ->label('Fecha de entrega del medicamento')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->minDate(fn (): string => OperationServiceOrderDocuments::medicationDeliveryMinDate($order)->toDateString())
                            ->maxDate(fn (): string => now()->toDateString())
                            ->required($medicationFinalized)
                            ->helperText('No puede ser futura ni anterior al '.OperationServiceOrderDocuments::medicationDeliveryMinDate($order)->format('d/m/Y').'.')
                            ->visible($medicationFinalized),
                    ]),
                    TextInput::make('description')
                        ->label('Descripción')
                        ->maxLength(255),
                    Textarea::make('observations')
                        ->label('Observaciones')
                        ->rows(3)
                        ->maxLength(5000),
                ]),
            Section::make('Ítems de la orden')
                ->icon(Heroicon::OutlinedListBullet)
                ->description('Corrija nombre, cantidad, unidad o indicación. Puede agregar o quitar ítems. Los montos no se editan aquí.')
                ->schema([
                    Repeater::make('items')
                        ->hiddenLabel()
                        ->schema([
                            Hidden::make('id'),
                            Grid::make(['default' => 1, 'md' => 6])->schema([
                                TextInput::make('item_name')->label('Ítem')->required()->maxLength(255)->columnSpan(['md' => 3]),
                                TextInput::make('quantity')->label('Cantidad')->integer()->minValue(1)->maxValue(100000)->required()->columnSpan(['md' => 1]),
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
                        ->itemLabel(fn (array $state): ?string => filled($state['item_name'] ?? null) ? (string) $state['item_name'] : 'Nuevo ítem'),
                ]),
            Textarea::make('reason')
                ->label('Motivo de la edición')
                ->placeholder('Ej.: El proveedor correcto es Farmacia X; se cargó otro por error.')
                ->helperText('Obligatorio. Queda en la bitácora del caso y en la traza de la orden.')
                ->required()
                ->minLength(self::REASON_MIN)
                ->maxLength(1000)
                ->rows(3)
                ->validationMessages([
                    'required' => 'Indique el motivo de la edición.',
                    'min' => 'Explique el motivo con al menos '.self::REASON_MIN.' caracteres.',
                ]),
        ];
    }

    /**
     * Aplica la corrección. Devuelve la lista de cambios (vacía si no cambió nada).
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

        $result = DB::transaction(function () use ($order, $data, $reason, $userName): array {
            /** @var OperationServiceOrder $locked */
            $locked = OperationServiceOrder::query()->with('operationServiceOrderItems')->lockForUpdate()->findOrFail($order->getKey());

            if (! self::canEdit($locked)) {
                throw new OperationServiceOrderFinalizationException('La orden está anulada y no se puede editar.');
            }

            if (filled($data['version'] ?? null) && (string) $data['version'] !== self::version($locked)) {
                throw new OperationServiceOrderFinalizationException('Otra persona modificó esta orden mientras usted la editaba. Cierre el formulario y vuelva a abrirlo para ver los datos actuales.');
            }

            $changes = [];
            $traceChanges = [];
            self::applyOrderFields($locked, $data, $changes, $traceChanges);
            $itemsChanged = self::applyItems($locked, is_array($data['items'] ?? null) ? $data['items'] : [], $userName, $changes, $traceChanges);

            if ($changes === []) {
                return ['changes' => [], 'order' => $locked];
            }

            if ($itemsChanged) {
                $locked->load('operationServiceOrderItems');
                $locked->total_items = $locked->operationServiceOrderItems->count();
                $locked->total_items_unit = mb_strtoupper((string) $locked->service_type) === 'MEDICAMENTOS'
                    ? (int) $locked->operationServiceOrderItems->sum(fn (OperationServiceOrderItem $item): int => max(1, (int) $item->quantity))
                    : $locked->operationServiceOrderItems->count();
            }

            $locked->updated_by = $userName;
            $locked->save();

            $bitacora = self::bitacora($locked, $changes, $reason, $userName);
            self::writeBitacora($locked, $bitacora, $userName);

            ServiceOrderFlowTrace::record(
                ServiceOrderFlowTrace::ORDER_EDITED,
                sprintf('Se editó la orden %s: %s.', ServiceOrderFlowTrace::orderLabel($locked), implode('; ', $changes)),
                ['order' => $locked],
                $reason,
                $traceChanges,
            );

            return ['changes' => $changes, 'order' => $locked];
        });

        if ($result['changes'] !== []) {
            SecurityAudit::log(self::AUDIT_EDITED, self::AUDIT_ROUTE, [
                'operation_service_order_id' => $order->getKey(),
                'order_number' => $result['order']->order_number,
                'reason' => $reason,
                'changes' => $result['changes'],
            ], $user);
        }

        return $result['changes'];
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
     */
    private static function applyItems(OperationServiceOrder $order, array $rows, string $userName, array &$changes, array &$traceChanges): bool
    {
        if ($rows === []) {
            throw new OperationServiceOrderFinalizationException('La orden debe tener al menos un ítem.');
        }

        if (count($rows) > self::MAX_ITEMS) {
            throw new OperationServiceOrderFinalizationException('La orden no puede tener más de '.self::MAX_ITEMS.' ítems.');
        }

        $existing = $order->operationServiceOrderItems->keyBy(fn (OperationServiceOrderItem $item): int => (int) $item->getKey());
        $kept = [];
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
                $order->operationServiceOrderItems()->create([...$values, 'created_by' => $userName, 'updated_by' => $userName]);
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

        return $changed;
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

        return sha1((string) $order->updated_at?->toDateTimeString().'|'.(string) $itemsStamp.'|'.$order->operationServiceOrderItems()->count());
    }

    private static function isFinalized(OperationServiceOrder $order): bool
    {
        return mb_strtoupper(trim((string) $order->status)) === self::FINALIZED;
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
