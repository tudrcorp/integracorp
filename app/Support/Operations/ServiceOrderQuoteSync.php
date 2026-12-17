<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\OperationAccountsReceivable;
use App\Models\OperationCoordinationService;
use App\Models\OperationQuoteGenerator;
use App\Models\OperationServiceOrder;
use App\Models\OperationServiceOrderItem;
use App\Services\OperationQuoteGeneratorPdfService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cotización asociada a una orden de servicio mientras el analista corrige sus ítems.
 *
 * Agregar o quitar un ítem, o cambiar la cantidad de un medicamento, cambia el monto de la cotización: el
 * editor de la orden la ajusta en el mismo proceso. Las líneas se ligan a los ítems de la orden por la clave
 * clínica (medication:{id}) o, si no la hay, por el nombre. Los precios y totales se calculan con
 * {@see QuoteLinePricing}, igual que al cotizar. Una cotización con factura emitida o con un cobro registrado
 * no cambia de monto: esos cambios quedan bloqueados.
 */
final class ServiceOrderQuoteSync
{
    /** Clave del formulario para un ítem nuevo (enlaza el ítem con su precio en el paso de cotización). */
    public const ROW_KEY = 'row_key';

    private const SERVICE_KIND = [
        'MEDICAMENTOS' => 'medication',
        'LABORATORIOS' => 'lab',
        'IMAGENOLOGIA' => 'study',
        'ESPECIALISTA' => 'specialty',
    ];

    private const CATEGORY_LABEL = [
        'medication' => 'Medicamento',
        'lab' => 'Laboratorio',
        'study' => 'Estudio',
        'specialty' => 'Especialista',
    ];

    public static function quoteFor(OperationServiceOrder $order): ?OperationQuoteGenerator
    {
        $quote = OperationQuoteGenerator::query()
            ->where('operation_service_order_id', $order->getKey())
            ->whereNull('annulled_at')
            ->latest('id')
            ->first();

        return $quote instanceof OperationQuoteGenerator ? $quote : null;
    }

    /**
     * Motivo por el que el monto de la cotización no se puede cambiar, o null si se puede.
     */
    public static function blockReason(OperationQuoteGenerator $quote): ?string
    {
        if (filled($quote->operation_medication_invoice_id)) {
            return 'Ya tiene una factura emitida al paciente. Cambiarle el monto descuadraría la factura.';
        }

        $charged = OperationAccountsReceivable::query()
            ->where(fn ($query) => $query->where('operation_quote_generator_id', $quote->getKey())
                ->orWhere(fn ($inner) => $inner->whereNull('operation_quote_generator_id')
                    ->where('operation_coordination_service_id', $quote->operation_coordination_service_id)))
            ->whereIn('status', [OperationAccountsReceivable::STATUS_PAID, OperationAccountsReceivable::STATUS_PENDING_PAYMENT])
            ->latest('id')
            ->first();

        if ($charged instanceof OperationAccountsReceivable) {
            return 'Ya tiene un cobro registrado (cuenta por cobrar #'.$charged->getKey().', '
                .($charged->status === OperationAccountsReceivable::STATUS_PAID ? 'pagada' : 'pendiente de pago')
                .'). Cambiarle el total descuadraría a Administración.';
        }

        return null;
    }

    /**
     * Qué cambia en la cotización con los ítems del formulario. Sirve para avisar en el paso de ítems, armar el
     * paso de cotización y validar al guardar.
     *
     * @param  list<array<string, mixed>>  $rows  Ítems del formulario (id null = nuevo).
     * @return array{affects: bool, lines: list<array<string, mixed>>, reasons: list<string>}
     */
    public static function plan(OperationServiceOrder $order, ?OperationQuoteGenerator $quote, array $rows): array
    {
        if (! $quote instanceof OperationQuoteGenerator) {
            return ['affects' => false, 'lines' => [], 'reasons' => []];
        }

        $order->loadMissing('operationServiceOrderItems');
        $existingItems = $order->operationServiceOrderItems->keyBy(fn (OperationServiceOrderItem $item): int => (int) $item->getKey());
        $quoteLines = collect(is_array($quote->items) ? $quote->items : [])->filter(fn (mixed $line): bool => is_array($line))->values();
        $map = self::lineKeysByItem($existingItems, $quoteLines);
        $byKey = $quoteLines->keyBy(fn (array $line): string => (string) ($line['key'] ?? ''));
        $keptIds = [];
        $reasons = [];
        $lines = [];

        foreach (array_values($rows) as $row) {
            $id = filled($row['id'] ?? null) ? (int) $row['id'] : null;
            $name = trim((string) ($row['item_name'] ?? ''));
            $quantity = max(1, (int) ($row['quantity'] ?? 1));

            if ($id === null) {
                if ($name === '') {
                    continue;
                }

                $kind = self::kindFor($order);
                $reasons[] = 'Ítem agregado: '.$name.' × '.$quantity;
                $lines[] = [
                    'line_key' => null,
                    self::ROW_KEY => (string) ($row[self::ROW_KEY] ?? ''),
                    'label' => $name,
                    'quantity' => $kind === 'medication' ? $quantity : 1,
                    'quantity_before' => null,
                    'unit_price_usd' => null,
                    'profit_percentage' => self::percentageFor($quote, $kind, $name),
                    'is_new' => true,
                    'changed' => true,
                ];

                continue;
            }

            $keptIds[] = $id;
            $key = $map[$id] ?? null;

            if ($key === null) {
                continue;
            }

            $line = $byKey->get($key, []);
            $before = QuoteLinePricing::quantity($line) ?? 1;
            $after = QuoteLinePricing::quantityApplies($key) ? $quantity : 1;
            $changed = $after !== $before;

            if ($changed) {
                $reasons[] = 'Cantidad de «'.$name.'»: '.$before.' → '.$after;
            }

            $lines[] = [
                'line_key' => $key,
                self::ROW_KEY => null,
                'label' => (string) ($line['label'] ?? $name),
                'quantity' => $after,
                'quantity_before' => $before,
                'unit_price_usd' => is_numeric($line['unit_price_usd'] ?? null) ? round((float) $line['unit_price_usd'], 2) : null,
                'profit_percentage' => QuoteLinePricing::percentage($line['profit_percentage'] ?? null),
                'is_new' => false,
                'changed' => $changed,
            ];
        }

        foreach ($existingItems as $id => $item) {
            if (! in_array($id, $keptIds, true) && isset($map[$id])) {
                $reasons[] = 'Ítem quitado: '.$item->item_name;
            }
        }

        return ['affects' => $reasons !== [], 'lines' => $lines, 'reasons' => $reasons];
    }

    /**
     * Totales antes y después con los precios del formulario.
     *
     * @param  list<array<string, mixed>>  $formLines
     * @return array{rate: float|null, before: array{cost: float|null, total: float|null, ves: float|null}, after: array{cost: float|null, total: float|null, ves: float|null}, missing: list<string>, rows: list<array<string, mixed>>}
     */
    public static function preview(OperationServiceOrder $order, OperationQuoteGenerator $quote, array $rows, array $formLines): array
    {
        $rate = self::rate($quote);
        $newLines = self::buildLines($order, $quote, $rows, $formLines, [], $rate);
        $after = QuoteLinePricing::totals($newLines['lines']);

        return [
            'rate' => $rate,
            'before' => [
                'cost' => is_numeric($quote->subtotal) ? round((float) $quote->subtotal, 2) : null,
                'total' => is_numeric($quote->total) ? round((float) $quote->total, 2) : null,
                'ves' => is_numeric($quote->costo_bolivares) ? round((float) $quote->costo_bolivares, 2) : null,
            ],
            'after' => [
                'cost' => $after['cost'],
                'total' => $after['total'],
                'ves' => $after['total'] !== null && $rate !== null ? round($after['total'] * $rate, 2) : null,
            ],
            'missing' => $newLines['missing'],
            'rows' => $after['lines'],
        ];
    }

    /**
     * Aplica los ítems ya guardados de la orden a la cotización (dentro de la transacción del editor).
     *
     * @param  list<array<string, mixed>>  $rows  Ítems del formulario.
     * @param  list<array<string, mixed>>  $formLines  Precios del paso de cotización.
     * @param  array<string, int>  $createdItemIds  row_key del formulario → id del ítem creado.
     * @return list<string> Cambios para la bitácora.
     *
     * @throws OperationServiceOrderFinalizationException
     */
    public static function apply(OperationServiceOrder $order, OperationQuoteGenerator $quote, array $rows, array $formLines, array $createdItemIds, string $userName): array
    {
        $rate = self::rate($quote);

        if ($rate === null || $rate <= 0) {
            throw new OperationServiceOrderFinalizationException('No se pudo determinar la tasa BCV de la cotización '.ServiceOrderFlowTrace::quoteLabel($quote).'.');
        }

        $built = self::buildLines($order, $quote, $rows, $formLines, $createdItemIds, $rate);
        $courtesy = (bool) $quote->is_courtesy;

        if (! $courtesy && $built['missing'] !== []) {
            throw new OperationServiceOrderFinalizationException('Falta el costo unitario de: '.implode(', ', $built['missing']).'. Complételo en el paso «Cotización».');
        }

        $before = ['total' => (float) ($quote->total ?? 0), 'ves' => (float) ($quote->costo_bolivares ?? 0)];
        $quote->items = $built['lines'];

        if (! $courtesy) {
            $totals = QuoteLinePricing::totals($built['lines']);

            if ($totals['cost'] === null || $totals['cost'] <= 0 || $totals['priced'] !== $totals['count']) {
                throw new OperationServiceOrderFinalizationException('Cada ítem de la cotización necesita un costo mayor que cero.');
            }

            $quote->costo_dolares = $totals['cost'];
            $quote->subtotal = $totals['cost'];
            $quote->total = $totals['total'];
            $quote->porcentaje_ganancia = $totals['effective_percentage'] ?? 0.0;
            $quote->costo_bolivares = round((float) $totals['total'] * $rate, 2);
        }

        $quote->updated_by = $userName;
        $quote->save();

        $coordination = $order->operationCoordinationService;

        if (! $courtesy && $coordination instanceof OperationCoordinationService) {
            $coordination->neto = $quote->subtotal;
            $coordination->porcen_tdec = $quote->porcentaje_ganancia;
            $coordination->quote_price = $quote->total;
            $coordination->updated_by = $userName;
            $coordination->save();
        }

        if (! $courtesy) {
            self::syncReceivable($quote, $rate, $userName);
        }

        $label = ServiceOrderFlowTrace::quoteLabel($quote);

        return $courtesy
            ? ['Cotización '.$label.' (cortesía): ítems actualizados, sin montos']
            : ['Cotización '.$label.': total $'.self::money($before['total']).' → $'.self::money((float) $quote->total)
                .' · Bs. '.self::money($before['ves']).' → Bs. '.self::money((float) $quote->costo_bolivares)];
    }

    /**
     * Regenera el PDF de la cotización y lo enlaza en la orden. Va después del commit: si falla, el cambio ya está
     * guardado y el PDF se vuelve a generar la próxima vez que se pida.
     */
    /**
     * Lleva a la cotización el proveedor de la orden (de la red o externo) y la dirección del nuevo
     * proveedor. No toca precios ni totales. Devuelve el cambio para la bitácora, o null si ya
     * coincidían. El llamador guarda dentro de su transacción y regenera el PDF.
     */
    public static function syncProvider(OperationServiceOrder $order, OperationQuoteGenerator $quote): ?string
    {
        $supplierId = filled($order->supplier_id) ? (int) $order->supplier_id : null;
        $external = filled($order->supplier_external) ? mb_substr(trim((string) $order->supplier_external), 0, 255) : null;

        if (filled($order->doctor_nurse_id) || filled($quote->annulled_at)) {
            return null;
        }

        $currentId = filled($quote->supplier_id) ? (int) $quote->supplier_id : null;
        $currentExternal = filled($quote->supplier_external) ? trim((string) $quote->supplier_external) : null;

        if ($currentId === $supplierId && $currentExternal === $external) {
            return null;
        }

        $before = $quote->providerName() ?? '—';

        $quote->forceFill([
            'supplier_id' => $supplierId,
            'supplier_external' => $supplierId === null ? $external : null,
            'supplier_address' => $supplierId !== null ? CoordinationServiceItemsManager::resolveManageQuoteSupplierAddress($supplierId) : null,
        ])->save();
        $quote->unsetRelation('supplier');

        return 'Cotización '.ServiceOrderFlowTrace::quoteLabel($quote).' · proveedor: '.$before.' → '.($quote->providerName() ?? '—');
    }

    /**
     * Línea de la cotización de cada ítem de la orden (id del ítem → clave de la línea), con los ítems tal
     * como están ahora. Se calcula antes de editar: después, un nombre cambiado ya no empareja.
     *
     * @return array<int, string>
     */
    public static function lineMap(OperationServiceOrder $order, OperationQuoteGenerator $quote): array
    {
        $order->loadMissing('operationServiceOrderItems');
        $quoteLines = collect(is_array($quote->items) ? $quote->items : [])->filter(fn (mixed $line): bool => is_array($line))->values();

        return self::lineKeysByItem($order->operationServiceOrderItems->keyBy(fn (OperationServiceOrderItem $item): int => (int) $item->getKey()), $quoteLines);
    }

    /**
     * Lleva a las líneas de la cotización el nombre de cada ítem de la orden y, en medicamentos, su
     * indicación (en laboratorios y estudios ese texto de la cotización es la cobertura y no se toca).
     * No cambia precios. Deja cada línea ligada a su ítem (`order_item_id`) para no depender del nombre.
     * Devuelve los cambios para la bitácora; guarda solo si hubo alguno.
     *
     * @param  array<int, string>  $map  {@see lineMap()} calculado antes de editar
     * @param  array<int, string|null>  $previousInstructions  id del ítem → indicación antes de editar; null = alinear todas
     * @return list<string>
     */
    public static function syncDescriptions(OperationServiceOrder $order, OperationQuoteGenerator $quote, array $map, ?array $previousInstructions = null): array
    {
        if (filled($quote->annulled_at)) {
            return [];
        }

        $order->load('operationServiceOrderItems');
        $lines = array_values(array_filter(is_array($quote->items) ? $quote->items : [], fn (mixed $line): bool => is_array($line)));
        $label = ServiceOrderFlowTrace::quoteLabel($quote);
        $changes = [];
        $linked = false;

        foreach ($order->operationServiceOrderItems as $item) {
            $id = (int) $item->getKey();
            $index = null;

            foreach ($lines as $position => $line) {
                if ((int) ($line['order_item_id'] ?? 0) === $id || (isset($map[$id]) && (string) ($line['key'] ?? '') === $map[$id])) {
                    $index = $position;

                    break;
                }
            }

            if ($index === null) {
                continue;
            }

            $line = $lines[$index];
            $name = mb_substr(trim((string) $item->item_name), 0, 255);

            if ($name !== '' && trim((string) ($line['label'] ?? '')) !== $name) {
                $changes[] = 'Cotización '.$label.': ítem «'.trim((string) ($line['label'] ?? '')).'» → «'.$name.'»';
                $line['label'] = $name;
            }

            $instruction = trim((string) $item->dosage_instruction);
            $instructionEdited = $previousInstructions === null
                ? $instruction !== ''
                : array_key_exists($id, $previousInstructions) && trim((string) $previousInstructions[$id]) !== $instruction;

            if (ClinicalServiceCatalog::kindFromKey((string) ($line['key'] ?? '')) === 'medication' && $instructionEdited
                && trim((string) ($line['detail'] ?? '')) !== $instruction) {
                $changes[] = 'Cotización '.$label.': indicación de «'.$name.'» → «'.($instruction !== '' ? $instruction : '—').'»';
                $line['detail'] = $instruction;
            }

            if ((int) ($line['order_item_id'] ?? 0) !== $id) {
                $line['order_item_id'] = $id;
                $linked = true;
            }

            $lines[$index] = $line;
        }

        if ($changes === [] && ! $linked) {
            return [];
        }

        if ($changes !== []) {
            $quote->items = $lines;
            $quote->save();
        }

        return $changes;
    }

    public static function refreshPdf(OperationServiceOrder $order, OperationQuoteGenerator $quote): void
    {
        try {
            $coordination = $order->operationCoordinationService;

            if (! $coordination instanceof OperationCoordinationService) {
                return;
            }

            $path = OperationQuoteGeneratorPdfService::store($quote->fresh() ?? $quote, $coordination, self::rate($quote) ?? 0.0);
            $quote->forceFill(['quote_pdf_path' => $path])->saveQuietly();
            $order->forceFill(['associated_quote_pdf_path' => $path])->saveQuietly();
        } catch (Throwable $exception) {
            Log::warning('No se pudo regenerar el PDF de la cotización tras editar la orden.', [
                'operation_service_order_id' => $order->getKey(),
                'operation_quote_generator_id' => $quote->getKey(),
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public static function rate(OperationQuoteGenerator $quote): ?float
    {
        $rate = CoordinationServiceQuoteManager::resolveBcvRateFromQuote($quote);

        return $rate !== null && $rate > 0 ? round($rate, 4) : null;
    }

    public static function money(?float $amount): string
    {
        return $amount === null ? '—' : number_format($amount, 2, ',', '.');
    }

    public static function newRowKey(): string
    {
        return (string) Str::uuid();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $formLines
     * @param  array<string, int>  $createdItemIds
     * @return array{lines: list<array<string, mixed>>, missing: list<string>}
     */
    private static function buildLines(OperationServiceOrder $order, OperationQuoteGenerator $quote, array $rows, array $formLines, array $createdItemIds, ?float $rate): array
    {
        $order->loadMissing('operationServiceOrderItems');
        $existingItems = $order->operationServiceOrderItems->keyBy(fn (OperationServiceOrderItem $item): int => (int) $item->getKey());
        $quoteLines = collect(is_array($quote->items) ? $quote->items : [])->filter(fn (mixed $line): bool => is_array($line))->values();
        $map = self::lineKeysByItem($existingItems, $quoteLines);
        $prices = collect($formLines)->filter(fn (mixed $line): bool => is_array($line));
        $priceFor = function (?string $lineKey, ?string $rowKey) use ($prices): ?float {
            $match = $prices->first(fn (array $line): bool => ($lineKey !== null && ($line['line_key'] ?? null) === $lineKey)
                || ($rowKey !== null && $rowKey !== '' && ($line[self::ROW_KEY] ?? null) === $rowKey));
            $value = is_array($match) ? ($match['unit_price_usd'] ?? null) : null;
            $value = is_string($value) ? str_replace(',', '.', trim($value)) : $value;

            return is_numeric($value) && (float) $value > 0 ? round((float) $value, 2) : null;
        };

        $keptKeys = [];
        $newLines = [];
        $missing = [];
        $quantities = [];

        foreach (array_values($rows) as $row) {
            $id = filled($row['id'] ?? null) ? (int) $row['id'] : null;
            $name = trim((string) ($row['item_name'] ?? ''));

            if ($id === null) {
                if ($name === '') {
                    continue;
                }

                $kind = self::kindFor($order);
                $rowKey = (string) ($row[self::ROW_KEY] ?? '');
                $itemId = $createdItemIds[$rowKey] ?? 0;
                $unit = $priceFor(null, $rowKey);
                $percentage = self::percentageFor($quote, $kind, $name);

                if ($unit === null && ! (bool) $quote->is_courtesy) {
                    $missing[] = $name;
                }

                $newLines[] = self::line([
                    'key' => $kind.':0-'.($itemId > 0 ? $itemId : substr(md5($rowKey.$name), 0, 10)),
                    'category' => self::CATEGORY_LABEL[$kind],
                    'label' => mb_substr($name, 0, 255),
                    'detail' => trim((string) ($row['dosage_instruction'] ?? '')),
                    'coverage_label' => 'No cubierto',
                    'status' => 'PENDIENTE',
                    'is_courtesy' => (bool) $quote->is_courtesy,
                    'quantity' => $kind === 'medication' ? max(1, (int) ($row['quantity'] ?? 1)) : 1,
                    'unit_price_usd' => (bool) $quote->is_courtesy ? null : $unit,
                    'profit_percentage' => $percentage,
                    'order_item_id' => $itemId > 0 ? $itemId : null,
                ], $rate);

                continue;
            }

            if (isset($map[$id])) {
                $keptKeys[] = $map[$id];
                $quantities[$map[$id]] = max(1, (int) ($row['quantity'] ?? 1));
            }
        }

        $mappedKeys = array_values($map);
        $lines = [];

        foreach ($quoteLines as $line) {
            $key = (string) ($line['key'] ?? '');

            if (in_array($key, $mappedKeys, true) && ! in_array($key, $keptKeys, true)) {
                continue;
            }

            if (isset($quantities[$key]) && QuoteLinePricing::quantityApplies($key)) {
                $line[QuoteLinePricing::QUANTITY_KEY] = $quantities[$key];
            }

            $unit = $priceFor($key, null);

            if ($unit !== null && ! (bool) ($line['is_courtesy'] ?? false)) {
                $line['unit_price_usd'] = $unit;
            }

            $lines[] = self::line($line, $rate);
        }

        return ['lines' => array_values([...$lines, ...$newLines]), 'missing' => $missing];
    }

    /**
     * Completa precios de venta y bolívares de una línea a partir del costo unitario y el % de ganancia.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private static function line(array $line, ?float $rate): array
    {
        $unit = is_numeric($line['unit_price_usd'] ?? null) ? round((float) $line['unit_price_usd'], 2) : null;
        $sale = QuoteLinePricing::salePrice($unit, $line['profit_percentage'] ?? null);
        $line['unit_price_usd'] = $unit;
        $line['unit_price_ves'] = $unit !== null && $rate !== null ? round($unit * $rate, 2) : null;
        $line['sale_price_usd'] = $sale;
        $line['sale_price_ves'] = $sale !== null && $rate !== null ? round($sale * $rate, 2) : null;
        $line['per_item_profit'] = true;

        return $line;
    }

    /**
     * Ítem de la orden → clave de su línea en la cotización (medication:{id} o, si no, por el nombre).
     *
     * @param  Collection<int, OperationServiceOrderItem>  $items
     * @param  Collection<int, array<string, mixed>>  $quoteLines
     * @return array<int, string>
     */
    private static function lineKeysByItem(Collection $items, Collection $quoteLines): array
    {
        $byKey = $quoteLines->keyBy(fn (array $line): string => (string) ($line['key'] ?? ''));
        $map = [];
        $used = [];

        foreach ($items as $id => $item) {
            $candidates = array_filter([
                filled($item->telemedicine_patient_medication_id) ? 'medication:'.$item->telemedicine_patient_medication_id : null,
            ]);

            foreach ($candidates as $candidate) {
                if ($byKey->has($candidate) && ! in_array($candidate, $used, true)) {
                    $map[$id] = $candidate;
                    $used[] = $candidate;

                    continue 2;
                }
            }

            $orderItemLine = $quoteLines->first(fn (array $line): bool => (int) ($line['order_item_id'] ?? 0) === (int) $id);

            if (is_array($orderItemLine) && ! in_array((string) $orderItemLine['key'], $used, true)) {
                $map[$id] = (string) $orderItemLine['key'];
                $used[] = $map[$id];

                continue;
            }

            $name = self::normalize((string) $item->item_name);
            $byName = $quoteLines->first(fn (array $line): bool => self::normalize((string) ($line['label'] ?? '')) === $name
                && ! in_array((string) ($line['key'] ?? ''), $used, true));

            if (is_array($byName) && filled($byName['key'] ?? null)) {
                $map[$id] = (string) $byName['key'];
                $used[] = $map[$id];
            }
        }

        return $map;
    }

    private static function kindFor(OperationServiceOrder $order): string
    {
        return self::SERVICE_KIND[mb_strtoupper(trim((string) $order->service_type))] ?? 'medication';
    }

    private static function percentageFor(OperationQuoteGenerator $quote, string $kind, string $label): ?float
    {
        $existing = collect(is_array($quote->items) ? $quote->items : [])
            ->filter(fn (mixed $line): bool => is_array($line) && ClinicalServiceCatalog::kindFromKey((string) ($line['key'] ?? '')) === $kind)
            ->map(fn (array $line): ?float => QuoteLinePricing::percentage($line['profit_percentage'] ?? null))
            ->filter(fn (?float $value): bool => $value !== null)
            ->first();

        return $existing
            ?? QuoteLinePricing::defaultPercentage($kind.':0', $label)
            ?? QuoteLinePricing::percentage($quote->porcentaje_ganancia);
    }

    private static function syncReceivable(OperationQuoteGenerator $quote, float $rate, string $userName): void
    {
        OperationAccountsReceivable::query()
            ->where('operation_quote_generator_id', $quote->getKey())
            ->whereIn('status', [
                OperationAccountsReceivable::STATUS_PENDING_TDG,
                OperationAccountsReceivable::STATUS_QUOTE_ASSIGNED,
                OperationAccountsReceivable::STATUS_COMPLETED,
            ])
            ->get()
            ->each(fn (OperationAccountsReceivable $receivable) => $receivable->update([
                'quote_amount_usd' => AccountsPayablePresenter::quoteAmountUsd($quote),
                'quote_amount_ves' => AccountsPayablePresenter::quoteAmountVes($quote),
                'bcv_rate' => $rate,
                'updated_by' => $userName,
            ]));
    }

    private static function normalize(string $text): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim($text)) ?? '');
    }
}
