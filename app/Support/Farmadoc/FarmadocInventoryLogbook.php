<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Filament\Operations\Resources\FarmadocBranchDispatches\FarmadocBranchDispatchResource;
use App\Filament\Operations\Resources\FarmadocBranchTransfers\FarmadocBranchTransferResource;
use App\Filament\Operations\Resources\FarmadocInventoryAdjustments\FarmadocInventoryAdjustmentResource;
use App\Filament\Operations\Resources\FarmadocTransferOrders\FarmadocTransferOrderResource;
use App\Filament\Operations\Resources\OperationServiceOrders\OperationServiceOrderResource;
use App\Filament\Operations\Resources\TelemedicineCases\TelemedicineCaseResource;
use App\Models\FarmadocBranchDispatch;
use App\Models\FarmadocBranchTransfer;
use App\Models\FarmadocInventoryAdjustment;
use App\Models\FarmadocTransferOrder;
use App\Models\OperationServiceOrder;
use App\Models\TelemedicineInventoryShortage;
use App\Models\TelemedicinePatientMedications;
use App\Support\Operations\CoordinationServiceQuoteManager;
use App\Support\Telemedicine\TelemedicineMedicationCoverage;
use App\Support\Telemedicine\TelemedicinePatientDisplayName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Bitácora de un medicamento en una sucursal TDG: la historia completa para validar su gestión.
 *
 * Une dos fuentes:
 * - El kardex de Farmadoc: todo lo que movió la existencia (ventas, compras, traslados, ajustes,
 *   despachos a IntegraCorp…), con el saldo que dejó cada movimiento.
 * - Lo registrado en IntegraCorp: a quién se recetó, con qué orden se entregó, quién entregó, el
 *   comprobante, los pedidos, traslados, ajustes y faltas.
 *
 * Cada movimiento del kardex que nació en IntegraCorp se muestra una sola vez, con los datos de las
 * dos partes. Lo que no movió existencia (recetas, faltas, pedidos o traslados por completar) aparece
 * en la línea de tiempo sin cantidad. Al final, alertas de cuadre: lo que no coincide entre ambas.
 */
final class FarmadocInventoryLogbook
{
    /** Registros de IntegraCorp por fuente: acota la consulta en productos muy movidos. */
    public const MAX_RECORDS = 300;

    public const KIND_DELIVERY = 'entrega';

    public const KIND_PRESCRIPTION = 'receta';

    public const KIND_TRANSFER = 'traslado';

    public const KIND_ORDER = 'pedido';

    public const KIND_ADJUSTMENT = 'ajuste';

    public const KIND_SHORTAGE = 'falta';

    public const KIND_SALE = 'venta';

    public const KIND_PURCHASE = 'compra';

    public const KIND_COUNT = 'toma';

    public const KIND_OTHER = 'otro';

    /**
     * Tipos para el filtro de la pantalla, en el orden en que se muestran.
     *
     * @return array<string, string>
     */
    public static function kindOptions(): array
    {
        return [
            self::KIND_DELIVERY => 'Entregas a pacientes',
            self::KIND_PRESCRIPTION => 'Recetas',
            self::KIND_TRANSFER => 'Traslados',
            self::KIND_ORDER => 'Pedidos',
            self::KIND_ADJUSTMENT => 'Ajustes',
            self::KIND_SHORTAGE => 'Faltas',
            self::KIND_SALE => 'Ventas y devoluciones',
            self::KIND_PURCHASE => 'Compras',
            self::KIND_COUNT => 'Tomas físicas',
            self::KIND_OTHER => 'Otros',
        ];
    }

    /**
     * @param  array<string, mixed>|null  $row  la fila del producto en Inventario TDG (puede faltar)
     * @param  array<string, mixed>|null  $kardex  {@see \App\Services\Farmadoc\FarmadocInventoryKardexClient::kardex()}
     * @return array{
     *     product: array<string, mixed>,
     *     summary: array<string, float|int>,
     *     alerts: list<array{level: string, title: string, detail: string}>,
     *     events: list<array<string, mixed>>,
     *     kardex: array{available: bool, error: string|null, balanced: bool|null, count: int, shown: int, truncated: bool, first_at: string|null},
     *     generated_at: string
     * }
     */
    public static function build(int $branchId, ?string $branchName, int $inventoryId, ?array $row, ?array $kardex, ?string $kardexError, bool $canSeeCosts = false): array
    {
        $productId = FarmadocVisibleBranches::positiveInt($row['product_id'] ?? null) ?? FarmadocVisibleBranches::positiveInt($kardex['product_id'] ?? null);

        $dispatches = self::dispatches($branchId, $inventoryId);
        $transfers = $productId !== null ? self::transfers($branchId, $productId) : collect();
        $orders = $productId !== null ? self::transferOrders($branchId, $productId) : collect();
        $adjustments = $productId !== null ? self::adjustments($branchId, $productId) : collect();
        $proofsByOrder = self::proofsByOrder($dispatches);

        $events = [];
        $matched = ['dispatch' => [], 'transfer' => [], 'order' => [], 'adjustment' => []];

        foreach (self::kardexGroups($kardex['movements'] ?? []) as $group) {
            $events[] = self::kardexEvent($group, $inventoryId, $dispatches, $transfers, $orders, $adjustments, $proofsByOrder, $matched, $canSeeCosts);
        }

        foreach ($dispatches as $dispatch) {
            if (! isset($matched['dispatch'][$dispatch->getKey()])) {
                $events[] = self::dispatchEvent($dispatch, $inventoryId, $proofsByOrder, null);
            }
        }

        foreach ($transfers as $transfer) {
            if (! isset($matched['transfer'][$transfer->getKey()])) {
                $events[] = self::transferEvent($transfer, $branchId, $productId, null);
            }
        }

        foreach ($orders as $order) {
            if (! isset($matched['order'][$order->getKey()])) {
                $events[] = self::orderEvent($order, $productId, null);
            }
        }

        foreach ($adjustments as $adjustment) {
            if (! isset($matched['adjustment'][$adjustment->getKey()])) {
                $events[] = self::adjustmentEvent($adjustment, $productId, null);
            }
        }

        $prescriptions = self::prescriptions($branchId, $inventoryId);

        foreach ($prescriptions as $medication) {
            $events[] = self::prescriptionEvent($medication);
        }

        $shortages = self::shortages($branchId, $inventoryId, $productId);

        foreach ($shortages as $shortage) {
            $events[] = self::shortageEvent($shortage);
        }

        usort($events, static fn (array $left, array $right): int => [$right['sort'], $right['id']] <=> [$left['sort'], $left['id']]);

        $kardexInfo = [
            'available' => $kardex !== null,
            'error' => $kardexError,
            'balanced' => $kardex !== null ? (bool) $kardex['balanced'] : null,
            'count' => (int) ($kardex['movements_count'] ?? 0),
            'shown' => count($kardex['movements'] ?? []),
            'truncated' => (bool) ($kardex['truncated'] ?? false),
            'first_at' => $kardex['first_movement_at'] ?? null,
        ];

        return [
            'product' => [
                'inventory_id' => $inventoryId,
                'product_id' => $productId,
                'name' => (string) ($row['name'] ?? $kardex['product_name'] ?? 'Producto #'.$inventoryId),
                'code' => $row['code'] ?? $kardex['code'] ?? null,
                'ingredients' => $row['active_ingredients'] ?? null,
                'category' => $row['category'] ?? null,
                'branch_id' => $branchId,
                'branch_name' => $branchName ?? $kardex['branch_name'] ?? null,
                'quantity' => isset($kardex['quantity']) ? (float) $kardex['quantity'] : (isset($row['quantity']) ? (float) $row['quantity'] : null),
                // La fila puede ser de una copia anterior al último movimiento: lo disponible se corre
                // en lo mismo que cambió la existencia según el kardex (nunca menos de cero).
                'available' => isset($row['available_quantity'])
                    ? (isset($kardex['quantity'], $row['quantity'])
                        ? max(0.0, round((float) $row['available_quantity'] + (float) $kardex['quantity'] - (float) $row['quantity'], 3))
                        : (float) $row['available_quantity'])
                    : null,
                'reserved' => isset($kardex['reserved_quantity']) ? (float) $kardex['reserved_quantity'] : (isset($row['reserved_quantity']) ? (float) $row['reserved_quantity'] : null),
                'table_quantity' => isset($row['quantity']) ? (float) $row['quantity'] : null,
            ],
            'summary' => self::summary($kardex, $dispatches, $inventoryId, $prescriptions, $shortages),
            'alerts' => self::alerts($kardex, $kardexError, $row, $dispatches, $inventoryId, $matched, $proofsByOrder),
            'events' => array_map(static function (array $event): array {
                unset($event['sort']);

                return $event;
            }, $events),
            'kardex' => $kardexInfo,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Movimientos seguidos del mismo documento (un despacho por varios lotes, un traslado en dos
     * lotes…) se muestran como uno solo, con sus lotes.
     *
     * @param  list<array<string, mixed>>  $movements  del más reciente al más antiguo
     * @return list<array{type: string, type_label: string, reference: string|null, reference_kind: string|null, quantity: float, balance_after: float, created_at: string|null, created_by: string|null, notes: string|null, lots: list<string>, unit_cost: float|null, ids: list<int>}>
     */
    public static function kardexGroups(array $movements): array
    {
        $groups = [];

        foreach ($movements as $movement) {
            $last = array_key_last($groups);
            $same = $last !== null
                && $movement['reference'] !== null
                && $groups[$last]['reference'] === $movement['reference']
                && $groups[$last]['type'] === $movement['type']
                && substr((string) $groups[$last]['created_at'], 0, 16) === substr((string) $movement['created_at'], 0, 16);

            $lot = trim(implode(' · ', array_filter([
                $movement['batch_number'] ? 'Lote '.$movement['batch_number'] : null,
                $movement['expiry_date'] ? 'vence '.self::date($movement['expiry_date'], 'm/Y') : null,
            ])));

            if ($same) {
                $groups[$last]['quantity'] = round($groups[$last]['quantity'] + (float) $movement['quantity'], 3);
                $groups[$last]['ids'][] = (int) $movement['id'];

                if ($lot !== '') {
                    $groups[$last]['lots'][] = $lot.' ('.self::signed((float) $movement['quantity']).')';
                }

                continue;
            }

            $groups[] = [
                'type' => (string) $movement['type'],
                'type_label' => (string) $movement['type_label'],
                'reference' => $movement['reference'],
                'reference_kind' => $movement['reference_kind'],
                'quantity' => (float) $movement['quantity'],
                'balance_after' => (float) $movement['balance_after'],
                'created_at' => $movement['created_at'],
                'created_by' => $movement['created_by'],
                'notes' => $movement['notes'],
                'lots' => $lot !== '' ? [$lot.' ('.self::signed((float) $movement['quantity']).')'] : [],
                'unit_cost' => $movement['unit_cost'],
                'ids' => [(int) $movement['id']],
            ];
        }

        // Un solo lote: no hace falta repetir su cantidad.
        foreach ($groups as $index => $group) {
            if (count($group['lots']) === 1) {
                $groups[$index]['lots'] = [preg_replace('/ \([^)]*\)$/', '', $group['lots'][0]) ?? $group['lots'][0]];
            }
        }

        return $groups;
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  Collection<int, FarmadocBranchDispatch>  $dispatches
     * @param  Collection<int, FarmadocBranchTransfer>  $transfers
     * @param  Collection<int, FarmadocTransferOrder>  $orders
     * @param  Collection<int, FarmadocInventoryAdjustment>  $adjustments
     * @param  array<int, list<array<string, mixed>>>  $proofsByOrder
     * @param  array<string, array<int, true>>  $matched
     * @return array<string, mixed>
     */
    private static function kardexEvent(array $group, int $inventoryId, Collection $dispatches, Collection $transfers, Collection $orders, Collection $adjustments, array $proofsByOrder, array &$matched, bool $canSeeCosts): array
    {
        $reference = (string) ($group['reference'] ?? '');
        $kardex = [
            'quantity' => $group['quantity'],
            'balance' => $group['balance_after'],
            'at' => $group['created_at'],
            'by' => $group['created_by'],
            'lots' => $group['lots'],
            'notes' => $group['notes'],
            'type_label' => $group['type_label'],
            'unit_cost' => $canSeeCosts ? $group['unit_cost'] : null,
        ];

        if ($group['type'] === 'despacho-aliado' && $reference !== '') {
            $dispatch = $dispatches->first(fn (FarmadocBranchDispatch $item): bool => $item->reference === $reference);

            if ($dispatch instanceof FarmadocBranchDispatch) {
                $matched['dispatch'][$dispatch->getKey()] = true;

                return self::dispatchEvent($dispatch, $inventoryId, $proofsByOrder, $kardex);
            }
        }

        if ($group['type'] === 'transferencia' && $reference !== '') {
            $transfer = $transfers->first(fn (FarmadocBranchTransfer $item): bool => self::referenceMatches($reference, [$item->transfer_code, $item->transfer_number]));

            if ($transfer instanceof FarmadocBranchTransfer) {
                $matched['transfer'][$transfer->getKey()] = true;

                return self::transferEvent($transfer, null, null, $kardex);
            }

            $order = $orders->first(fn (FarmadocTransferOrder $item): bool => self::referenceMatches($reference, [$item->transfer_code, $item->order_number]));

            if ($order instanceof FarmadocTransferOrder) {
                $matched['order'][$order->getKey()] = true;

                return self::orderEvent($order, null, $kardex);
            }
        }

        if ($group['type'] === 'ajuste') {
            $adjustment = $adjustments->first(fn (FarmadocInventoryAdjustment $item): bool => str_contains((string) $group['notes'], (string) $item->adjustment_number));

            if ($adjustment instanceof FarmadocInventoryAdjustment) {
                $matched['adjustment'][$adjustment->getKey()] = true;

                return self::adjustmentEvent($adjustment, null, $kardex);
            }
        }

        $kind = match ($group['type']) {
            'venta', 'devolución' => self::KIND_SALE,
            'compra', 'inicial' => self::KIND_PURCHASE,
            'transferencia' => self::KIND_TRANSFER,
            'ajuste', 'merma', 'daño' => self::KIND_ADJUSTMENT,
            'toma-física' => self::KIND_COUNT,
            'despacho-aliado' => self::KIND_DELIVERY,
            default => self::KIND_OTHER,
        };

        $title = match ($group['type']) {
            'venta' => 'Venta en la sucursal',
            'devolución' => 'Devolución de una venta',
            'compra' => 'Compra recibida',
            'inicial' => 'Existencia inicial',
            'transferencia' => $group['quantity'] >= 0 ? 'Entrada por traslado' : 'Salida por traslado',
            'ajuste' => 'Ajuste de inventario en Farmadoc',
            'toma-física' => 'Toma física (conteo)',
            'despacho-aliado' => $group['reference_kind'] === 'despacho-integracorp' ? 'Descuento por entrega de IntegraCorp' : 'Despacho a aliado',
            'merma' => 'Merma',
            'daño' => 'Producto dañado',
            default => $group['type_label'],
        };

        return self::event(
            id: 'k'.$group['ids'][0],
            at: $group['created_at'],
            kind: $kind,
            title: $title,
            subtitle: $reference !== '' ? $reference : null,
            details: array_filter([
                'Nota de Farmadoc' => $group['notes'],
            ]),
            links: [],
            proofs: [],
            source: 'farmadoc',
            kardex: $kardex,
        );
    }

    /**
     * @param  array<int, list<array<string, mixed>>>  $proofsByOrder
     * @param  array<string, mixed>|null  $kardex
     * @return array<string, mixed>
     */
    private static function dispatchEvent(FarmadocBranchDispatch $dispatch, int $inventoryId, array $proofsByOrder, ?array $kardex): array
    {
        $line = collect((array) $dispatch->lines)->first(fn (mixed $item): bool => is_array($item) && (int) ($item['inventory_id'] ?? 0) === $inventoryId) ?? [];
        $result = collect((array) $dispatch->result)->first(fn (mixed $item): bool => is_array($item) && (int) ($item['inventory_id'] ?? 0) === $inventoryId) ?? [];
        $order = $dispatch->operationServiceOrder;
        $coordination = $dispatch->operationCoordinationService ?? $order?->operationCoordinationService;
        $case = $coordination?->telemedicineCase;
        $medication = isset($line['medication_id']) ? $dispatch->getRelation('logbookMedications')->get((int) $line['medication_id']) : null;
        $requested = (float) ($result['requested'] ?? $line['quantity'] ?? 0);
        $dispatched = isset($result['dispatched']) ? (float) $result['dispatched'] : null;
        $shortfall = (float) ($result['shortfall'] ?? 0);
        $patient = $coordination !== null ? TelemedicinePatientDisplayName::forCoordination($coordination) : ($medication?->telemedicinePatient?->full_name ?? null);
        $quote = $dispatch->relationLoaded('quote') ? $dispatch->quote : null;

        $details = array_filter([
            'Paciente' => filled($patient) ? trim($patient.(filled($coordination?->ci_patient) ? ' · C.I. '.$coordination->ci_patient : '')) : null,
            'Caso' => $case?->code,
            'Orden de servicio' => $order?->order_number
                ? $order->order_number.' · '.self::orderStatus($order)
                : ($dispatch->origin === FarmadocBranchDispatch::ORIGIN_DIRECT ? 'Gestión directa del médico en la consulta' : null),
            'Cotización' => $quote !== null ? CoordinationServiceQuoteManager::formatCoordinationQuoteNumber((int) $quote->getKey()) : null,
            'Recetó' => $medication?->telemedicineDoctor?->full_name,
            'Cobertura' => $medication !== null ? TelemedicineMedicationCoverage::coverageLabel($medication) : null,
            'Entregó' => $dispatch->requested_by,
            'Pedido / descontado' => self::quantity($requested).' pedido · '.($dispatched !== null ? self::quantity($dispatched).' descontado' : 'sin respuesta de Farmadoc')
                .($shortfall > 0 ? ' · faltaron '.self::quantity($shortfall) : ''),
            'Estado del descuento' => FarmadocBranchDispatch::statusLabel($dispatch->status)
                .($dispatch->applied_at ? ' el '.$dispatch->applied_at->format('d/m/Y h:i a') : ''),
            'Último error' => $dispatch->isApplied() ? null : $dispatch->last_error,
        ], fn (mixed $value): bool => filled($value));

        $links = array_values(array_filter([
            $order !== null ? ['label' => 'Orden '.$order->order_number, 'url' => self::url(fn (): string => OperationServiceOrderResource::getUrl('view', ['record' => $order->getKey()]))] : null,
            ['label' => 'Descuento '.$dispatch->reference, 'url' => self::url(fn (): string => FarmadocBranchDispatchResource::getUrl('view', ['record' => $dispatch->getKey()]))],
            $case !== null ? ['label' => 'Caso '.$case->code, 'url' => self::url(fn (): string => TelemedicineCaseResource::getUrl('view', ['record' => $case->getKey()]))] : null,
        ], fn (?array $link): bool => $link !== null && $link['url'] !== null));

        $flag = match (true) {
            $dispatch->status === FarmadocBranchDispatch::STATUS_FAILED => 'El descuento no llegó a Farmadoc: la existencia no se ha descontado.',
            $dispatch->status === FarmadocBranchDispatch::STATUS_PENDING => 'El descuento está en cola: Farmadoc aún no lo descuenta.',
            $shortfall > 0 => 'Farmadoc no tenía todo: faltaron '.self::quantity($shortfall).'.',
            default => null,
        };

        return self::event(
            id: 'd'.$dispatch->getKey(),
            at: $kardex['at'] ?? $dispatch->applied_at?->toIso8601String() ?? $dispatch->created_at?->toIso8601String(),
            kind: self::KIND_DELIVERY,
            title: filled($patient) ? 'Entregado a '.$patient : 'Entregado a un paciente',
            subtitle: $dispatch->reference,
            details: $details,
            links: $links,
            proofs: $order !== null ? ($proofsByOrder[(int) $order->getKey()] ?? []) : [],
            source: $kardex !== null ? 'ambos' : 'integracorp',
            kardex: $kardex,
            pending: $kardex === null ? ($dispatched !== null ? -$dispatched : -$requested) : null,
            flag: $flag,
        );
    }

    /**
     * @param  array<string, mixed>|null  $kardex
     * @return array<string, mixed>
     */
    private static function transferEvent(FarmadocBranchTransfer $transfer, ?int $branchId, ?int $productId, ?array $kardex): array
    {
        $item = collect((array) $transfer->items)->first(fn (mixed $line): bool => is_array($line) && ($productId === null || (int) ($line['product_id'] ?? 0) === $productId)) ?? [];
        $outgoing = $kardex !== null ? $kardex['quantity'] < 0 : (int) $transfer->origin_branch_id === $branchId;

        return self::event(
            id: 't'.$transfer->getKey(),
            at: $kardex['at'] ?? ($transfer->completed_at ?? $transfer->created_at)?->toIso8601String(),
            kind: self::KIND_TRANSFER,
            title: ($outgoing ? 'Trasladado a ' : 'Recibido de ').($outgoing ? $transfer->destination_branch_name : $transfer->origin_branch_name),
            subtitle: trim($transfer->transfer_number.($transfer->transfer_code ? ' · '.$transfer->transfer_code : '')),
            details: array_filter([
                'Ruta' => $transfer->origin_branch_name.' → '.$transfer->destination_branch_name,
                'Cantidad solicitada' => isset($item['quantity']) ? self::quantity((float) $item['quantity']) : null,
                'Motivo' => $transfer->notes,
                'Solicitó' => $transfer->created_by_name,
                'Estado' => FarmadocBranchTransfer::statusLabel($transfer->status)
                    .($transfer->completed_at ? ' el '.$transfer->completed_at->format('d/m/Y h:i a') : '')
                    .($transfer->completed_by ? ' por '.$transfer->completed_by : ''),
            ], fn (mixed $value): bool => filled($value)),
            links: array_values(array_filter([
                ['label' => 'Traslado '.$transfer->transfer_number, 'url' => self::url(fn (): string => FarmadocBranchTransferResource::getUrl('view', ['record' => $transfer->getKey()]))],
            ], fn (array $link): bool => $link['url'] !== null)),
            proofs: [],
            source: $kardex !== null ? 'ambos' : 'integracorp',
            kardex: $kardex,
            flag: $kardex === null && ! in_array($transfer->status, [FarmadocBranchTransfer::STATUS_COMPLETED, FarmadocBranchTransfer::STATUS_CANCELLED, FarmadocBranchTransfer::STATUS_REJECTED], true)
                ? 'Por completar en Farmadoc: aún no mueve existencia.'
                : null,
        );
    }

    /**
     * @param  array<string, mixed>|null  $kardex
     * @return array<string, mixed>
     */
    private static function orderEvent(FarmadocTransferOrder $order, ?int $productId, ?array $kardex): array
    {
        $item = collect((array) $order->items)->first(fn (mixed $line): bool => is_array($line) && ($productId === null || (int) ($line['product_id'] ?? 0) === $productId)) ?? [];
        $received = collect((array) $order->transfer_lines)->first(fn (mixed $line): bool => is_array($line) && ($productId === null || (int) ($line['product_id'] ?? 0) === $productId));

        return self::event(
            id: 'p'.$order->getKey(),
            at: $kardex['at'] ?? ($order->completed_at ?? $order->created_at)?->toIso8601String(),
            kind: self::KIND_ORDER,
            title: 'Pedido de medicamentos para '.($order->destination_branch_name ?: 'la sucursal'),
            subtitle: trim($order->order_number.($order->transfer_code ? ' · '.$order->transfer_code : '')),
            details: array_filter([
                'Pedido' => isset($item['quantity']) ? self::quantity((float) $item['quantity']) : null,
                'Recibido' => is_array($received) && isset($received['transferred']) ? self::quantity((float) $received['transferred']) : null,
                'Solicitó' => $order->created_by_name,
                'Aprobó' => $order->approved_by_name,
                'Estado' => FarmadocTransferOrder::statusLabel($order->status)
                    .($order->completed_at ? ' el '.$order->completed_at->format('d/m/Y h:i a') : ''),
                'Diferencia reportada' => $order->difference_note,
            ], fn (mixed $value): bool => filled($value)),
            links: array_values(array_filter([
                ['label' => 'Pedido '.$order->order_number, 'url' => self::url(fn (): string => FarmadocTransferOrderResource::getUrl('view', ['record' => $order->getKey()]))],
            ], fn (array $link): bool => $link['url'] !== null)),
            proofs: [],
            source: $kardex !== null ? 'ambos' : 'integracorp',
            kardex: $kardex,
            flag: $kardex === null && ! in_array($order->status, [FarmadocTransferOrder::STATUS_COMPLETED, FarmadocTransferOrder::STATUS_CANCELLED, FarmadocTransferOrder::STATUS_REJECTED], true)
                ? 'Por recibir: aún no suma a la existencia.'
                : null,
        );
    }

    /**
     * @param  array<string, mixed>|null  $kardex
     * @return array<string, mixed>
     */
    private static function adjustmentEvent(FarmadocInventoryAdjustment $adjustment, ?int $productId, ?array $kardex): array
    {
        $item = collect((array) $adjustment->items)->first(fn (mixed $line): bool => is_array($line) && ($productId === null || (int) ($line['product_id'] ?? 0) === $productId)) ?? [];
        $result = collect((array) $adjustment->result_lines)->first(fn (mixed $line): bool => is_array($line) && ($productId === null || (int) ($line['product_id'] ?? 0) === $productId));
        $increase = $adjustment->direction === FarmadocInventoryAdjustment::DIRECTION_INCREASE;

        return self::event(
            id: 'a'.$adjustment->getKey(),
            at: $kardex['at'] ?? ($adjustment->applied_at ?? $adjustment->created_at)?->toIso8601String(),
            kind: self::KIND_ADJUSTMENT,
            title: ($increase ? 'Ajuste: aumento' : 'Ajuste: disminución').' · '.($adjustment->reason_label ?: 'sin motivo'),
            subtitle: $adjustment->adjustment_number,
            details: array_filter([
                'Explicación' => $adjustment->notes,
                'Cantidad' => isset($item['quantity']) ? self::quantity((float) $item['quantity']) : null,
                'Antes → después' => is_array($result) ? self::quantity((float) ($result['quantity_before'] ?? 0)).' → '.self::quantity((float) ($result['quantity_after'] ?? 0)) : null,
                'Hizo el ajuste' => $adjustment->created_by_name,
                'Estado' => FarmadocInventoryAdjustment::statusLabel($adjustment->status),
                'Error' => $adjustment->status === FarmadocInventoryAdjustment::STATUS_APPLIED ? null : $adjustment->error,
            ], fn (mixed $value): bool => filled($value)),
            links: array_values(array_filter([
                ['label' => 'Ajuste '.$adjustment->adjustment_number, 'url' => self::url(fn (): string => FarmadocInventoryAdjustmentResource::getUrl('view', ['record' => $adjustment->getKey()]))],
            ], fn (array $link): bool => $link['url'] !== null)),
            proofs: [],
            source: $kardex !== null ? 'ambos' : 'integracorp',
            kardex: $kardex,
            flag: $kardex === null && $adjustment->status !== FarmadocInventoryAdjustment::STATUS_APPLIED
                ? ($adjustment->status === FarmadocInventoryAdjustment::STATUS_REJECTED ? 'Farmadoc lo rechazó: no movió existencia.' : 'Sin confirmar en Farmadoc.')
                : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function prescriptionEvent(TelemedicinePatientMedications $medication): array
    {
        $patient = $medication->telemedicinePatient;
        $patientName = $patient !== null ? TelemedicinePatientDisplayName::fromPatient($patient) : null;
        $delivered = $medication->inventory_dispatched_at !== null;

        return self::event(
            id: 'r'.$medication->getKey(),
            at: $medication->created_at?->toIso8601String(),
            kind: self::KIND_PRESCRIPTION,
            title: 'Recetado'.(filled($patientName) ? ' a '.$patientName : ''),
            subtitle: $medication->telemedicineCase?->code ? 'Caso '.$medication->telemedicineCase->code : null,
            details: array_filter([
                'Médico' => $medication->telemedicineDoctor?->full_name,
                'Cédula' => $patient?->nro_identificacion,
                'Cantidad' => $medication->quantity ? self::quantity((float) $medication->quantity) : null,
                'Indicaciones' => $medication->indications,
                'Cobertura' => TelemedicineMedicationCoverage::coverageLabel($medication),
                'Entrega' => $delivered
                    ? 'Descontado el '.$medication->inventory_dispatched_at->format('d/m/Y h:i a')
                    : 'Pendiente de entregar',
            ], fn (mixed $value): bool => filled($value)),
            links: array_values(array_filter([
                $medication->telemedicineCase !== null ? ['label' => 'Caso '.$medication->telemedicineCase->code, 'url' => self::url(fn (): string => TelemedicineCaseResource::getUrl('view', ['record' => $medication->telemedicineCase->getKey()]))] : null,
            ], fn (?array $link): bool => $link !== null && $link['url'] !== null)),
            proofs: [],
            source: 'integracorp',
            kardex: null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function shortageEvent(TelemedicineInventoryShortage $shortage): array
    {
        return self::event(
            id: 'f'.$shortage->getKey(),
            at: $shortage->created_at?->toIso8601String(),
            kind: self::KIND_SHORTAGE,
            title: 'Falta registrada'.(filled($shortage->patient_name) ? ' para '.$shortage->patient_name : ''),
            subtitle: $shortage->case_code ? 'Caso '.$shortage->case_code : null,
            details: array_filter([
                'Pedido' => $shortage->requested_quantity ? self::quantity((float) $shortage->requested_quantity) : null,
                'Había' => $shortage->existence !== null ? self::quantity((float) $shortage->existence) : null,
                'Motivo' => $shortage->reason,
                'Médico' => $shortage->doctor_name,
                'Estado' => TelemedicineInventoryShortage::statusLabel($shortage->status),
                'Revisó' => $shortage->reviewed_by_name,
            ], fn (mixed $value): bool => filled($value)),
            links: [],
            proofs: [],
            source: 'integracorp',
            kardex: null,
        );
    }

    /**
     * @param  array<string, string>  $details
     * @param  list<array{label: string, url: string|null}>  $links
     * @param  list<array<string, mixed>>  $proofs
     * @param  array<string, mixed>|null  $kardex
     * @return array<string, mixed>
     */
    private static function event(string $id, ?string $at, string $kind, string $title, ?string $subtitle, array $details, array $links, array $proofs, string $source, ?array $kardex, ?float $pending = null, ?string $flag = null): array
    {
        $moment = self::parse($at);

        if ($kardex !== null) {
            $details = array_filter([
                ...$details,
                'Lotes' => $kardex['lots'] !== [] ? implode(' · ', $kardex['lots']) : null,
                'Costo unitario' => $kardex['unit_cost'] !== null ? 'US$ '.number_format((float) $kardex['unit_cost'], 2, ',', '.') : null,
                'En Farmadoc' => trim($kardex['type_label'].($kardex['by'] ? ' · '.self::actor($kardex['by']) : '')),
            ], fn (mixed $value): bool => filled($value));
        }

        return [
            'id' => $id,
            'sort' => $moment?->getTimestamp() ?? 0,
            'at' => $moment?->toIso8601String(),
            'date' => $moment?->format('d/m/Y'),
            'time' => $moment?->format('h:i a'),
            'kind' => $kind,
            'kind_label' => self::kindOptions()[$kind] ?? 'Otros',
            'title' => $title,
            'subtitle' => $subtitle,
            'quantity' => $kardex['quantity'] ?? null,
            'balance' => $kardex['balance'] ?? null,
            'pending' => $pending,
            'details' => $details,
            'links' => $links,
            'proofs' => $proofs,
            'source' => $source,
            'flag' => $flag,
        ];
    }

    /**
     * @param  Collection<int, FarmadocBranchDispatch>  $dispatches
     * @param  Collection<int, TelemedicinePatientMedications>  $prescriptions
     * @param  Collection<int, TelemedicineInventoryShortage>  $shortages
     * @return array<string, float|int>
     */
    private static function summary(?array $kardex, Collection $dispatches, int $inventoryId, Collection $prescriptions, Collection $shortages): array
    {
        $in = 0.0;
        $out = 0.0;

        foreach ($kardex['movements'] ?? [] as $movement) {
            if ($movement['quantity'] >= 0) {
                $in += $movement['quantity'];
            } else {
                $out += -$movement['quantity'];
            }
        }

        $delivered = 0.0;
        $patients = [];

        foreach ($dispatches as $dispatch) {
            if (! $dispatch->isApplied()) {
                continue;
            }

            $result = collect((array) $dispatch->result)->first(fn (mixed $item): bool => is_array($item) && (int) ($item['inventory_id'] ?? 0) === $inventoryId);
            $delivered += (float) ($result['dispatched'] ?? 0);
            $patients[(int) ($dispatch->operation_coordination_service_id ?? $dispatch->operationServiceOrder?->operation_coordination_service_id ?? 0)] = true;
        }

        return [
            'in' => round($in, 3),
            'out' => round($out, 3),
            'delivered' => round($delivered, 3),
            'patients' => count(array_filter(array_keys($patients))),
            'prescriptions' => $prescriptions->count(),
            'pending_prescriptions' => $prescriptions->whereNull('inventory_dispatched_at')->count(),
            'shortages' => $shortages->count(),
        ];
    }

    /**
     * Lo que no cuadra entre Farmadoc e IntegraCorp, de lo más grave a lo informativo.
     *
     * @param  Collection<int, FarmadocBranchDispatch>  $dispatches
     * @param  array<string, array<int, true>>  $matched
     * @param  array<int, list<array<string, mixed>>>  $proofsByOrder
     * @return list<array{level: string, title: string, detail: string}>
     */
    private static function alerts(?array $kardex, ?string $kardexError, ?array $row, Collection $dispatches, int $inventoryId, array $matched, array $proofsByOrder): array
    {
        $alerts = [];

        if ($kardex === null) {
            $alerts[] = ['level' => 'info', 'title' => 'Sin kardex de Farmadoc', 'detail' => ($kardexError ?? 'No se pudo consultar el kardex.').' Se muestra solo lo registrado en IntegraCorp.'];
        } elseif (! $kardex['balanced']) {
            $alerts[] = [
                'level' => 'danger',
                'title' => 'El kardex no cuadra con la existencia',
                'detail' => 'Los movimientos de Farmadoc suman '.self::quantity($kardex['movements_total']).', pero la existencia es '.self::quantity($kardex['quantity'])
                    .'. Hay '.self::quantity(abs($kardex['movements_total'] - $kardex['quantity'])).' sin movimiento que lo explique: revíselo con Farmadoc.',
            ];
        }

        // Desde cuándo hay kardex en pantalla: antes de eso no se puede afirmar que falte un movimiento.
        $oldestShown = $kardex !== null && $kardex['movements'] !== [] ? self::parse(end($kardex['movements'])['created_at']) : null;
        $windowStart = $kardex !== null && ! $kardex['truncated'] ? null : $oldestShown;

        $missing = [];
        $failed = [];
        $withoutProof = [];

        foreach ($dispatches as $dispatch) {
            if (! $dispatch->isApplied()) {
                $failed[] = $dispatch->reference;

                continue;
            }

            if ($kardex !== null && ! isset($matched['dispatch'][$dispatch->getKey()]) && ($windowStart === null || ($dispatch->applied_at ?? $dispatch->created_at)?->gte($windowStart))) {
                $missing[] = $dispatch->reference;
            }

            $order = $dispatch->operationServiceOrder;

            if ($order !== null && mb_strtoupper((string) $order->status) === 'FINALIZADO' && ($proofsByOrder[(int) $order->getKey()] ?? []) === []) {
                $withoutProof[] = $order->order_number;
            }
        }

        if ($missing !== []) {
            $alerts[] = ['level' => 'danger', 'title' => 'Descuentos sin movimiento en Farmadoc', 'detail' => 'IntegraCorp los registra como aplicados, pero el kardex no los muestra: '.implode(', ', $missing).'.'];
        }

        if ($failed !== []) {
            $alerts[] = ['level' => 'warning', 'title' => 'Descuentos sin aplicar', 'detail' => 'Se entregó al paciente pero Farmadoc aún no lo descuenta: '.implode(', ', $failed).'. Reintente desde Descuentos Inventario TDG.'];
        }

        if ($withoutProof !== []) {
            $alerts[] = ['level' => 'warning', 'title' => 'Entregas finalizadas sin comprobante', 'detail' => 'Órdenes sin documento cargado: '.implode(', ', array_unique($withoutProof)).'.'];
        }

        if ($kardex !== null && isset($row['quantity']) && abs((float) $row['quantity'] - (float) $kardex['quantity']) >= 0.0005) {
            $alerts[] = ['level' => 'info', 'title' => 'La tabla de Inventario TDG aún no se actualiza', 'detail' => 'La tabla muestra '.self::quantity((float) $row['quantity']).' y Farmadoc tiene hoy '.self::quantity((float) $kardex['quantity']).'. Se corrige sola en menos de un minuto.'];
        }

        if ($kardex !== null && $kardex['truncated']) {
            $alerts[] = ['level' => 'info', 'title' => 'Historia larga', 'detail' => 'Se muestran los '.count($kardex['movements']).' movimientos más recientes de '.$kardex['movements_count'].'. El cuadre usa todos.'];
        }

        return $alerts;
    }

    /**
     * @return Collection<int, FarmadocBranchDispatch>
     */
    private static function dispatches(int $branchId, int $inventoryId): Collection
    {
        $dispatches = FarmadocBranchDispatch::query()
            ->where('farmadoc_branch_id', $branchId)
            ->whereJsonContains('lines', ['inventory_id' => $inventoryId])
            ->with([
                'operationServiceOrder:id,order_number,status,uploaded_documents,operation_coordination_service_id',
                'operationServiceOrder.operationCoordinationService.telemedicineCase:id,code',
                'operationCoordinationService.telemedicineCase:id,code',
                'quote',
            ])
            ->latest('id')
            ->limit(self::MAX_RECORDS)
            ->get();

        // Medicamentos recetados de todas las líneas en una sola consulta.
        $medicationIds = $dispatches->flatMap(fn (FarmadocBranchDispatch $dispatch): array => array_map(
            fn (mixed $line): int => is_array($line) ? (int) ($line['medication_id'] ?? 0) : 0,
            (array) $dispatch->lines,
        ))->filter()->unique()->values()->all();

        $medications = $medicationIds === []
            ? collect()
            : TelemedicinePatientMedications::query()
                ->with(['telemedicineDoctor:id,full_name', 'telemedicinePatient:id,full_name,nro_identificacion'])
                ->whereIn('id', $medicationIds)
                ->get()
                ->keyBy('id');

        return $dispatches->each(fn (FarmadocBranchDispatch $dispatch) => $dispatch->setRelation('logbookMedications', $medications));
    }

    /**
     * @return Collection<int, FarmadocBranchTransfer>
     */
    private static function transfers(int $branchId, int $productId): Collection
    {
        return FarmadocBranchTransfer::query()
            ->where(fn ($query) => $query->where('origin_branch_id', $branchId)->orWhere('destination_branch_id', $branchId))
            ->whereJsonContains('items', ['product_id' => $productId])
            ->latest('id')
            ->limit(self::MAX_RECORDS)
            ->get();
    }

    /**
     * @return Collection<int, FarmadocTransferOrder>
     */
    private static function transferOrders(int $branchId, int $productId): Collection
    {
        return FarmadocTransferOrder::query()
            ->where('destination_branch_id', $branchId)
            ->whereJsonContains('items', ['product_id' => $productId])
            ->latest('id')
            ->limit(self::MAX_RECORDS)
            ->get();
    }

    /**
     * @return Collection<int, FarmadocInventoryAdjustment>
     */
    private static function adjustments(int $branchId, int $productId): Collection
    {
        return FarmadocInventoryAdjustment::query()
            ->where('branch_id', $branchId)
            ->whereJsonContains('items', ['product_id' => $productId])
            ->latest('id')
            ->limit(self::MAX_RECORDS)
            ->get();
    }

    /**
     * @return Collection<int, TelemedicinePatientMedications>
     */
    private static function prescriptions(int $branchId, int $inventoryId): Collection
    {
        return TelemedicinePatientMedications::query()
            ->where('farmadoc_branch_id', $branchId)
            ->where('farmadoc_inventory_id', $inventoryId)
            ->with([
                'telemedicinePatient:id,full_name,nro_identificacion',
                'telemedicineDoctor:id,full_name',
                'telemedicineCase:id,code',
                'operationInventory',
            ])
            ->latest('id')
            ->limit(self::MAX_RECORDS)
            ->get();
    }

    /**
     * @return Collection<int, TelemedicineInventoryShortage>
     */
    private static function shortages(int $branchId, int $inventoryId, ?int $productId): Collection
    {
        return TelemedicineInventoryShortage::query()
            ->where('farmadoc_branch_id', $branchId)
            ->where(function ($query) use ($inventoryId, $productId): void {
                $query->where('farmadoc_inventory_id', $inventoryId);

                if ($productId !== null) {
                    $query->orWhere('farmadoc_product_id', $productId);
                }
            })
            ->latest('id')
            ->limit(self::MAX_RECORDS)
            ->get();
    }

    /**
     * Comprobantes cargados en las órdenes de los descuentos.
     *
     * @param  Collection<int, FarmadocBranchDispatch>  $dispatches
     * @return array<int, list<array{name: string, type: string|null, url: string|null, is_image: bool, uploaded_at: string|null, uploaded_by: string|null}>>
     */
    private static function proofsByOrder(Collection $dispatches): array
    {
        $out = [];

        foreach ($dispatches as $dispatch) {
            $order = $dispatch->operationServiceOrder;

            if (! $order instanceof OperationServiceOrder || isset($out[(int) $order->getKey()])) {
                continue;
            }

            $out[(int) $order->getKey()] = self::proofs($order->uploaded_documents);
        }

        return $out;
    }

    /**
     * @return list<array{name: string, type: string|null, url: string|null, is_image: bool, uploaded_at: string|null, uploaded_by: string|null}>
     */
    public static function proofs(mixed $documents): array
    {
        $out = [];

        foreach (is_array($documents) ? $documents : [] as $document) {
            if (! is_array($document) || ! is_string($document['file_path'] ?? null) || trim($document['file_path']) === '') {
                continue;
            }

            $path = ltrim(trim($document['file_path']), '/');

            // Nunca una ruta que se salga del disco.
            if (str_contains($path, '..')) {
                continue;
            }

            $types = array_values(array_filter((array) ($document['document_types'] ?? []), 'is_string'));
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            $out[] = [
                'name' => $types !== [] ? implode(', ', $types) : 'Documento',
                'type' => $extension !== '' ? strtoupper($extension) : null,
                'url' => self::url(fn (): string => Storage::url($path)),
                'is_image' => in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true),
                'uploaded_at' => self::parse(is_string($document['uploaded_at'] ?? null) ? $document['uploaded_at'] : null)?->format('d/m/Y h:i a'),
                'uploaded_by' => is_string($document['uploaded_by_name'] ?? null) ? $document['uploaded_by_name'] : null,
            ];
        }

        return $out;
    }

    /**
     * @param  list<string|null>  $candidates
     */
    private static function referenceMatches(string $reference, array $candidates): bool
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '' && str_contains($reference, trim($candidate))) {
                return true;
            }
        }

        return false;
    }

    private static function orderStatus(OperationServiceOrder $order): string
    {
        return mb_convert_case(mb_strtolower((string) $order->status), MB_CASE_TITLE);
    }

    /**
     * «api:INTEGRACORP-OPERACIONES · Ana Pérez» → «IntegraCorp · Ana Pérez».
     */
    private static function actor(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return preg_replace('/^api:INTEGRACORP[\w-]*/i', 'IntegraCorp', trim($value)) ?? $value;
    }

    /**
     * @param  callable(): string  $resolve
     */
    private static function url(callable $resolve): ?string
    {
        try {
            return $resolve();
        } catch (Throwable) {
            return null;
        }
    }

    public static function quantity(float $value): string
    {
        return number_format($value, fmod($value, 1.0) === 0.0 ? 0 : 2, ',', '.');
    }

    public static function signed(float $value): string
    {
        return ($value > 0 ? '+' : ($value < 0 ? '−' : '')).self::quantity(abs($value));
    }

    private static function parse(?string $value): ?Carbon
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    private static function date(string $value, string $format): string
    {
        return self::parse($value)?->format($format) ?? $value;
    }
}
