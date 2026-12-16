<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Filament\Operations\Resources\OperationCoordinationServices\Pages\ManageCoordinationServiceItems;
use App\Filament\Operations\Resources\OperationCoordinationServices\Pages\ViewOperationCoordinationService;
use App\Filament\Operations\Resources\OperationCoordinationServices\Schemas\OperationCoordinationServiceInfolist;
use App\Filament\Operations\Resources\OperationCoordinationServices\Tables\OperationCoordinationServicesTable;
use App\Filament\Operations\Resources\OperationServiceOrders\OperationServiceOrderResource;
use App\Filament\Operations\Resources\TelemedicinePatients\Actions\RegisterTpaRetailServicesAction;
use App\Http\Controllers\OperationServiceOrderController;
use App\Models\OperationCoordinationService;
use App\Models\OperationQuoteGenerator;
use App\Models\OperationServiceOrder;
use App\Models\Supplier;
use App\Models\TelemedicinePatientLab;
use App\Models\TelemedicinePatientMedications;
use App\Models\TelemedicinePatientSpecialty;
use App\Models\TelemedicinePatientStudy;
use App\Services\OperationQuoteGeneratorPdfService;
use App\Support\Telemedicine\TelemedicineCaseTdgReassignmentCoordination;
use App\Support\Telemedicine\TelemedicineMedicationCoverage;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

final class CoordinationServiceItemsManager
{
    /**
     * Relaciones de ítems clínicos que el cuadro de control precarga.
     *
     * @var list<string>
     */
    public const CLINICAL_ITEM_RELATIONS = [
        'telemedicinePatientMedications',
        'telemedicinePatientLabs',
        'telemedicinePatientStudies',
        'telemedicinePatientSpecialties',
    ];

    public static function coverageValue(?string $serviceOrderType, mixed $row): ?bool
    {
        if ($serviceOrderType === 'MEDICAMENTOS') {
            if ($row instanceof TelemedicinePatientMedications) {
                return TelemedicineMedicationCoverage::isCovered($row);
            }

            if (isset($row->operationInventory) && $row->operationInventory !== null && $row->operationInventory->is_covered !== null) {
                return (bool) $row->operationInventory->is_covered;
            }

            if (! filled($row->operation_inventory_id ?? null)) {
                return isset($row->is_covered) ? (bool) $row->is_covered : false;
            }

            return isset($row->is_covered) ? (bool) $row->is_covered : null;
        }

        if (isset($row->type) && is_string($row->type)) {
            return mb_strtoupper(trim($row->type)) === 'CUBIERTO';
        }

        return null;
    }

    public static function coverageLabel(?bool $isCovered): string
    {
        return match ($isCovered) {
            true => 'Cubierto',
            false => 'No cubierto',
            default => 'Sin dato',
        };
    }

    /**
     * Lee de la memoria de ítems de la pasada de render: la bandera `selectable`
     * no depende del estatus efectivo, así que no hace falta reconsultar.
     */
    public static function manageServiceActionIsDisabled(OperationCoordinationService $record): bool
    {
        return ! self::clinicalItemsWithEffectiveDisplayStatus($record)
            ->contains(fn (array $item): bool => (bool) ($item['selectable'] ?? false));
    }

    public static function isManagementItemSelectable(string $status): bool
    {
        return ! in_array(mb_strtoupper(trim($status)), ['EN GESTION', 'FINALIZADO'], true);
    }

    public static function coordinationIsManagedByTdg(OperationCoordinationService $record): bool
    {
        return mb_strtoupper(trim((string) $record->managed_by)) === 'TDG';
    }

    /**
     * Delega en la matriz de acceso por rol ({@see CoordinationServiceAccess::itemOwner()}):
     * un solo responsable por ítem, el mismo para medicamentos de inventario,
     * medicamentos manuales cubiertos, laboratorios, estudios y especialistas.
     */
    public static function coveredItemIsManageableByTdg(
        OperationCoordinationService $record,
        string $category,
        ?bool $coverage,
        bool $isCoveredWithoutInventory = false,
    ): bool {
        return CoordinationServiceAccess::itemIsManageableByUser(
            $record,
            $category,
            $coverage,
            isCoveredWithoutInventory: $isCoveredWithoutInventory,
        );
    }

    public static function hasManageServiceItems(OperationCoordinationService $record): bool
    {
        return self::associatedServiceItemsForManagement($record)->isNotEmpty();
    }

    public static function hasManageServiceSelectableItems(OperationCoordinationService $record): bool
    {
        return self::associatedServiceItemsForManagement($record)
            ->contains(fn (array $item): bool => $item['selectable']);
    }

    public static function isManagementItemKeySelectable(OperationCoordinationService $record, string $key): bool
    {
        $item = self::associatedServiceItemsForManagement($record)->firstWhere('key', $key);

        return is_array($item) && $item['selectable'];
    }

    /**
     * @return Collection<int, array{
     *     key: string,
     *     category: string,
     *     label: string,
     *     detail: string,
     *     coverage: bool|null,
     *     coverage_label: string,
     *     status: string,
     *     selectable: bool
     * }>
     */
    /**
     * Ítems clínicos ya resueltos, por coordinación y por pasada de render.
     *
     * En el cuadro de control cada fila resuelve estos ítems dos veces: una para
     * el color de la fila (`recordClasses`) y otra para la columna de ítems. La
     * tabla vacía esta caché en `modifyQueryUsing`, que corre una sola vez por
     * render, de modo que la memoria nunca sobrevive a una escritura.
     *
     * @var array<int, Collection<int, array<string, mixed>>>
     */
    private static array $clinicalItemsCache = [];

    /**
     * @var array<int, array<string, array<string, mixed>>>
     */
    private static array $serviceOrderLinksCache = [];

    /**
     * Vacía la memoria de ítems clínicos. La tabla la invoca al construir su
     * consulta; los flujos que crean órdenes o cotizaciones deben invocarla si
     * vuelven a pintar dentro de la misma petición.
     */
    public static function flushClinicalItemsCache(): void
    {
        self::$clinicalItemsCache = [];
        self::$serviceOrderLinksCache = [];
    }

    public static function associatedServiceItemsForManagement(OperationCoordinationService $record): Collection
    {
        TelemedicineCaseTdgReassignmentCoordination::ensureAmdManagementItem($record);
        RegisterTpaRetailServicesAction::ensureStandaloneManagementItem($record);

        return self::buildManagementItems(
            $record,
            $record->telemedicinePatientMedications()
                ->orderBy('id')
                ->with('operationInventory:id,is_covered')
                ->get(['id', 'medicine', 'indications', 'status', 'courtesy_status', 'is_covered', 'operation_inventory_id']),
            $record->telemedicinePatientLabs()
                ->orderBy('id')
                ->get(['id', 'laboratory', 'type', 'status', 'courtesy_status']),
            $record->telemedicinePatientStudies()
                ->orderBy('id')
                ->get(['id', 'study', 'type', 'status', 'courtesy_status']),
            $record->telemedicinePatientSpecialties()
                ->orderBy('id')
                ->get(['id', 'specialty', 'type', 'status', 'courtesy_status']),
        );
    }

    /**
     * Ítems de la coordinación armados con las relaciones que la consulta ya
     * precargó, o `null` si falta alguna.
     *
     * Es el camino del cuadro de control: una sola pasada de eager loading para
     * toda la página en lugar de cuatro consultas por fila. A diferencia de
     * `associatedServiceItemsForManagement()` nunca escribe: los `ensure*`
     * siembran el ítem al crear la coordinación, no al pintarla.
     *
     * @return Collection<int, array<string, mixed>>|null
     */
    public static function preloadedManagementItems(OperationCoordinationService $record): ?Collection
    {
        foreach (self::CLINICAL_ITEM_RELATIONS as $relation) {
            if (! $record->relationLoaded($relation)) {
                return null;
            }
        }

        return self::buildManagementItems(
            $record,
            $record->telemedicinePatientMedications->sortBy('id')->values(),
            $record->telemedicinePatientLabs->sortBy('id')->values(),
            $record->telemedicinePatientStudies->sortBy('id')->values(),
            $record->telemedicinePatientSpecialties->sortBy('id')->values(),
        );
    }

    /**
     * @param  Collection<int, TelemedicinePatientMedications>  $medications
     * @param  Collection<int, TelemedicinePatientLab>  $labs
     * @param  Collection<int, TelemedicinePatientStudy>  $studies
     * @param  Collection<int, TelemedicinePatientSpecialty>  $specialties
     * @return Collection<int, array<string, mixed>>
     */
    private static function buildManagementItems(
        OperationCoordinationService $record,
        Collection $medications,
        Collection $labs,
        Collection $studies,
        Collection $specialties,
    ): Collection {
        $items = collect();
        // Retail se cobra siempre: todos sus ítems van por cotización, aunque digan CUBIERTO.
        $isRetail = RetailServiceRegistration::isRetailCoordination($record);

        $medications
            ->each(function (TelemedicinePatientMedications $item) use ($items, $record, $isRetail): void {
                $coverage = $isRetail ? false : self::coverageValue('MEDICAMENTOS', $item);
                $isCoveredWithoutInventory = ! $isRetail && TelemedicineMedicationCoverage::isCoveredWithoutInventory($item);
                $items->push([
                    'key' => 'medication:'.$item->id,
                    'category' => 'Medicamento',
                    'label' => (string) ($item->medicine ?? 'Medicamento sin nombre'),
                    'detail' => (string) ($item->indications ?? '—'),
                    'coverage' => $coverage,
                    'coverage_label' => $isCoveredWithoutInventory
                        ? TelemedicineMedicationCoverage::coverageLabel($item)
                        : self::coverageLabel($coverage),
                    'status' => (string) ($item->status ?? '—'),
                    'courtesy_status' => CoordinationServiceCourtesy::itemIsCourtesy($item->courtesy_status ?? null)
                        ? CoordinationServiceCourtesy::STATUS
                        : null,
                    'selectable' => self::isManagementItemSelectable((string) ($item->status ?? ''))
                        && self::coveredItemIsManageableByTdg($record, 'Medicamento', $coverage, $isCoveredWithoutInventory),
                ]);
            });

        $labs
            ->each(function (TelemedicinePatientLab $item) use ($items, $record, $isRetail): void {
                $coverage = $isRetail ? false : self::coverageValue('LABORATORIOS', $item);
                $items->push([
                    'key' => 'lab:'.$item->id,
                    'category' => 'Laboratorio',
                    'label' => (string) ($item->laboratory ?? 'Laboratorio sin nombre'),
                    'detail' => (string) ($item->type ?? '—'),
                    'coverage' => $coverage,
                    'coverage_label' => self::coverageLabel($coverage),
                    'status' => (string) ($item->status ?? '—'),
                    'courtesy_status' => CoordinationServiceCourtesy::itemIsCourtesy($item->courtesy_status ?? null)
                        ? CoordinationServiceCourtesy::STATUS
                        : null,
                    'selectable' => self::isManagementItemSelectable((string) ($item->status ?? ''))
                        && self::coveredItemIsManageableByTdg($record, 'Laboratorio', $coverage),
                ]);
            });

        $studies
            ->each(function (TelemedicinePatientStudy $item) use ($items, $record, $isRetail): void {
                $coverage = $isRetail ? false : self::coverageValue('IMAGENOLOGIA', $item);
                $items->push([
                    'key' => 'study:'.$item->id,
                    'category' => 'Estudio',
                    'label' => (string) ($item->study ?? 'Estudio sin nombre'),
                    'detail' => (string) ($item->type ?? '—'),
                    'coverage' => $coverage,
                    'coverage_label' => self::coverageLabel($coverage),
                    'status' => (string) ($item->status ?? '—'),
                    'courtesy_status' => CoordinationServiceCourtesy::itemIsCourtesy($item->courtesy_status ?? null)
                        ? CoordinationServiceCourtesy::STATUS
                        : null,
                    'selectable' => self::isManagementItemSelectable((string) ($item->status ?? ''))
                        && self::coveredItemIsManageableByTdg($record, 'Estudio', $coverage),
                ]);
            });

        $specialties
            ->each(function (TelemedicinePatientSpecialty $item) use ($items, $record, $isRetail): void {
                $coverage = $isRetail ? false : self::coverageValue('ESPECIALISTA', $item);
                $isTpaStandaloneServiceItem = RegisterTpaRetailServicesAction::isTpaRetailStandaloneCoordination($record)
                    && trim((string) ($item->specialty ?? '')) === trim((string) $record->specific_service);

                $items->push([
                    'key' => 'specialty:'.$item->id,
                    'category' => $isTpaStandaloneServiceItem ? 'Servicio' : 'Especialista',
                    'label' => (string) ($item->specialty ?? ($isTpaStandaloneServiceItem ? 'Servicio sin nombre' : 'Especialidad sin nombre')),
                    'detail' => (string) ($item->type ?? '—'),
                    'coverage' => $coverage,
                    'coverage_label' => self::coverageLabel($coverage),
                    'status' => (string) ($item->status ?? '—'),
                    'courtesy_status' => CoordinationServiceCourtesy::itemIsCourtesy($item->courtesy_status ?? null)
                        ? CoordinationServiceCourtesy::STATUS
                        : null,
                    'selectable' => self::isManagementItemSelectable((string) ($item->status ?? ''))
                        && self::coveredItemIsManageableByTdg($record, $isTpaStandaloneServiceItem ? 'Servicio' : 'Especialista', $coverage),
                ]);
            });

        return $items;
    }

    public static function manageServiceItemsContextHeader(OperationCoordinationService $record): HtmlString
    {
        return new HtmlString(
            '<div class="fi-manage-service-context-panel">'
            .'<div class="fi-manage-service-context-body">'
            .'<p><span class="fi-manage-service-context-label">Paciente:</span> '.e($record->patient ?? '—').'</p>'
            .'<p><span class="fi-manage-service-context-label">Referencia:</span> '.e($record->reference_number ?? '—')
            .' · <span class="fi-manage-service-context-label">Servicio:</span> '.e($record->specific_service ?? $record->servicie ?? '—').'</p>'
            .'<p class="fi-manage-service-context-hint">Seleccione ítems pendientes. Los cubiertos habilitan orden de servicio; los no cubiertos requieren cotización.</p>'
            .'</div>'
            .'</div>'
        );
    }

    public static function manageServiceEmptyState(): HtmlString
    {
        return new HtmlString(
            '<div class="fi-manage-service-notice fi-manage-service-notice--empty px-6 py-8">'
            .'<p class="text-base font-semibold">No hay ítems pendientes por gestionar</p>'
            .'<p class="fi-manage-service-notice-sub">Todos los ítems asociados ya están en gestión o aún no se han registrado para esta coordinación.</p>'
            .'</div>'
        );
    }

    public static function manageServiceMixedTypesWarning(): HtmlString
    {
        return new HtmlString(
            '<div class="fi-manage-service-notice fi-manage-service-notice--amber">'
            .'<p class="font-semibold">Tipos de servicio mezclados</p>'
            .'<p class="mt-1 leading-relaxed opacity-90">Los ítems cubiertos seleccionados pertenecen a distintos tipos de servicio. Seleccione ítems del mismo tipo para crear una única orden de servicio.</p>'
            .'</div>'
        );
    }

    public static function manageServiceMixedQuoteTypesWarning(): HtmlString
    {
        return new HtmlString(
            '<div class="fi-manage-service-notice fi-manage-service-notice--amber">'
            .'<p class="font-semibold">Tipos de servicio mezclados en ítems no cubiertos</p>'
            .'<p class="mt-1 leading-relaxed opacity-90">Los ítems no cubiertos seleccionados pertenecen a distintos tipos de servicio. Seleccione ítems del mismo tipo para generar una única cotización.</p>'
            .'</div>'
        );
    }

    public static function manageServiceNonCoveredItemsNotice(): HtmlString
    {
        return new HtmlString(
            '<div class="fi-manage-service-notice fi-manage-service-notice--rose px-5">'
            .'<p class="font-semibold">Cotización obligatoria</p>'
            .'<p class="mt-1 leading-relaxed opacity-90">Debe registrar la cotización de los ítems no cubiertos seleccionados antes de confirmar la gestión.</p>'
            .'</div>'
        );
    }

    public static function manageServiceNonCoveredItemsTable(OperationCoordinationService $record, mixed $selectedKeys): HtmlString
    {
        return self::manageServiceSelectedItemsTable(
            $record,
            self::nonCoveredSelectedManagementItemKeys($record, $selectedKeys)
        );
    }

    public static function formatManageQuoteAmountPreview(?float $amount, string $currency = 'USD'): string
    {
        if ($amount === null) {
            return '—';
        }

        $prefix = $currency === 'VES' ? 'Bs. ' : 'US$ ';

        return $prefix.number_format($amount, 2, '.', ',');
    }

    public static function manageQuoteSummaryPanel(Get $get): HtmlString
    {
        return QuoteSummaryPanel::render(
            self::manageQuoteLineItemsState($get),
            OperationCoordinationServicesTable::decimalOrNull(self::manageQuoteFormFieldState($get, 'manage_quote_bcv_rate')),
        );
    }

    /**
     * La pregunta «¿Esta cotización genera factura?» aplica si lo NO CUBIERTO que se cotiza es de
     * un solo tipo facturable (medicamentos, laboratorios, estudios o especialistas).
     */
    public static function manageQuoteCanGenerateInvoice(OperationCoordinationService $record, Get $get): bool
    {
        $nonCovered = self::nonCoveredSelectedManagementItemKeys($record, $get('managed_service_item_keys'));

        if ($nonCovered === []) {
            return false;
        }

        return QuoteInvoiceFormFields::lineItemsAreInvoiceable(array_map(
            fn (string $key): array => ['key' => $key],
            $nonCovered,
        ));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $nonCoveredKeys
     */
    private static function manageQuoteInvoiceRequested(OperationCoordinationService $record, array $data, ?string $quoteType, array $nonCoveredKeys): bool
    {
        if (! (bool) ($data['manage_quote_generates_invoice'] ?? false) || ! MedicationInvoiceWizard::userCanInvoice()) {
            return false;
        }

        return QuoteInvoiceIssuer::supportsServiceType($quoteType)
            && QuoteInvoiceFormFields::lineItemsAreInvoiceable(array_map(fn (string $key): array => ['key' => $key], $nonCoveredKeys));
    }

    /**
     * Agrega a cada ítem su precio de venta (costo + % propio) y la marca de % por ítem.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    public static function withSalePrices(array $items, ?float $bcvRate): array
    {
        return array_values(array_map(function (array $item) use ($bcvRate): array {
            $percentage = QuoteLinePricing::percentage($item['profit_percentage'] ?? null);
            $sale = QuoteLinePricing::salePrice($item['unit_price_usd'] ?? null, $percentage);

            return array_merge($item, [
                'profit_percentage' => $percentage,
                'sale_price_usd' => $sale,
                'sale_price_ves' => ($sale !== null && $bcvRate !== null) ? round($sale * $bcvRate, 2) : null,
                QuoteLinePricing::ITEM_PRICING_FLAG => true,
            ]);
        }, $items));
    }

    public static function manageQuoteSummaryRow(string $label, string $value, string $tone): string
    {
        $toneClasses = match ($tone) {
            'amber' => 'border-amber-200/70 bg-amber-50/50 text-amber-950 dark:border-amber-500/20 dark:bg-amber-950/20 dark:text-amber-50',
            default => 'border-black/[0.05] bg-white/70 text-zinc-900 dark:border-white/[0.08] dark:bg-zinc-900/50 dark:text-zinc-50',
        };

        return '<div class="flex items-center justify-between gap-3 rounded-xl border px-3.5 py-2.5 '.$toneClasses.'">'
            .'<span class="text-xs font-medium opacity-80">'.e($label).'</span>'
            .'<span class="text-sm font-semibold tabular-nums">'.e($value).'</span>'
            .'</div>';
    }

    public static function manageQuoteSubtotal(mixed $costoDolares): ?float
    {
        $costo = OperationCoordinationServicesTable::decimalOrNull($costoDolares);

        if ($costo === null) {
            return null;
        }

        return round($costo, 2);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function manageQuoteLineItemsState(Get $get): array
    {
        foreach (['manage_quote_line_items', '../../manage_quote_line_items', '../../../manage_quote_line_items'] as $path) {
            $value = $get($path);

            if (is_array($value) && $value !== []) {
                return $value;
            }
        }

        return [];
    }

    public static function manageQuoteFormFieldState(Get $get, string $field): mixed
    {
        foreach (['', '../../', '../../../'] as $prefix) {
            $value = $get($prefix.$field);

            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return $get($field);
    }

    public static function manageQuoteAggregateSetPathPrefix(Get $get): string
    {
        $rateAtRoot = OperationCoordinationServicesTable::decimalOrNull($get('manage_quote_bcv_rate'));
        $rateAtFormSibling = OperationCoordinationServicesTable::decimalOrNull($get('../../manage_quote_bcv_rate'));

        if ($rateAtFormSibling !== null && $rateAtRoot === null) {
            return '../../';
        }

        return '';
    }

    public static function syncManageQuoteAggregates(Get $get, Set $set): void
    {
        $lineItems = self::manageQuoteLineItemsState($get);
        $subtotal = self::manageQuoteSubtotalFromLineItems($lineItems);
        $rate = OperationCoordinationServicesTable::decimalOrNull(self::manageQuoteFormFieldState($get, 'manage_quote_bcv_rate'));
        $prefix = self::manageQuoteAggregateSetPathPrefix($get);

        $set($prefix.'manage_quote_costo_dolares', $subtotal);
        $set(
            $prefix.'manage_quote_costo_bolivares',
            ($subtotal !== null && $rate !== null) ? round($subtotal * $rate, 2) : null
        );
    }

    public static function ensureManageQuoteLineItemsPopulated(
        OperationCoordinationService $record,
        Get $get,
        Set $set,
        mixed $state
    ): void {
        $existing = is_array($state) ? $state : [];
        $expected = self::buildManageQuoteLineItemsDefault(
            $record,
            $get('managed_service_item_keys'),
            $existing,
            (bool) $get('register_unregistered_provider'),
            self::manageQuoteInventoryInvoiceKeys($record, $get),
        );

        if ($expected === [] && $existing === []) {
            return;
        }

        $existingKeys = array_values(array_map(
            fn (array $row): string => (string) ($row['key'] ?? ''),
            $existing
        ));
        $expectedKeys = array_values(array_map(
            fn (array $row): string => (string) ($row['key'] ?? ''),
            $expected
        ));

        if ($existingKeys !== $expectedKeys) {
            $set('manage_quote_line_items', $expected);
            self::syncManageQuoteAggregates($get, $set);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $lineItems
     */
    public static function manageQuoteSubtotalFromLineItems(array $lineItems): ?float
    {
        if ($lineItems === []) {
            return null;
        }

        $sum = 0.0;
        $hasPrice = false;

        foreach ($lineItems as $lineItem) {
            $lineCost = is_array($lineItem) ? QuoteLinePricing::lineCost($lineItem) : null;

            if ($lineCost === null) {
                continue;
            }

            $hasPrice = true;
            $sum += $lineCost;
        }

        if (! $hasPrice) {
            return null;
        }

        return round($sum, 2);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    public static function sumItemsUnitPriceUsd(array $items): ?float
    {
        $sum = 0.0;
        $hasPrice = false;

        foreach ($items as $item) {
            $lineCost = is_array($item) ? QuoteLinePricing::lineCost($item) : null;

            if ($lineCost === null) {
                continue;
            }

            $hasPrice = true;
            $sum += $lineCost;
        }

        return $hasPrice ? round($sum, 2) : null;
    }

    /**
     * @param  array<int, string>  $selectedKeys
     * @param  array<int, array<string, mixed>>  $existingLineItems
     * @return array<int, array<string, mixed>>
     */
    public static function buildManageQuoteLineItemsDefault(
        OperationCoordinationService $record,
        mixed $selectedKeys,
        array $existingLineItems = [],
        bool $registerUnregisteredProvider = false,
        array $excludedKeys = [],
    ): array {
        $quoteKeys = array_values(array_diff(
            self::quoteSelectedManagementItemKeys($record, $selectedKeys, $registerUnregisteredProvider),
            $excludedKeys,
        ));
        $existingByKey = collect($existingLineItems)
            ->filter(fn (mixed $row): bool => is_array($row) && filled($row['key'] ?? null))
            ->keyBy(fn (array $row): string => (string) $row['key']);

        return self::associatedServiceItemsForManagement($record)
            ->filter(fn (array $item): bool => in_array($item['key'], $quoteKeys, true))
            ->map(function (array $item) use ($existingByKey): array {
                $existing = $existingByKey->get($item['key']);
                $unitUsd = OperationCoordinationServicesTable::decimalOrNull($existing['unit_price_usd'] ?? null);

                return [
                    'key' => $item['key'],
                    'category' => $item['category'],
                    'label' => $item['label'],
                    'detail' => $item['detail'],
                    // La cantidad la escribe el analista (solo medicamentos): nunca se precarga.
                    QuoteLinePricing::QUANTITY_KEY => QuoteLinePricing::quantityApplies($item['key'])
                        ? QuoteLinePricing::parseQuantity($existing[QuoteLinePricing::QUANTITY_KEY] ?? null)
                        : 1,
                    'unit_price_usd' => $unitUsd,
                    'unit_price_ves' => OperationCoordinationServicesTable::decimalOrNull($existing['unit_price_ves'] ?? null),
                    // El analista puede vaciar el % a propósito: solo se precarga en una fila nueva.
                    'profit_percentage' => is_array($existing) && array_key_exists('profit_percentage', $existing)
                        ? QuoteLinePricing::percentage($existing['profit_percentage'])
                        : QuoteLinePricing::defaultPercentage((string) $item['key'], (string) $item['label']),
                ];
            })
            ->values()
            ->all();
    }

    public static function manageQuoteTotal(mixed $subtotalUsd, mixed $porcentajeGanancia): ?float
    {
        $subtotal = OperationCoordinationServicesTable::decimalOrNull($subtotalUsd);

        if ($subtotal === null) {
            return null;
        }

        $porcentaje = OperationCoordinationServicesTable::decimalOrNull($porcentajeGanancia) ?? 0.0;

        return round($subtotal + ($subtotal * $porcentaje / 100), 2);
    }

    public static function managementCategoryBadgeClass(string $category): string
    {
        return match ($category) {
            'Medicamento' => 'fi-manage-service-badge fi-manage-service-badge--medicamento',
            'Laboratorio' => 'fi-manage-service-badge fi-manage-service-badge--laboratorio',
            'Estudio' => 'fi-manage-service-badge fi-manage-service-badge--estudio',
            'Especialista' => 'fi-manage-service-badge fi-manage-service-badge--especialista',
            'Servicio' => 'fi-manage-service-badge fi-manage-service-badge--especialista',
            default => 'fi-manage-service-badge fi-manage-service-badge--default',
        };
    }

    public static function managementCoverageBadgeClass(?bool $coverage): string
    {
        return match ($coverage) {
            true => 'fi-manage-service-badge fi-manage-service-badge--covered',
            false => 'fi-manage-service-badge fi-manage-service-badge--not-covered',
            default => 'fi-manage-service-badge fi-manage-service-badge--default',
        };
    }

    public static function managementStatusBadgeClass(string $status): string
    {
        $normalized = mb_strtoupper(trim($status));

        return match ($normalized) {
            'FINALIZADO' => 'fi-manage-service-badge fi-manage-service-badge--status-done',
            'PENDIENTE' => 'fi-manage-service-badge fi-manage-service-badge--status-pending',
            'EN GESTION' => 'fi-manage-service-badge fi-manage-service-badge--status-progress',
            'CANCELADA', 'CANCELADO' => 'fi-manage-service-badge fi-manage-service-badge--status-pending',
            'CADUCADA' => 'fi-manage-service-badge fi-manage-service-badge--status-default',
            default => 'fi-manage-service-badge fi-manage-service-badge--status-default',
        };
    }

    /**
     * @param  Collection<int, array{key: string, category: string, label: string, detail: string, coverage: bool|null, coverage_label: string, status: string, selectable: bool}>  $items
     */
    public static function renderManagementItemsTable(Collection $items, bool $includeStatus = true): HtmlString
    {
        if ($items->isEmpty()) {
            return new HtmlString(
                '<div class="fi-manage-service-items-table--empty">'
                .'No hay ítems para mostrar.'
                .'</div>'
            );
        }

        $rows = $items->map(function (array $item) use ($includeStatus): string {
            $categoryClass = self::managementCategoryBadgeClass($item['category']);
            $coverageClass = self::managementCoverageBadgeClass($item['coverage']);
            $statusClass = self::managementStatusBadgeClass($item['status']);
            $isCourtesy = CoordinationServiceCourtesy::itemIsCourtesy($item['courtesy_status'] ?? null);

            $row = '<tr>'
                .'<td><span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide ring-1 ring-inset '.$categoryClass.'">'.e($item['category']).'</span></td>'
                .'<td class="fi-manage-service-items-table-item">'.e($item['label'])
                .($isCourtesy
                    ? ' <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-emerald-800 bg-emerald-100 ring-1 ring-inset ring-emerald-600/20 dark:bg-emerald-500/20 dark:text-emerald-200">CORTESÍA</span>'
                    : '')
                .'</td>'
                .'<td>'.e($item['detail']).'</td>'
                .'<td><span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset '.$coverageClass.'">'.e($item['coverage_label']).'</span></td>';

            if ($includeStatus) {
                $row .= '<td><span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset '.$statusClass.'">'.e($item['status']).'</span></td>';
            }

            return $row.'</tr>';
        })->implode('');

        $statusHeader = $includeStatus
            ? '<th>Estatus</th>'
            : '';

        return new HtmlString(
            '<div class="fi-manage-service-items-table">'
            .'<div class="overflow-x-auto">'
            .'<table><thead><tr>'
            .'<th>Tipo</th>'
            .'<th>Ítem</th>'
            .'<th>Descripción</th>'
            .'<th>Cobertura</th>'
            .$statusHeader
            .'</tr></thead>'
            .'<tbody>'.$rows.'</tbody>'
            .'</table>'
            .'</div>'
            .'</div>'
        );
    }

    public static function manageServiceItemOptions(OperationCoordinationService $record): array
    {
        return self::associatedServiceItemsForManagement($record)
            ->mapWithKeys(fn (array $item): array => [$item['key'] => $item['category'].': '.$item['label']])
            ->all();
    }

    /**
     * @return array<string, string|HtmlString>
     */
    public static function manageServiceItemDescriptions(OperationCoordinationService $record): array
    {
        $showInventory = MedicationInvoiceWizard::userCanSeeInventoryAvailability();

        return self::associatedServiceItemsForManagement($record)
            ->mapWithKeys(function (array $item) use ($showInventory, $record): array {
                $text = $item['category'].': '.$item['label'].' · '.$item['coverage_label'].' · '.$item['status']
                    .(CoordinationServiceCourtesy::itemIsCourtesy($item['courtesy_status'] ?? null) ? ' · CORTESÍA' : '')
                    .($item['selectable'] ? '' : ' · No disponible para gestión');

                $kind = ClinicalServiceCatalog::kindFromKey((string) $item['key']);

                if ($showInventory && $item['selectable'] && $item['coverage'] === false && ClinicalServiceCatalog::isServiceKind($kind)) {
                    return [$item['key'] => new HtmlString(e($text).' '.MedicationInvoiceWizard::catalogPriceBadge((string) $kind, (string) $item['label']))];
                }

                if (! $showInventory || ! $item['selectable'] || MedicationInvoiceWizard::medicationIdFromKey((string) $item['key']) === 0) {
                    return [$item['key'] => $text];
                }

                // Recetado desde el Inventario TDG: existencia de su sucursal en Farmadoc, no del inventario local.
                $badge = FarmadocMedicationAvailability::badge($record, MedicationInvoiceWizard::medicationIdFromKey((string) $item['key']))
                    ?? MedicationInvoiceWizard::inventoryAvailabilityBadge((string) $item['label']);

                return [$item['key'] => new HtmlString(e($text).' '.$badge)];
            })
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public static function manageServiceSelectableOptions(OperationCoordinationService $record): array
    {
        return self::associatedServiceItemsForManagement($record)
            ->filter(fn (array $item): bool => $item['selectable'])
            ->mapWithKeys(fn (array $item): array => [$item['key'] => $item['category'].': '.$item['label']])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public static function manageServiceSelectableDescriptions(OperationCoordinationService $record): array
    {
        return self::associatedServiceItemsForManagement($record)
            ->filter(fn (array $item): bool => $item['selectable'])
            ->mapWithKeys(fn (array $item): array => [
                $item['key'] => $item['category'].': '.$item['label'].' · '.$item['coverage_label'].' · '.$item['status']
                    .(CoordinationServiceCourtesy::itemIsCourtesy($item['courtesy_status'] ?? null) ? ' · CORTESÍA' : ''),
            ])
            ->all();
    }

    public static function associatedServiceItemsOverviewTable(OperationCoordinationService $record): HtmlString
    {
        return self::renderManagementItemsTable(self::associatedServiceItemsForManagement($record));
    }

    public static function clinicalItemCategoryAbbrev(string $category): string
    {
        return match ($category) {
            'Medicamento' => 'MED',
            'Laboratorio' => 'LAB',
            'Estudio' => 'IMG',
            'Especialista' => 'ESP',
            default => 'SRV',
        };
    }

    public static function clinicalItemCoverageAbbrev(?bool $coverage): string
    {
        return match ($coverage) {
            true => 'CUB',
            false => 'NC',
            default => '—',
        };
    }

    public static function clinicalItemStatusAbbrev(string $status): string
    {
        return match (mb_strtoupper(trim($status))) {
            'PENDIENTE' => 'PEND',
            'EN GESTION' => 'GEST',
            'FINALIZADO' => 'FIN',
            'CANCELADA', 'CANCELADO' => 'CAN',
            'CADUCADA' => 'CAD',
            default => mb_strlen(trim($status)) > 6
                ? mb_strtoupper(mb_substr(trim($status), 0, 4))
                : mb_strtoupper(trim($status)),
        };
    }

    public static function clinicalItemStatusToneClass(string $status): string
    {
        return match (mb_strtoupper(trim($status))) {
            'PENDIENTE' => 'text-rose-700 dark:text-rose-300',
            'EN GESTION' => 'text-amber-700 dark:text-amber-300',
            'FINALIZADO' => 'text-emerald-700 dark:text-emerald-300',
            'CANCELADA', 'CANCELADO' => 'text-rose-700 dark:text-rose-300',
            'CADUCADA' => 'text-gray-600 dark:text-gray-400',
            default => 'text-gray-600 dark:text-gray-300',
        };
    }

    public static function clinicalCategoryToServiceType(string $category): string
    {
        return match ($category) {
            'Medicamento' => 'MEDICAMENTOS',
            'Laboratorio' => 'LABORATORIOS',
            'Estudio' => 'IMAGENOLOGIA',
            'Especialista' => 'ESPECIALISTA',
            default => 'OTRO',
        };
    }

    public static function clinicalItemServiceOrderKey(string $category, string $label): string
    {
        return self::clinicalCategoryToServiceType($category).'|'.mb_strtoupper(trim($label));
    }

    /**
     * @param  Collection<int, array{status: string}>  $items
     */
    public static function clinicalItemsCollectionAllClosed(Collection $items): bool
    {
        if ($items->isEmpty()) {
            return false;
        }

        $closedStatuses = array_map(
            static fn (string $status): string => mb_strtoupper(trim($status)),
            self::closedItemStatuses()
        );

        return $items->every(
            fn (array $item): bool => in_array(mb_strtoupper(trim($item['status'])), $closedStatuses, true)
        );
    }

    /**
     * @return Collection<int, array{key: string, category: string, label: string, detail: string, coverage: bool|null, coverage_label: string, status: string, selectable: bool}>
     */
    public static function clinicalItemsWithEffectiveDisplayStatus(OperationCoordinationService $record): Collection
    {
        $cacheKey = $record->exists ? (int) $record->getKey() : null;

        if ($cacheKey !== null && array_key_exists($cacheKey, self::$clinicalItemsCache)) {
            return self::$clinicalItemsCache[$cacheKey];
        }

        $items = self::resolveClinicalItemsWithEffectiveDisplayStatus($record);

        if ($cacheKey !== null) {
            self::$clinicalItemsCache[$cacheKey] = $items;
        }

        return $items;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private static function resolveClinicalItemsWithEffectiveDisplayStatus(OperationCoordinationService $record): Collection
    {
        $orderLinks = self::serviceOrderLinksByClinicalItemKey($record);
        $items = self::preloadedManagementItems($record)
            ?? self::associatedServiceItemsForManagement($record);

        return $items
            ->map(function (array $item) use ($orderLinks): array {
                $orderKey = self::clinicalItemServiceOrderKey($item['category'], (string) $item['label']);
                $orderLink = $orderLinks[$orderKey] ?? null;
                $item['status'] = self::effectiveClinicalItemDisplayStatus($item, is_array($orderLink) ? $orderLink : null);

                return $item;
            });
    }

    /**
     * @param  Collection<int, array{status: string}>  $items
     * @return array{PENDIENTE: int, EN GESTION: int, CANCELADA: int, FINALIZADO: int, CADUCADA: int}
     */
    public static function clinicalItemsStatusCounts(Collection $items): array
    {
        $counts = [
            'PENDIENTE' => 0,
            'EN GESTION' => 0,
            'CANCELADA' => 0,
            'FINALIZADO' => 0,
            'CADUCADA' => 0,
        ];

        foreach ($items as $item) {
            $status = mb_strtoupper(trim((string) ($item['status'] ?? '')));
            $normalized = match ($status) {
                'CANCELADO' => 'CANCELADA',
                default => $status,
            };

            if (array_key_exists($normalized, $counts)) {
                $counts[$normalized]++;
            }
        }

        return $counts;
    }

    public static function clinicalItemStatusCounterLabel(string $status, int $count): string
    {
        return match ($status) {
            'PENDIENTE' => $count === 1 ? '1 PENDIENTE' : $count.' PENDIENTES',
            'EN GESTION' => $count === 1 ? '1 EN GESTIÓN' : $count.' EN GESTIÓN',
            'CANCELADA' => $count === 1 ? '1 CANCELADO' : $count.' CANCELADOS',
            'FINALIZADO' => $count === 1 ? '1 FINALIZADO' : $count.' FINALIZADOS',
            'CADUCADA' => $count === 1 ? '1 CADUCADA' : $count.' CADUCADAS',
            default => $count.' '.$status,
        };
    }

    /**
     * @return array{bg: string, shadow: string}
     */
    public static function clinicalItemStatusCounterPillStyle(string $status): array
    {
        return match ($status) {
            'EN GESTION' => [
                'bg' => '#ffc107',
                'shadow' => '0 4px 12px rgba(255, 193, 7, 0.35)',
            ],
            'CANCELADA' => [
                'bg' => '#ff3b30',
                'shadow' => '0 4px 12px rgba(255, 59, 48, 0.35)',
            ],
            'FINALIZADO' => [
                'bg' => '#28cd41',
                'shadow' => '0 4px 12px rgba(40, 205, 65, 0.35)',
            ],
            'PENDIENTE' => [
                'bg' => '#ffcc00',
                'shadow' => '0 4px 12px rgba(255, 204, 0, 0.35)',
            ],
            'CADUCADA' => [
                'bg' => '#8e8e93',
                'shadow' => '0 4px 12px rgba(142, 142, 147, 0.35)',
            ],
            default => [
                'bg' => '#8e8e93',
                'shadow' => '0 4px 12px rgba(142, 142, 147, 0.35)',
            ],
        };
    }

    /**
     * @param  Collection<int, array{status: string}>  $items
     */
    public static function renderClinicalItemsStatusCounterPills(Collection $items): string
    {
        if ($items->isEmpty()) {
            return '';
        }

        $counts = self::clinicalItemsStatusCounts($items);
        $pills = [];

        foreach (['PENDIENTE', 'EN GESTION', 'CANCELADA', 'FINALIZADO', 'CADUCADA'] as $status) {
            $count = $counts[$status] ?? 0;

            if ($count === 0) {
                continue;
            }

            $style = self::clinicalItemStatusCounterPillStyle($status);
            $label = self::clinicalItemStatusCounterLabel($status, $count);

            $pills[] = '<span style="background:linear-gradient(180deg,'.$style['bg'].' 0%,'.$style['bg'].' 100%);color:#ffffff;padding:4px 12px;border-radius:9999px;font-size:.7rem;font-weight:800;letter-spacing:.02em;line-height:1.25;display:inline-flex;align-items:center;gap:5px;box-shadow:'.$style['shadow'].',inset 0 1px 0 rgba(255,255,255,.25);border:1px solid rgba(255,255,255,.24);">'
                .'<span style="font-size:8px;opacity:.95;">●</span> '.e($label)
                .'</span>';
        }

        if ($pills === []) {
            return '';
        }

        return '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;">'.implode('', $pills).'</div>';
    }

    /**
     * @param  Collection<int, array{status: string}>  $items
     */
    public static function clinicalItemsCompactHeaderSummary(Collection $items): ?string
    {
        if ($items->isEmpty() || self::clinicalItemsCollectionAllClosed($items)) {
            return null;
        }

        $counts = self::clinicalItemsStatusCounts($items);
        $parts = [];

        if ($counts['PENDIENTE'] > 0) {
            $pendingLabel = $counts['PENDIENTE'] === 1 ? 'PENDIENTE' : 'PENDIENTES';
            $parts[] = '<span class="font-semibold text-rose-700 dark:text-rose-300">'.$counts['PENDIENTE'].' '.$pendingLabel.'</span>';
        }

        if ($counts['EN GESTION'] > 0) {
            $parts[] = '<span class="font-semibold text-amber-700 dark:text-amber-300">'.$counts['EN GESTION'].' EN GESTIÓN</span>';
        }

        if ($counts['CANCELADA'] > 0) {
            $cancelLabel = $counts['CANCELADA'] === 1 ? 'CANCELADO' : 'CANCELADOS';
            $parts[] = '<span class="font-semibold text-red-700 dark:text-red-300">'.$counts['CANCELADA'].' '.$cancelLabel.'</span>';
        }

        if ($counts['FINALIZADO'] > 0) {
            $finalizedLabel = $counts['FINALIZADO'] === 1 ? 'FINALIZADO' : 'FINALIZADOS';
            $parts[] = '<span class="font-semibold text-emerald-700 dark:text-emerald-300">'.$counts['FINALIZADO'].' '.$finalizedLabel.'</span>';
        }

        if ($counts['CADUCADA'] > 0) {
            $expiredLabel = $counts['CADUCADA'] === 1 ? 'CADUCADA' : 'CADUCADAS';
            $parts[] = '<span class="font-semibold text-gray-600 dark:text-gray-300">'.$counts['CADUCADA'].' '.$expiredLabel.'</span>';
        }

        if ($parts === []) {
            return null;
        }

        return implode(' <span class="text-gray-400 dark:text-gray-500">·</span> ', $parts);
    }

    /**
     * @param  array{id?: int, order_number?: string, status?: string, url?: string}|null  $orderLink
     */
    public static function effectiveClinicalItemDisplayStatus(array $item, ?array $orderLink): string
    {
        $itemStatus = mb_strtoupper(trim((string) ($item['status'] ?? '')));
        $orderStatus = is_array($orderLink)
            ? mb_strtoupper(trim((string) ($orderLink['status'] ?? '')))
            : '';

        if ($itemStatus !== 'EN GESTION' || $orderStatus === '') {
            return $itemStatus;
        }

        return match ($orderStatus) {
            'CANCELADA', 'CANCELADO' => 'CANCELADA',
            'CADUCADA' => 'CADUCADA',
            'FINALIZADO' => 'FINALIZADO',
            default => $itemStatus,
        };
    }

    /**
     * @param  array<string, array{id: int, order_number: string, status: string, url: string}>|null  $orderLinks
     */
    public static function effectiveDisplayStatusForClinicalItem(
        OperationCoordinationService $record,
        string $category,
        string $label,
        string $rawStatus,
        ?array $orderLinks = null,
    ): string {
        $orderLinks ??= self::serviceOrderLinksByClinicalItemKey($record);
        $orderKey = self::clinicalItemServiceOrderKey($category, $label);
        $orderLink = $orderLinks[$orderKey] ?? null;

        return self::effectiveClinicalItemDisplayStatus(
            ['status' => $rawStatus],
            is_array($orderLink) ? $orderLink : null,
        );
    }

    /**
     * @return array<string, array{id: int, order_number: string, status: string, url: string}>
     */
    public static function serviceOrderLinksByClinicalItemKey(OperationCoordinationService $record): array
    {
        $cacheKey = $record->exists ? (int) $record->getKey() : null;

        if ($cacheKey !== null && array_key_exists($cacheKey, self::$serviceOrderLinksCache)) {
            return self::$serviceOrderLinksCache[$cacheKey];
        }

        $map = self::resolveServiceOrderLinksByClinicalItemKey($record);

        if ($cacheKey !== null) {
            self::$serviceOrderLinksCache[$cacheKey] = $map;
        }

        return $map;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function resolveServiceOrderLinksByClinicalItemKey(OperationCoordinationService $record): array
    {
        $map = [];

        $orders = $record->relationLoaded('operationServiceOrders')
            ? $record->operationServiceOrders->sortByDesc('id')->values()
            : OperationServiceOrder::query()
                ->where('operation_coordination_service_id', $record->id)
                ->with(['operationServiceOrderItems:id,operation_service_order_id,item_name,category'])
                ->orderByDesc('id')
                ->get(['id', 'order_number', 'status']);

        $orders
            ->each(function (OperationServiceOrder $order) use (&$map): void {
                foreach ($order->operationServiceOrderItems as $orderItem) {
                    $serviceType = mb_strtoupper(trim((string) ($orderItem->category ?? '')));
                    $name = mb_strtoupper(trim((string) ($orderItem->item_name ?? '')));

                    if ($name === '' || $serviceType === '') {
                        continue;
                    }

                    $key = $serviceType.'|'.$name;

                    if (isset($map[$key])) {
                        continue;
                    }

                    $map[$key] = [
                        'id' => (int) $order->id,
                        'order_number' => (string) ($order->order_number ?? ''),
                        'status' => mb_strtoupper(trim((string) ($order->status ?? ''))),
                        'url' => OperationServiceOrderResource::getUrl('view', ['record' => $order->id]),
                    ];
                }
            });

        return $map;
    }

    /**
     * @return list<string>
     */
    public static function closedItemStatuses(): array
    {
        return [
            'FINALIZADO',
            'CANCELADO',
            'CANCELADA',
            'CADUCADA',
        ];
    }

    public static function coordinationClosedRowClasses(): string
    {
        return 'border-l-4 border-gray-400 bg-gray-100/90 dark:border-gray-500 dark:bg-gray-900/50';
    }

    public static function allAssociatedItemsAreClosed(OperationCoordinationService $record): bool
    {
        return self::clinicalItemsCollectionAllClosed(self::clinicalItemsWithEffectiveDisplayStatus($record));
    }

    /**
     * @param  array{key?: string, selectable?: bool}  $item
     */
    public static function clinicalItemPendingManageLinkHtml(
        string $displayStatus,
        array $item,
        string $manageServiceUrl,
        bool $canShowManageLink,
    ): string {
        if (! $canShowManageLink || mb_strtoupper(trim($displayStatus)) !== 'PENDIENTE' || ! ($item['selectable'] ?? false)) {
            return '';
        }

        return '<a href="'.e($manageServiceUrl).'" '
            .'class="fi-coordination-clinical-item-manage-link" '
            .'title="Gestionar servicio" '
            .'aria-label="Gestionar servicio" '
            .'onclick="event.stopPropagation();">'
            .'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="size-3.5" aria-hidden="true">'
            .'<path fill-rule="evenodd" d="M4.5 2A1.5 1.5 0 0 0 3 3.5v13A1.5 1.5 0 0 0 4.5 18h11a1.5 1.5 0 0 0 1.5-1.5V7.621a1.5 1.5 0 0 0-.44-1.06l-4.5-4.5A1.5 1.5 0 0 0 11.378 2H4.5Zm5.75 4.5a.75.75 0 0 0-1.5 0v3.59L7.47 9.28a.75.75 0 0 0-1.06 1.06l2.25 2.25a.75.75 0 0 0 1.06 0l2.25-2.25a.75.75 0 0 0-1.06-1.06l-1.28 1.28V6.5Z" clip-rule="evenodd" />'
            .'</svg>'
            .'</a>';
    }

    public static function renderCoordinationClinicalItemsCompactList(OperationCoordinationService $record): HtmlString
    {
        $itemsForDisplay = self::clinicalItemsWithEffectiveDisplayStatus($record)
            ->sortBy(fn (array $item): int => match (mb_strtoupper(trim($item['status']))) {
                'PENDIENTE' => 0,
                'EN GESTION' => 1,
                'FINALIZADO' => 3,
                default => 2,
            })
            ->values();

        if ($itemsForDisplay->isEmpty()) {
            return new HtmlString(
                '<span class="text-[10px] text-gray-500 dark:text-gray-400">Sin ítems</span>'
            );
        }

        $orderLinks = self::serviceOrderLinksByClinicalItemKey($record);
        $quoteLinks = CoordinationServiceQuoteManager::quoteLinksByClinicalItemKey($record);
        $headerSummary = self::clinicalItemsCompactHeaderSummary($itemsForDisplay);

        $manageServiceUrl = ManageCoordinationServiceItems::getUrl(['record' => $record]);
        $associatedItemsUrl = self::associatedItemsTabUrl($record);
        /*
         * `$itemsForDisplay` ya trae la bandera `selectable` de cada ítem, así que
         * no hace falta volver a preguntar a la base por fila.
         */
        $canShowManageLink = $itemsForDisplay->contains(fn (array $item): bool => (bool) ($item['selectable'] ?? false))
            && ! in_array('ATENMEDI', Auth::user()?->departament ?? [], true);

        $rows = $itemsForDisplay->map(function (array $item) use ($orderLinks, $quoteLinks, $manageServiceUrl, $canShowManageLink, $associatedItemsUrl): string {
            $categoryAbbrev = self::clinicalItemCategoryAbbrev($item['category']);
            $categoryClass = self::managementCategoryBadgeClass($item['category']);
            $coverageAbbrev = self::clinicalItemCoverageAbbrev($item['coverage']);
            $coverageClass = self::managementCoverageBadgeClass($item['coverage']);
            $displayStatus = (string) $item['status'];
            $statusAbbrev = self::clinicalItemStatusAbbrev($displayStatus);
            $statusClass = self::managementStatusBadgeClass($displayStatus);
            $label = (string) $item['label'];
            $itemToneClass = match (mb_strtoupper(trim($displayStatus))) {
                'PENDIENTE' => 'fi-coordination-clinical-item--pending',
                'EN GESTION' => 'fi-coordination-clinical-item--progress',
                'FINALIZADO' => 'fi-coordination-clinical-item--done',
                'CANCELADA', 'CANCELADO', 'CADUCADA' => 'fi-coordination-clinical-item--closed',
                default => '',
            };
            $orderKey = self::clinicalItemServiceOrderKey($item['category'], $label);
            $orderLink = $orderLinks[$orderKey] ?? null;
            $orderNumber = is_array($orderLink) ? trim((string) ($orderLink['order_number'] ?? '')) : '';
            $orderStatus = is_array($orderLink) ? mb_strtoupper(trim((string) ($orderLink['status'] ?? ''))) : '';
            $quoteLink = $quoteLinks[(string) ($item['key'] ?? '')] ?? null;
            $quoteNumber = is_array($quoteLink) ? trim((string) ($quoteLink['quote_number'] ?? '')) : '';

            // Una orden anulada, cancelada o caducada no tapa la cotización pendiente del
            // ítem: lo vigente es la cotización, que es por donde sigue el analista.
            $orderIsClosedUnfinished = in_array($orderStatus, SupplierServiceOrderBuckets::CLOSED_UNFINISHED_STATUSES, true);
            $showOrderLink = $orderNumber !== '' && is_array($orderLink) && ! ($orderIsClosedUnfinished && $quoteNumber !== '');

            $referenceHtml = '';
            if ($showOrderLink) {
                $referenceHtml = '<a href="'.e((string) $orderLink['url']).'" '
                    .'class="fi-coordination-clinical-item-order-link" '
                    .'title="Ver orden '.e($orderNumber).($orderIsClosedUnfinished ? ' ('.e($orderStatus).')' : '').'" '
                    .'onclick="event.stopPropagation();">'
                    .e($orderNumber)
                    .'</a>';
            } else {
                if ($quoteNumber !== '' && is_array($quoteLink)) {
                    $referenceHtml = '<a href="'.e((string) $quoteLink['url']).'" '
                        .'class="fi-coordination-clinical-item-quote-link" '
                        .'title="Aprobar cotización '.e($quoteNumber).'" '
                        .'onclick="event.stopPropagation();">'
                        .e($quoteNumber)
                        .'</a>';
                }
            }

            $manageLinkHtml = self::clinicalItemPendingManageLinkHtml(
                $displayStatus,
                $item,
                $manageServiceUrl,
                $canShowManageLink,
            );

            $tooltip = $label.' · '.$item['coverage_label'].' · '.$displayStatus;
            $isCourtesy = CoordinationServiceCourtesy::itemIsCourtesy($item['courtesy_status'] ?? null);
            if ($isCourtesy) {
                $tooltip .= ' · CORTESÍA';
            }
            if ($orderNumber !== '') {
                $tooltip .= ' · '.$orderNumber;
            } else {
                $quoteLink = $quoteLinks[(string) ($item['key'] ?? '')] ?? null;
                $quoteNumber = is_array($quoteLink) ? trim((string) ($quoteLink['quote_number'] ?? '')) : '';
                if ($quoteNumber !== '') {
                    $tooltip .= ' · '.$quoteNumber;
                }
            }

            return '<li class="fi-coordination-clinical-item '.$itemToneClass.'" title="'.e($tooltip).'">'
                .'<span class="fi-coordination-clinical-item__lead">'
                .'<span class="fi-coordination-clinical-item__category">'
                .'<span class="'.$categoryClass.'">'.e($categoryAbbrev).'</span>'
                .'</span>'
                .'<span class="fi-coordination-clinical-item__label">'
                .'<a href="'.e($associatedItemsUrl).'" '
                .'class="fi-coordination-clinical-item__label-link" '
                .'title="Abrir en Ítems asociados" '
                .'onclick="event.stopPropagation();">'
                .e($label)
                .'</a>'
                .'</span>'
                .'</span>'
                .'<span class="fi-coordination-clinical-item__trail">'
                .'<span class="fi-coordination-clinical-item__meta">'
                .($isCourtesy
                    ? '<span class="inline-flex items-center rounded px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide text-emerald-800 bg-emerald-100 dark:bg-emerald-500/20 dark:text-emerald-200" title="CORTESÍA">COR</span>'
                    : '')
                .'<span class="'.$coverageClass.'" title="'.e((string) $item['coverage_label']).'">'.e($coverageAbbrev).'</span>'
                .'<span class="'.$statusClass.'" title="'.e($displayStatus).'">'.e($statusAbbrev).'</span>'
                .'</span>'
                .($manageLinkHtml !== '' ? '<span class="fi-coordination-clinical-item__manage">'.$manageLinkHtml.'</span>' : '')
                .($referenceHtml !== '' ? '<span class="fi-coordination-clinical-item__order">'.$referenceHtml.'</span>' : '')
                .'</span>'
                .'</li>';
        })->implode('');

        $headerHtml = $headerSummary !== null
            ? '<p class="fi-coordination-clinical-items-compact__header">'.$headerSummary.'</p>'
            : '';

        return new HtmlString(
            '<div class="fi-coordination-clinical-items-compact">'
            .$headerHtml
            .'<ul class="fi-coordination-clinical-items-list">'.$rows.'</ul>'
            .'</div>'
        );
    }

    /**
     * Ficha de la coordinación abierta directamente en la pestaña de ítems asociados,
     * donde el analista puede consultarlos y editarlos.
     */
    public static function associatedItemsTabUrl(OperationCoordinationService $record): string
    {
        return ViewOperationCoordinationService::getUrl([
            'record' => $record,
            'tab' => OperationCoordinationServiceInfolist::ASSOCIATED_ITEMS_TAB,
        ]);
    }

    public static function manageServiceSelectedItemsTable(OperationCoordinationService $record, mixed $selectedKeys): HtmlString
    {
        $keys = is_array($selectedKeys) ? $selectedKeys : [];

        if ($keys === []) {
            return new HtmlString(
                '<div class="fi-manage-service-notice fi-manage-service-notice--emerald px-5 py-6 text-center">'
                .'<p class="text-sm font-medium">Seleccione al menos un ítem para ver la vista previa de gestión.</p>'
                .'</div>'
            );
        }

        $items = self::associatedServiceItemsForManagement($record)
            ->filter(fn (array $item): bool => in_array($item['key'], $keys, true))
            ->values();

        if ($items->isEmpty()) {
            return new HtmlString(
                '<div class="fi-manage-service-notice fi-manage-service-notice--amber px-5 py-6 text-center">'
                .'Los ítems seleccionados no están disponibles para esta coordinación.'
                .'</div>'
            );
        }

        return self::renderManagementItemsTable($items, includeStatus: false);
    }

    public static function manageServiceCoveredItemsNotice(OperationCoordinationService $record, mixed $selectedKeys): HtmlString
    {
        $coveredKeys = self::coveredSelectedManagementItemKeys($record, $selectedKeys);
        $nonCoveredCount = collect(is_array($selectedKeys) ? $selectedKeys : [])
            ->filter(fn (mixed $key): bool => is_string($key) && $key !== '')
            ->reject(fn (string $key): bool => in_array($key, $coveredKeys, true))
            ->count();

        $message = 'Se creará una orden de servicio únicamente para los ítems cubiertos seleccionados.';

        if ($nonCoveredCount > 0) {
            $message .= ' Los ítems no cubiertos seleccionados pasarán a gestión sin orden de servicio.';
        }

        return new HtmlString(
            '<div class="fi-manage-service-notice fi-manage-service-notice--emerald px-5">'
            .'<p class="font-semibold">Próximo paso: orden de servicio</p>'
            .'<p class="mt-1 leading-relaxed opacity-90">'.e($message).'</p>'
            .'</div>'
        );
    }

    public static function manageServiceOrderTypeBadge(?string $serviceOrderType): HtmlString
    {
        if ($serviceOrderType === null) {
            return new HtmlString(
                '<div class="fi-manage-service-notice fi-manage-service-notice--amber">'
                .'No se detectó un tipo de servicio homogéneo entre los ítems cubiertos.'
                .'</div>'
            );
        }

        return new HtmlString(
            '<div class="fi-manage-service-notice fi-manage-service-notice--primary">'
            .'<span class="inline-flex h-2 w-2 shrink-0 rounded-full bg-primary-500"></span>'
            .'Tipo de orden detectado: <span class="ml-1 uppercase tracking-wide">'.e($serviceOrderType).'</span>'
            .'</div>'
        );
    }

    /**
     * Ítems de la orden de servicio: lo cubierto y, si se factura al paciente un laboratorio,
     * estudio o especialista no cubierto, también esos (el proveedor los realiza).
     *
     * @return list<string>
     */
    public static function serviceOrderStepKeys(OperationCoordinationService $record, Get $get): array
    {
        $selected = $get('managed_service_item_keys');

        return array_values(array_unique([
            ...self::coveredSelectedManagementItemKeys($record, $selected),
            ...MedicationInvoiceWizard::invoicedServiceKeys($record, $selected, $get(MedicationInvoiceWizard::ROWS_FIELD)),
        ]));
    }

    /**
     * Si se factura al paciente un servicio no cubierto, la orden necesita exactamente un
     * proveedor. Devuelve el mensaje para el analista o null si está bien.
     */
    public static function invoicedServiceOrderProviderError(OperationCoordinationService $record, Get $get): ?string
    {
        if (MedicationInvoiceWizard::invoicedServiceKeys($record, $get('managed_service_item_keys'), $get(MedicationInvoiceWizard::ROWS_FIELD)) === []) {
            return null;
        }

        return self::invoicedOrderProviderMessage([
            'doctor_nurse_id' => $get('doctor_nurse_id'),
            'supplier_id' => $get('supplier_id'),
            'supplier_external' => $get('supplier_external'),
            'register_unregistered_provider' => $get('register_unregistered_provider'),
            'unregistered_provider_type' => $get('unregistered_provider_type'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function invoicedOrderProviderMessage(array $data): ?string
    {
        if ((bool) ($data['register_unregistered_provider'] ?? false)
            && mb_strtolower(trim((string) ($data['unregistered_provider_type'] ?? ''))) === 'juridico') {
            return 'Para facturar al paciente, la orden debe ir a un proveedor registrado o a un proveedor natural. Con un proveedor jurídico no convenido, marque «Generar cotización» en el paso de cotización.';
        }

        $count = count(array_filter([
            filled($data['doctor_nurse_id'] ?? null),
            filled($data['supplier_id'] ?? null),
            (bool) ($data['register_unregistered_provider'] ?? false),
        ]));

        return match (true) {
            $count === 0 => 'Elija el proveedor que realiza el servicio (natural o jurídico). Lo que se factura al paciente necesita su orden de servicio.',
            $count > 1 => 'Elija un solo proveedor para la orden.',
            default => null,
        };
    }

    public static function manageServiceOrderStepNotice(OperationCoordinationService $record, Get $get): HtmlString
    {
        $invoiced = MedicationInvoiceWizard::invoicedServiceKeys($record, $get('managed_service_item_keys'), $get(MedicationInvoiceWizard::ROWS_FIELD));

        if ($invoiced === []) {
            return self::manageServiceCoveredItemsNotice($record, $get('managed_service_item_keys'));
        }

        return new HtmlString(
            '<div class="fi-manage-service-notice fi-manage-service-notice--emerald px-5">'
            .'<p class="font-semibold">Orden para lo que se realiza</p>'
            .'<p class="mt-1 leading-relaxed opacity-90">La orden incluye lo cubierto y '.count($invoiced).' ítem(s) no cubierto(s) que se facturan al paciente. Elija el proveedor que los realiza. '
            .'Si en el paso de cotización marca «Generar cotización» en alguno, sale de la orden y de la factura.</p>'
            .'</div>'
        );
    }

    public static function manageServiceCoveredItemsTable(OperationCoordinationService $record, mixed $selectedKeys): HtmlString
    {
        $coveredKeys = self::coveredSelectedManagementItemKeys($record, $selectedKeys);

        return self::manageServiceSelectedItemsTable($record, $coveredKeys);
    }

    public static function serviceOrderTypeFromManagementKey(string $key): ?string
    {
        if (! str_contains($key, ':')) {
            return null;
        }

        [$type] = explode(':', $key, 2);

        return match ($type) {
            'medication' => 'MEDICAMENTOS',
            'lab' => 'LABORATORIOS',
            'study' => 'IMAGENOLOGIA',
            'specialty' => 'ESPECIALISTA',
            default => null,
        };
    }

    /**
     * Para servicios TPA/RETAIL standalone, la cotización/orden usa el servicio específico
     * (TELEMEDICINA, APS, etc.) en lugar del tipo genérico ESPECIALISTA.
     */
    public static function resolveManagementTypeForCoordination(
        OperationCoordinationService $record,
        ?string $resolvedType,
    ): ?string {
        if (
            $resolvedType === 'ESPECIALISTA'
            && RegisterTpaRetailServicesAction::isTpaRetailStandaloneCoordination($record)
        ) {
            return trim((string) $record->specific_service);
        }

        return $resolvedType;
    }

    /**
     * @return array<int, string>
     */
    public static function nonCoveredSelectedManagementItemKeys(OperationCoordinationService $record, mixed $selectedKeys): array
    {
        $keys = is_array($selectedKeys) ? $selectedKeys : [];

        return self::associatedServiceItemsForManagement($record)
            ->filter(fn (array $item): bool => in_array($item['key'], $keys, true) && $item['selectable'] && $item['coverage'] === false)
            ->pluck('key')
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function coveredSelectedManagementItemKeys(OperationCoordinationService $record, mixed $selectedKeys): array
    {
        $keys = is_array($selectedKeys) ? $selectedKeys : [];

        return self::associatedServiceItemsForManagement($record)
            ->filter(fn (array $item): bool => in_array($item['key'], $keys, true) && $item['selectable'] && $item['coverage'] === true)
            ->pluck('key')
            ->values()
            ->all();
    }

    /**
     * Claves que deben cotizarse: siempre las no cubiertas y, cuando el analista
     * tramita con un proveedor no convenido, también las cubiertas (para generar
     * la cotización y su cuenta por pagar con un proveedor fuera de convenio).
     *
     * @return array<int, string>
     */
    public static function quoteSelectedManagementItemKeys(
        OperationCoordinationService $record,
        mixed $selectedKeys,
        bool $registerUnregisteredProvider = false
    ): array {
        $keys = self::nonCoveredSelectedManagementItemKeys($record, $selectedKeys);

        if ($registerUnregisteredProvider) {
            $keys = array_values(array_unique(array_merge(
                $keys,
                self::coveredSelectedManagementItemKeys($record, $selectedKeys)
            )));
        }

        return $keys;
    }

    /**
     * @param  array<int, string>  $keys
     */
    public static function resolveServiceOrderTypeFromManagementKeys(array $keys): ?string
    {
        $types = collect($keys)
            ->map(fn (string $key): ?string => self::serviceOrderTypeFromManagementKey($key))
            ->filter()
            ->unique()
            ->values();

        return $types->count() === 1 ? $types->first() : null;
    }

    public static function nextServiceOrderNumber(): string
    {
        return 'ORD-'.str_pad((string) (((int) (OperationServiceOrder::max('id') ?? 0)) + 1), 4, '0', STR_PAD_LEFT);
    }

    public static function resolveManageQuoteSupplierAddress(mixed $supplierId): ?string
    {
        if (! filled($supplierId)) {
            return null;
        }

        $address = Supplier::query()
            ->whereKey((int) $supplierId)
            ->value('ubicacion_principal');

        return filled($address) ? (string) $address : null;
    }

    public static function resolveManageQuoteSupplierPhone(mixed $supplierId): ?string
    {
        if (! filled($supplierId)) {
            return null;
        }

        return OperationServiceOrderProviderContacts::fromCatalogIds(null, (int) $supplierId)['phone'];
    }

    /**
     * @return array<string, mixed>
     */
    public static function formDefaults(OperationCoordinationService $record): array
    {
        return [
            ...self::baseFormDefaults($record),
            ...self::assignedProviderDefaults($record),
        ];
    }

    /**
     * Proveedor asignado al registrar el servicio RETAIL: llega propuesto en la
     * gestión (el analista puede cambiarlo). Los aliados corporativos no tienen
     * orden de servicio ni cotización, así que no se precargan.
     *
     * @return array<string, mixed>
     */
    public static function assignedProviderDefaults(OperationCoordinationService $record): array
    {
        $supplierId = filled($record->assigned_supplier_id) ? (int) $record->assigned_supplier_id : null;
        $doctorNurseId = $supplierId === null && filled($record->assigned_doctor_nurse_id) ? (int) $record->assigned_doctor_nurse_id : null;

        if ($supplierId === null && $doctorNurseId === null) {
            return [];
        }

        $contacts = OperationServiceOrderProviderContacts::fromCatalogIds($doctorNurseId, $supplierId);

        return [
            'doctor_nurse_id' => $doctorNurseId,
            'supplier_id' => $supplierId,
            'supplier_notify_email' => $contacts['email'],
            'supplier_notify_phone' => $contacts['phone'],
            'supplier_notify_address' => $contacts['address'],
            ...($supplierId !== null ? [
                'manage_quote_supplier_id' => $supplierId,
                'manage_quote_supplier_address' => $contacts['address'],
                'manage_quote_supplier_phone' => $contacts['phone'],
            ] : []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function baseFormDefaults(OperationCoordinationService $record): array
    {
        return [
            'managed_service_item_keys' => [],
            'order_number' => self::nextServiceOrderNumber(),
            'telemedicine_priority_id' => $record->telemedicine_priority_id,
            'doctor_nurse_id' => null,
            'supplier_id' => null,
            'supplier_external' => null,
            'register_unregistered_provider' => false,
            'unregistered_provider_type' => null,
            'unregistered_name' => null,
            'unregistered_rif' => null,
            'unregistered_phone' => null,
            'unregistered_correo_principal' => null,
            'unregistered_ubicacion_principal' => null,
            'operation_inventory_ubication_id' => null,
            'service_order_description' => null,
            'service_order_observations' => null,
            'appointment_at' => null,
            'supplier_notify_email' => null,
            'supplier_notify_phone' => null,
            'supplier_notify_address' => null,
            'service_order_bcv_rate' => OperationCoordinationServicesTable::referenciaTasaBcvDesdeApi(),
            'service_order_price_usd' => null,
            'service_order_price_ves' => null,
            'manage_quote_bcv_rate' => OperationCoordinationServicesTable::referenciaTasaBcvDesdeApi(),
            'manage_quote_supplier_id' => null,
            'manage_quote_supplier_address' => null,
            'manage_quote_supplier_phone' => null,
            'manage_quote_observations' => null,
            'manage_quote_line_items' => [],
            'manage_quote_costo_dolares' => null,
            'manage_quote_costo_bolivares' => null,
            'manage_quote_generates_invoice' => false,
            'manage_quote_invoice_payer_type' => null,
            'manage_quote_invoice_payer_address' => null,
            'manage_quote_invoice_payer_phone' => null,
            'manage_quote_invoice_payer_email' => null,
        ];
    }

    public static function shouldShowUnregisteredProviderWizardStep(
        OperationCoordinationService $record,
        Get $get
    ): bool {
        if (! (bool) $get('register_unregistered_provider')) {
            return false;
        }

        $coveredKeys = self::coveredSelectedManagementItemKeys($record, $get('managed_service_item_keys'));

        if ($coveredKeys === []) {
            return false;
        }

        return self::resolveServiceOrderTypeFromManagementKeys($coveredKeys) !== null;
    }

    /**
     * Claves que se cotizan en el paso de Cotización del asistente (no cubiertas
     * siempre y cubiertas cuando se tramita con un proveedor no convenido).
     *
     * @return array<int, string>
     */
    /**
     * Los ítems cubiertos solo se cotizan (cotización -> aprobación -> orden + cuenta por pagar)
     * cuando el proveedor no convenido es jurídico, ya que la cotización solo referencia un
     * proveedor jurídico (supplier_id). Para proveedor natural se mantiene la orden directa.
     */
    public static function coveredQuotedViaUnregisteredProvider(Get $get): bool
    {
        return (bool) $get('register_unregistered_provider')
            && mb_strtolower(trim((string) $get('unregistered_provider_type'))) === 'juridico';
    }

    public static function manageQuoteStepItemKeys(OperationCoordinationService $record, Get $get): array
    {
        return self::quoteSelectedManagementItemKeys(
            $record,
            $get('managed_service_item_keys'),
            self::coveredQuotedViaUnregisteredProvider($get)
        );
    }

    public static function rebuildManageQuoteLineItems(OperationCoordinationService $record, Get $get, Set $set): void
    {
        $set('manage_quote_line_items', self::buildManageQuoteLineItemsDefault(
            $record,
            $get('managed_service_item_keys'),
            (array) ($get('manage_quote_line_items') ?? []),
            self::coveredQuotedViaUnregisteredProvider($get),
            self::manageQuoteInventoryInvoiceKeys($record, $get),
        ));

        self::syncManageQuoteAggregates($get, $set);
    }

    public static function shouldShowManageQuoteStep(OperationCoordinationService $record, Get $get): bool
    {
        return self::manageQuoteStepItemKeys($record, $get) !== [];
    }

    public static function manageQuoteStepResolvedType(OperationCoordinationService $record, Get $get): ?string
    {
        return self::resolveManagementTypeForCoordination(
            $record,
            self::resolveServiceOrderTypeFromManagementKeys(self::manageQuoteStepItemKeys($record, $get)),
        );
    }

    public static function shouldShowManageQuoteSupplierSelect(OperationCoordinationService $record, Get $get): bool
    {
        return array_diff(
            self::nonCoveredSelectedManagementItemKeys($record, $get('managed_service_item_keys')),
            self::manageQuoteInventoryInvoiceKeys($record, $get),
        ) !== [];
    }

    /**
     * Medicamentos no cubiertos que se facturan desde inventario: no entran en la cotización.
     *
     * @return list<string>
     */
    public static function manageQuoteInventoryInvoiceKeys(OperationCoordinationService $record, Get $get): array
    {
        return MedicationInvoiceWizard::invoiceKeys(
            $record,
            self::manageQuoteFormFieldState($get, 'managed_service_item_keys'),
            self::manageQuoteFormFieldState($get, MedicationInvoiceWizard::ROWS_FIELD),
        );
    }

    /**
     * «Parámetros de cotización» se oculta cuando todo lo no cubierto se factura desde inventario.
     */
    public static function shouldShowManageQuoteParameters(OperationCoordinationService $record, Get $get): bool
    {
        if (! MedicationInvoiceWizard::applies($record, $get('managed_service_item_keys'))) {
            return true;
        }

        return self::shouldShowManageQuoteSupplierSelect($record, $get)
            || self::coveredQuotedViaUnregisteredProvider($get);
    }

    /**
     * Rehace las filas de medicamentos y las líneas de cotización al cambiar la selección o
     * marcar/desmarcar «Generar cotización».
     */
    public static function syncMedicationInventoryState(OperationCoordinationService $record, Get $get, Set $set, string $prefix = '', bool $rebuildRows = true): void
    {
        $selected = $get($prefix.'managed_service_item_keys');
        $rows = $get($prefix.MedicationInvoiceWizard::ROWS_FIELD);

        if ($rebuildRows) {
            $rows = MedicationInvoiceWizard::buildRows($record, $selected, $rows);
            $set($prefix.MedicationInvoiceWizard::ROWS_FIELD, $rows);
        }
        $set($prefix.'manage_quote_line_items', self::buildManageQuoteLineItemsDefault(
            $record,
            $selected,
            (array) ($get($prefix.'manage_quote_line_items') ?? []),
            (bool) $get($prefix.'register_unregistered_provider'),
            MedicationInvoiceWizard::invoiceKeys($record, $selected, $rows),
        ));

        $lineItems = (array) ($get($prefix.'manage_quote_line_items') ?? []);
        $subtotal = self::manageQuoteSubtotalFromLineItems($lineItems);
        $rate = OperationCoordinationServicesTable::decimalOrNull($get($prefix.'manage_quote_bcv_rate'));
        $set($prefix.'manage_quote_costo_dolares', $subtotal);
        $set($prefix.'manage_quote_costo_bolivares', ($subtotal !== null && $rate !== null) ? round($subtotal * $rate, 2) : null);
    }

    public static function manageServiceQuoteItemsTable(OperationCoordinationService $record, Get $get): HtmlString
    {
        return self::manageServiceSelectedItemsTable($record, self::manageQuoteStepItemKeys($record, $get));
    }

    /**
     * @return int|null ID de la orden creada (> 0), 0 si guardó sin crear orden, null si falló.
     */
    public static function save(OperationCoordinationService $record, array $data): ?int
    {
        $selectedKeys = array_values(array_filter(
            (array) ($data['managed_service_item_keys'] ?? []),
            fn (mixed $key): bool => is_string($key) && $key !== ''
        ));

        if ($selectedKeys === []) {
            Notification::make()
                ->title('Gestionar servicio')
                ->body('Seleccione al menos un ítem para gestionar.')
                ->warning()
                ->send();

            return null;
        }

        $coveredKeys = self::coveredSelectedManagementItemKeys($record, $selectedKeys);
        $nonCoveredKeys = self::nonCoveredSelectedManagementItemKeys($record, $selectedKeys);
        $serviceOrderType = self::resolveManagementTypeForCoordination(
            $record,
            self::resolveServiceOrderTypeFromManagementKeys($coveredKeys),
        );
        $quoteType = self::resolveManagementTypeForCoordination(
            $record,
            self::resolveServiceOrderTypeFromManagementKeys($nonCoveredKeys),
        );
        $registerUnregistered = (bool) ($data['register_unregistered_provider'] ?? false);
        $coveredQuoteViaUnregistered = $registerUnregistered
            && mb_strtolower(trim((string) ($data['unregistered_provider_type'] ?? ''))) === 'juridico';
        /*
         * Lo NO CUBIERTO que el analista factura al paciente sale de la cotización.
         * - Medicamentos: salen del inventario y se finalizan; los marcados con «Generar
         *   cotización» siguen en ella y quedan en Fallas.
         * - Laboratorios, estudios y especialistas: quedan EN GESTION y entran en la orden de
         *   servicio junto con lo cubierto (el proveedor los realiza).
         */
        $medicationRows = (array) ($data[MedicationInvoiceWizard::ROWS_FIELD] ?? []);
        $invoiceKind = MedicationInvoiceWizard::kind($record, $selectedKeys);
        $invoiceKeys = MedicationInvoiceWizard::invoiceKeys($record, $selectedKeys, $medicationRows);
        $isServiceInvoice = MedicationInvoiceWizard::isServiceKind($invoiceKind) && $invoiceKeys !== [];
        $failureKeys = $invoiceKind === MedicationInvoiceWizard::KIND_MEDICATION
            ? MedicationInvoiceWizard::quoteKeys($record, $selectedKeys, $medicationRows)
            : [];
        $invoicePlan = $isServiceInvoice ? [] : MedicationInvoiceIssuer::planFromRows($medicationRows, $invoiceKeys);
        $servicePlan = $isServiceInvoice ? ServiceInvoiceIssuer::planFromRows($medicationRows, $invoiceKeys) : [];

        $orderKeys = $isServiceInvoice ? array_values(array_unique([...$coveredKeys, ...$invoiceKeys])) : $coveredKeys;
        $serviceOrderType = self::resolveManagementTypeForCoordination($record, self::resolveServiceOrderTypeFromManagementKeys($orderKeys));
        $shouldCreateServiceOrder = $orderKeys !== [] && $serviceOrderType !== null;

        if ($isServiceInvoice) {
            // Se valida todo lo de la orden ANTES de escribir: así el analista recibe un solo aviso
            // claro y nada queda a medias.
            $orderError = $serviceOrderType === null
                ? 'Los ítems de la orden pertenecen a distintos tipos de servicio. Gestione cada tipo por separado.'
                : (self::invoicedOrderProviderMessage($data)
                    ?? OperationServiceOrderProviderSelection::validationMessage($data)
                    ?? OperationServiceOrderCoveredPricingFormFields::validationMessage($data));

            if ($orderError !== null) {
                Notification::make()
                    ->title('Revise la orden de servicio')
                    ->body($orderError.' Está en el paso «Orden de servicio».')
                    ->warning()
                    ->persistent()
                    ->send();

                return null;
            }
        }

        if (count($isServiceInvoice ? $servicePlan : $invoicePlan) !== count($invoiceKeys)) {
            Notification::make()
                ->title('Facturar al paciente')
                ->body('Faltan datos de uno de los ítems a facturar. Vuelva al paso de cotización y revise cada uno.')
                ->warning()
                ->send();

            return null;
        }

        if ($invoicePlan !== [] || $servicePlan !== []) {
            $invoiceError = $isServiceInvoice
                ? ServiceInvoiceIssuer::validationMessage($record, (string) $invoiceKind, $servicePlan)
                : MedicationInvoiceIssuer::validationMessage($record, $invoicePlan);

            if ($invoiceError !== null) {
                Notification::make()
                    ->title('No se puede facturar')
                    ->body($invoiceError)
                    ->danger()
                    ->persistent()
                    ->send();

                return null;
            }
        }

        $nonCoveredKeys = array_values(array_diff($nonCoveredKeys, $invoiceKeys));
        $shouldCreateQuote = $nonCoveredKeys !== [] && $quoteType !== null;
        $shouldCreateCoveredQuote = $coveredQuoteViaUnregistered && $coveredKeys !== [] && $serviceOrderType !== null;

        if ($orderKeys !== [] && $serviceOrderType === null) {
            Notification::make()
                ->title('Orden de servicio')
                ->body('Los ítems cubiertos seleccionados pertenecen a distintos tipos de servicio. Se gestionarán los ítems, pero no se creará la orden.')
                ->warning()
                ->send();
        }

        if ($nonCoveredKeys !== [] && $quoteType === null) {
            Notification::make()
                ->title('Cotización')
                ->body('Los ítems no cubiertos seleccionados pertenecen a distintos tipos de servicio. Se gestionarán los ítems, pero no se registrará la cotización.')
                ->warning()
                ->send();
        }

        if ($shouldCreateQuote) {
            if (! filled($data['manage_quote_supplier_id'] ?? null)) {
                Notification::make()
                    ->title('Cotización')
                    ->body('Seleccione el proveedor en los parámetros de cotización.')
                    ->warning()
                    ->send();

                return null;
            }

            // Solo lo que de verdad se cotiza: nunca un medicamento que se facturó desde inventario.
            $lineItems = array_values(array_filter(
                (array) ($data['manage_quote_line_items'] ?? []),
                fn (mixed $row): bool => is_array($row) && ! in_array((string) ($row['key'] ?? ''), $invoiceKeys, true),
            ));
            $data['manage_quote_line_items'] = $lineItems;

            if ($lineItems === []) {
                $lineItems = self::buildManageQuoteLineItemsDefault($record, $nonCoveredKeys, []);
                $data['manage_quote_line_items'] = $lineItems;
            }

            $lineError = QuoteLinePricing::validationMessage($lineItems);

            if ($lineError !== null) {
                Notification::make()
                    ->title('Cotización')
                    ->body($lineError)
                    ->warning()
                    ->send();

                return null;
            }

            $costoUsd = self::manageQuoteSubtotalFromLineItems($lineItems)
                ?? OperationCoordinationServicesTable::decimalOrNull($data['manage_quote_costo_dolares'] ?? null);

            if ($costoUsd === null || $costoUsd <= 0) {
                Notification::make()
                    ->title('Cotización')
                    ->body('Indique el precio unitario en dólares (mayor a cero) para cada ítem no cubierto seleccionado.')
                    ->warning()
                    ->send();

                return null;
            }

            $data['manage_quote_costo_dolares'] = $costoUsd;

            $bcvRate = OperationCoordinationServicesTable::decimalOrNull($data['manage_quote_bcv_rate'] ?? null);

            if ($bcvRate === null || $bcvRate <= 0) {
                Notification::make()
                    ->title('Cotización')
                    ->body('No fue posible obtener una tasa BCV válida. Intente nuevamente.')
                    ->warning()
                    ->send();

                return null;
            }

            $data['manage_quote_invoice_snapshot'] = null;

            if (self::manageQuoteInvoiceRequested($record, $data, $quoteType, $nonCoveredKeys)) {
                try {
                    $data['manage_quote_invoice_snapshot'] = QuoteInvoicePayer::snapshot(
                        $record,
                        is_string($data['manage_quote_invoice_payer_type'] ?? null) ? $data['manage_quote_invoice_payer_type'] : null,
                        $data['manage_quote_invoice_payer_address'] ?? null,
                        $data['manage_quote_invoice_payer_phone'] ?? null,
                        $data['manage_quote_invoice_payer_email'] ?? null,
                    );
                } catch (MedicationInvoiceException $exception) {
                    Notification::make()
                        ->title('Factura de la cotización')
                        ->body($exception->getMessage().' Está en el paso de cotización.')
                        ->warning()
                        ->persistent()
                        ->send();

                    return null;
                }
            }
        }

        $coveredQuoteItemsPayload = [];

        if ($shouldCreateCoveredQuote) {
            $providerError = OperationServiceOrderProviderSelection::validationMessage($data);

            if ($providerError !== null) {
                Notification::make()
                    ->title('Proveedor no convenido')
                    ->body($providerError)
                    ->warning()
                    ->send();

                return null;
            }

            $lineItems = (array) ($data['manage_quote_line_items'] ?? []);

            if ($lineItems === []) {
                $lineItems = self::buildManageQuoteLineItemsDefault($record, $selectedKeys, [], true);
                $data['manage_quote_line_items'] = $lineItems;
            }

            $coveredQuoteItemsPayload = self::buildManageQuoteItemsPayload($record, $coveredKeys, $lineItems);
            $coveredLineError = QuoteLinePricing::validationMessage($coveredQuoteItemsPayload);

            if ($coveredLineError !== null) {
                Notification::make()
                    ->title('Cotización')
                    ->body($coveredLineError)
                    ->warning()
                    ->send();

                return null;
            }

            $coveredCostoUsd = self::sumItemsUnitPriceUsd($coveredQuoteItemsPayload);

            if ($coveredCostoUsd === null || $coveredCostoUsd <= 0) {
                Notification::make()
                    ->title('Cotización')
                    ->body('Indique el precio unitario en dólares (mayor a cero) para cada ítem cubierto que se tramita con el proveedor no convenido.')
                    ->warning()
                    ->send();

                return null;
            }

            $coveredBcvRate = OperationCoordinationServicesTable::decimalOrNull($data['manage_quote_bcv_rate'] ?? null);

            if ($coveredBcvRate === null || $coveredBcvRate <= 0) {
                Notification::make()
                    ->title('Cotización')
                    ->body('No fue posible obtener una tasa BCV válida. Intente nuevamente.')
                    ->warning()
                    ->send();

                return null;
            }
        }

        if ($shouldCreateServiceOrder && ! $shouldCreateCoveredQuote) {
            $pricingError = OperationServiceOrderCoveredPricingFormFields::validationMessage($data);

            if ($pricingError !== null) {
                Notification::make()
                    ->title('Precio del servicio')
                    ->body($pricingError)
                    ->warning()
                    ->send();

                return null;
            }
        }

        $managedCount = 0;
        $issuedInvoice = null;
        $recordedFailures = [];
        $quoteItemsPayload = $shouldCreateQuote
            ? self::buildManageQuoteItemsPayload($record, $nonCoveredKeys, (array) ($data['manage_quote_line_items'] ?? []))
            : [];
        $failureRows = array_values(array_filter(
            MedicationInvoiceWizard::rowsList($medicationRows),
            fn (array $row): bool => in_array((string) ($row['key'] ?? ''), $failureKeys, true),
        ));

        try {
            DB::transaction(function () use (
                $record,
                $selectedKeys,
                $data,
                $shouldCreateQuote,
                $quoteType,
                $quoteItemsPayload,
                $invoicePlan,
                $servicePlan,
                $invoiceKind,
                $isServiceInvoice,
                $invoiceKeys,
                $failureRows,
                &$managedCount,
                &$issuedInvoice,
                &$recordedFailures
            ): void {
                if ($invoicePlan !== []) {
                    $issuedInvoice = MedicationInvoiceIssuer::issue($record, $invoicePlan);
                    $managedCount += count($invoicePlan);
                }

                if ($servicePlan !== []) {
                    // Los ítems siguen el camino normal (EN GESTION) en markManagedItems.
                    $issuedInvoice = ServiceInvoiceIssuer::issue($record, (string) $invoiceKind, $servicePlan);
                }

                if ($failureRows !== []) {
                    $recordedFailures = MedicationFailureRecorder::recordFromRows($record, $failureRows);
                }

                self::markManagedItems($record, $selectedKeys, $isServiceInvoice ? [] : $invoiceKeys, $data, $shouldCreateQuote, $quoteType, $quoteItemsPayload, $managedCount);
            });
        } catch (MedicationInvoiceException $exception) {
            Notification::make()
                ->title('No se guardó la gestión')
                ->body($exception->getMessage())
                ->danger()
                ->persistent()
                ->send();

            return null;
        }

        if ($issuedInvoice !== null && ! $isServiceInvoice) {
            self::flushClinicalItemsCache();
            OperationServiceOrderCoordinationSync::refreshCoordinationStatus($record->refresh());
        }

        if ($managedCount === 0) {
            Notification::make()
                ->title('Gestionar servicio')
                ->body('No fue posible gestionar los ítems seleccionados. Verifique que sigan pendientes.')
                ->warning()
                ->send();

            return null;
        }

        return self::finishSave($record, $data, $managedCount, $issuedInvoice, $recordedFailures, $registerUnregistered, $shouldCreateServiceOrder, $shouldCreateCoveredQuote, $shouldCreateQuote, $orderKeys, $serviceOrderType, $coveredQuoteItemsPayload, $isServiceInvoice);
    }

    /**
     * Marca EN GESTION los ítems seleccionados (salvo los ya facturados, que quedan FINALIZADOS)
     * y registra la cotización.
     *
     * @param  list<string>  $selectedKeys
     * @param  list<string>  $invoiceKeys
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $quoteItemsPayload
     */
    private static function markManagedItems(
        OperationCoordinationService $record,
        array $selectedKeys,
        array $invoiceKeys,
        array $data,
        bool $shouldCreateQuote,
        ?string $quoteType,
        array $quoteItemsPayload,
        int &$managedCount,
    ): void {
        foreach ($selectedKeys as $key) {
            if (! str_contains($key, ':') || in_array($key, $invoiceKeys, true)) {
                continue;
            }

            [$type, $id] = explode(':', $key, 2);
            $id = (int) $id;

            if ($id <= 0) {
                continue;
            }

            $updated = match ($type) {
                'medication' => TelemedicinePatientMedications::query()
                    ->where('operation_coordination_service_id', $record->id)
                    ->whereKey($id)
                    ->where('status', '!=', 'EN GESTION')
                    ->update(['status' => 'EN GESTION']),
                'lab' => TelemedicinePatientLab::query()
                    ->where('operation_coordination_service_id', $record->id)
                    ->whereKey($id)
                    ->where('status', '!=', 'EN GESTION')
                    ->update(['status' => 'EN GESTION']),
                'study' => TelemedicinePatientStudy::query()
                    ->where('operation_coordination_service_id', $record->id)
                    ->whereKey($id)
                    ->where('status', '!=', 'EN GESTION')
                    ->update(['status' => 'EN GESTION']),
                'specialty' => TelemedicinePatientSpecialty::query()
                    ->where('operation_coordination_service_id', $record->id)
                    ->whereKey($id)
                    ->where('status', '!=', 'EN GESTION')
                    ->update(['status' => 'EN GESTION']),
                default => 0,
            };

            $managedCount += (int) $updated;
        }

        if ($managedCount > 0) {
            $record->status = 'EN GESTION';
            $record->updated_by = Auth::user()?->name;
            $record->save();
        }

        if ($shouldCreateQuote && $quoteItemsPayload !== []) {
            self::persistManageQuote($record, $data, $quoteType, $quoteItemsPayload, allowInvoice: true);
        }
    }

    /**
     * Crea la orden de servicio o la cotización del proveedor no convenido y avisa al analista.
     *
     * @param  array<string, mixed>  $data
     * @param  list<\App\Models\OperationMedicationFailure>  $recordedFailures
     * @param  list<string>  $coveredKeys
     * @param  array<int, array<string, mixed>>  $coveredQuoteItemsPayload
     */
    private static function finishSave(
        OperationCoordinationService $record,
        array $data,
        int $managedCount,
        ?\App\Models\OperationMedicationInvoice $issuedInvoice,
        array $recordedFailures,
        bool $registerUnregistered,
        bool $shouldCreateServiceOrder,
        bool $shouldCreateCoveredQuote,
        bool $shouldCreateQuote,
        array $coveredKeys,
        ?string $serviceOrderType,
        array $coveredQuoteItemsPayload,
        bool $isServiceInvoice = false,
    ): ?int {
        $coordinationStatus = mb_strtoupper(trim((string) $record->status)) === 'FINALIZADO' ? 'FINALIZADO' : 'EN GESTION';
        $body = $managedCount === 1
            ? 'Se gestionó 1 ítem y la coordinación pasó a '.$coordinationStatus.'.'
            : 'Se gestionaron '.$managedCount.' ítems y la coordinación pasó a '.$coordinationStatus.'.';

        $resolvedSupplierId = null;
        $resolvedSupplierAddress = null;

        if ($registerUnregistered && ($shouldCreateServiceOrder || $shouldCreateCoveredQuote)) {
            $resolved = OperationServiceOrderProviderSelection::resolveProviders($data);
            $data['doctor_nurse_id'] = $resolved['doctor_nurse_id'];
            $data['supplier_id'] = $resolved['supplier_id'];
            $data['supplier_external'] = $resolved['supplier_external'];
            $data['register_unregistered_provider'] = false;

            $resolvedSupplierId = $resolved['supplier_id'];
            $resolvedSupplierAddress = filled($data['unregistered_ubicacion_principal'] ?? null)
                ? trim((string) $data['unregistered_ubicacion_principal'])
                : ($resolvedSupplierId !== null ? self::resolveManageQuoteSupplierAddress($resolvedSupplierId) : null);
        }

        $createdOrderId = 0;

        if ($shouldCreateServiceOrder && ! $shouldCreateCoveredQuote) {
            $orderId = self::createServiceOrderFromManageModal($record, $data, $coveredKeys, $serviceOrderType);

            if ($orderId !== null && $orderId > 0) {
                $createdOrderId = $orderId;
                $body .= $isServiceInvoice
                    ? ' Se creó la orden de servicio para el proveedor que realiza los ítems.'
                    : ' Se creó la orden de servicio para los ítems cubiertos seleccionados.';
            }
        }

        if ($isServiceInvoice && $issuedInvoice !== null) {
            if ($createdOrderId === 0) {
                // Sin orden, el paciente pagaría un servicio que nadie va a realizar: no se guarda nada.
                Notification::make()
                    ->title('No se guardó la gestión')
                    ->body('No fue posible crear la orden de servicio para los ítems facturados, así que tampoco se emitió la factura. Revise el proveedor y los datos de la orden.')
                    ->danger()
                    ->persistent()
                    ->send();

                return null;
            }

            $issuedInvoice->forceFill(['operation_service_order_id' => $createdOrderId])->save();
        }

        if ($shouldCreateQuote) {
            $body .= ' Se registró la cotización para los ítems no cubiertos seleccionados.';
        }

        if ($issuedInvoice !== null) {
            $body .= ' Se emitió la factura '.$issuedInvoice->invoice_number.' por US$ '.number_format((float) $issuedInvoice->total_usd, 2, '.', ',')
                .($isServiceInvoice
                    ? ': los ítems quedaron EN GESTION con su orden de servicio y la cuenta por cobrar quedó pendiente por cobrar.'
                    : ': el inventario se descontó, los medicamentos quedaron FINALIZADOS y la cuenta por cobrar quedó pendiente por cobrar.');
        }

        if ($recordedFailures !== []) {
            $body .= ' Se registraron '.count($recordedFailures).' falla(s) de medicamentos.';
        }

        if ($shouldCreateCoveredQuote && $coveredQuoteItemsPayload !== []) {
            try {
                self::persistManageQuote(
                    $record,
                    $data,
                    $serviceOrderType,
                    $coveredQuoteItemsPayload,
                    $resolvedSupplierId,
                    $resolvedSupplierAddress,
                    true
                );

                $body .= ' Se generó la cotización del proveedor no convenido para los ítems cubiertos; al aprobarla se creará la orden de servicio y la cuenta por pagar.';
            } catch (\Throwable $exception) {
                report($exception);

                Notification::make()
                    ->title('Cotización')
                    ->body('No fue posible generar la cotización para el proveedor no convenido. Verifique los datos e intente nuevamente.')
                    ->warning()
                    ->send();
            }
        }

        $notification = Notification::make()
            ->title('Ítems gestionados')
            ->body($body)
            ->success();

        if ($issuedInvoice !== null && \App\Filament\Operations\Resources\OperationMedicationInvoices\OperationMedicationInvoiceResource::canViewAny()) {
            $notification
                ->persistent()
                ->actions([
                    \Filament\Actions\Action::make('view_medication_invoice')
                        ->label('Ver factura '.$issuedInvoice->invoice_number)
                        ->button()
                        ->url(\App\Filament\Operations\Resources\OperationMedicationInvoices\OperationMedicationInvoiceResource::getUrl('view', ['record' => $issuedInvoice->getKey()])),
                ]);
        }

        $notification->send();

        return $createdOrderId;
    }

    public static function existingServiceOrdersTable(OperationCoordinationService $record): HtmlString
    {
        $orders = OperationServiceOrder::query()
            ->where('operation_coordination_service_id', $record->id)
            ->latest('id')
            ->limit(5)
            ->get(['order_number', 'service_type', 'status', 'created_at']);

        if ($orders->isEmpty()) {
            return new HtmlString(
                '<div class="rounded-xl border border-gray-200/90 bg-gray-50/90 px-4 py-3 text-sm text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-300">'
                .'Aún no hay órdenes registradas para esta coordinación.'
                .'</div>'
            );
        }

        $rows = $orders->map(function (OperationServiceOrder $order): string {
            return '<tr class="border-b border-gray-100 last:border-0 dark:border-white/10">'
                .'<td class="px-3 py-2 font-medium text-gray-900 dark:text-white">'.e((string) $order->order_number).'</td>'
                .'<td class="px-3 py-2 text-gray-700 dark:text-gray-300">'.e((string) ($order->service_type ?? '—')).'</td>'
                .'<td class="px-3 py-2 text-gray-700 dark:text-gray-300">'.e((string) ($order->status ?? '—')).'</td>'
                .'<td class="px-3 py-2 text-gray-600 dark:text-gray-400">'.e(optional($order->created_at)->format('d/m/Y H:i') ?? '—').'</td>'
                .'</tr>';
        })->implode('');

        return new HtmlString(
            '<div class="overflow-x-auto rounded-xl border border-gray-200/90 dark:border-white/10">'
            .'<table class="min-w-full divide-y divide-gray-100 text-sm dark:divide-white/10">'
            .'<thead class="bg-gray-50/90 dark:bg-white/5"><tr>'
            .'<th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Orden</th>'
            .'<th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Tipo</th>'
            .'<th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Estatus</th>'
            .'<th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Creada</th>'
            .'</tr></thead>'
            .'<tbody class="bg-white/80 dark:bg-zinc-900/50">'.$rows.'</tbody>'
            .'</table>'
            .'</div>'
        );
    }

    /**
     * Descripción que el sistema guarda en una orden creada desde «Gestionar servicio».
     */
    public static function serviceOrderDescriptionForItems(string $serviceOrderType, int $itemsCount, bool $isCourtesy = false): string
    {
        return sprintf(
            'Orden por gestión de servicio · %s · %d ítem(s)%s',
            $serviceOrderType,
            $itemsCount,
            $isCourtesy ? ' · Cortesía' : '',
        );
    }

    /**
     * @param  array<int, string>  $coveredKeys
     */
    public static function createServiceOrderFromManageModal(
        OperationCoordinationService $record,
        array $data,
        array $coveredKeys,
        string $serviceOrderType
    ): ?int {
        $partitions = CoordinationServiceCourtesy::partitionKeysByCourtesy($record, $coveredKeys);
        $created = 0;
        $createdOrderId = null;
        $bothGroups = $partitions['regular'] !== [] && $partitions['courtesy'] !== [];

        foreach (['regular' => false, 'courtesy' => true] as $group => $isCourtesy) {
            $keys = $partitions[$group];

            if ($keys === []) {
                continue;
            }

            $records = OperationCoordinationServicesTable::selectedServiceOrderRecordsByType(
                $record,
                OperationCoordinationServicesTable::managementKeysToNumericIds($keys),
                $serviceOrderType
            );

            if ($records->isEmpty()) {
                continue;
            }

            $groupData = $data;

            if ($bothGroups && $isCourtesy && filled($groupData['order_number'] ?? null)) {
                $groupData['order_number'] = rtrim((string) $groupData['order_number']).'-C';
            }

            // El analista ya no escribe la descripción: la arma el sistema y sale en el PDF.
            $groupData['service_order_description'] = self::serviceOrderDescriptionForItems($serviceOrderType, $records->count(), $isCourtesy);

            $payload = OperationCoordinationServicesTable::buildServiceOrderPayload($record, $groupData, $serviceOrderType);

            if ($payload === null) {
                continue;
            }

            $payload['is_courtesy'] = $isCourtesy;

            if ($serviceOrderType === 'MEDICAMENTOS') {
                $payload['medications_list'] = $records->map(fn (TelemedicinePatientMedications $item): array => [
                    'quantity' => 1,
                    'indications' => $item->indications ?? null,
                ])->values()->all();
            }

            if (! OperationServiceOrderController::create($payload, $record->toArray(), $records)) {
                continue;
            }

            $order = OperationServiceOrder::query()
                ->where('operation_coordination_service_id', $record->id)
                ->when(
                    filled($payload['order_number'] ?? null),
                    fn ($query) => $query->where('order_number', $payload['order_number']),
                )
                ->latest('id')
                ->first();

            if ($order instanceof OperationServiceOrder) {
                $createdOrderId ??= (int) $order->id;
                AccountsReceivableManager::syncFromServiceOrder($order);
                MedicalAppointmentManager::createFromServiceOrder(
                    $order,
                    OperationServiceOrderProviderContacts::appointmentNotifyContacts($data),
                );
            }

            $created++;
        }

        if ($created === 0) {
            Notification::make()
                ->title('Orden de servicio')
                ->body('Los ítems cubiertos seleccionados no estaban disponibles para crear la orden.')
                ->warning()
                ->send();

            return null;
        }

        $record->service_order_number = $data['order_number'] ?? $record->service_order_number;
        $record->updated_by = Auth::user()?->name;
        $record->save();

        if ($created > 1) {
            Notification::make()
                ->title('Órdenes separadas por cortesía')
                ->body('Se generaron documentos separados: uno regular y uno por CORTESÍA.')
                ->info()
                ->send();
        }

        return $createdOrderId;
    }

    /**
     * @param  array<int, string>  $nonCoveredKeys
     * @param  array<int, array<string, mixed>>  $lineItems
     * @return array<int, array<string, mixed>>
     */
    public static function buildManageQuoteItemsPayload(
        OperationCoordinationService $record,
        array $nonCoveredKeys,
        array $lineItems = []
    ): array {
        $lineItemsByKey = collect($lineItems)
            ->filter(fn (mixed $row): bool => is_array($row) && filled($row['key'] ?? null))
            ->keyBy(fn (array $row): string => (string) $row['key']);

        return self::associatedServiceItemsForManagement($record)
            ->filter(fn (array $item): bool => in_array($item['key'], $nonCoveredKeys, true))
            ->map(function (array $item) use ($lineItemsByKey): array {
                $line = $lineItemsByKey->get($item['key']);

                return [
                    'key' => $item['key'],
                    'category' => $item['category'],
                    'label' => $item['label'],
                    'detail' => $item['detail'],
                    'coverage_label' => $item['coverage_label'],
                    'status' => $item['status'],
                    'is_courtesy' => CoordinationServiceCourtesy::itemIsCourtesy($item['courtesy_status'] ?? null),
                    QuoteLinePricing::QUANTITY_KEY => QuoteLinePricing::storedQuantity([
                        'key' => $item['key'],
                        QuoteLinePricing::QUANTITY_KEY => is_array($line) ? ($line[QuoteLinePricing::QUANTITY_KEY] ?? null) : null,
                    ]),
                    'unit_price_usd' => OperationCoordinationServicesTable::decimalOrNull($line['unit_price_usd'] ?? null),
                    'unit_price_ves' => OperationCoordinationServicesTable::decimalOrNull($line['unit_price_ves'] ?? null),
                    'profit_percentage' => QuoteLinePricing::percentage($line['profit_percentage'] ?? null),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    public static function persistManageQuote(
        OperationCoordinationService $record,
        array $data,
        string $quoteType,
        array $items,
        ?int $supplierIdOverride = null,
        ?string $supplierAddressOverride = null,
        bool $useSupplierOverride = false,
        bool $allowInvoice = false,
        bool $allowUnpriced = false,
    ): void {
        $bcvRate = OperationCoordinationServicesTable::decimalOrNull($data['manage_quote_bcv_rate'] ?? null);
        $items = self::withSalePrices($items, $bcvRate);
        $totals = QuoteLinePricing::totals($items);
        $incomplete = $totals['cost'] === null || $totals['cost'] <= 0 || $totals['priced'] !== $totals['count'];

        // Con `$allowUnpriced` (registro RETAIL) la cotización queda pendiente con los precios por
        // completar; la aprobación la bloquea hasta que se editen (ver approvalBlockReason).
        if (($incomplete && ! $allowUnpriced) || $bcvRate === null || $bcvRate <= 0 || $items === []) {
            throw new \RuntimeException('No fue posible registrar la cotización con los datos proporcionados.');
        }

        if (QuoteLinePricing::validationMessage($items) !== null) {
            throw new \RuntimeException((string) QuoteLinePricing::validationMessage($items));
        }

        $subtotal = (float) ($totals['cost'] ?? 0);
        $total = (float) ($totals['total'] ?? 0);
        $porcentaje = $totals['effective_percentage'] ?? 0.0;
        $costoBs = round($total * $bcvRate, 2);
        $invoiceSnapshot = $allowInvoice && is_array($data['manage_quote_invoice_snapshot'] ?? null)
            ? $data['manage_quote_invoice_snapshot']
            : null;

        if ($useSupplierOverride) {
            $supplierId = ($supplierIdOverride !== null && $supplierIdOverride > 0) ? $supplierIdOverride : 0;
            $supplierAddress = filled($supplierAddressOverride)
                ? (string) $supplierAddressOverride
                : ($supplierId > 0 ? self::resolveManageQuoteSupplierAddress($supplierId) : null);
        } else {
            $supplierId = (int) ($data['manage_quote_supplier_id'] ?? 0);
            $supplierAddress = filled($data['manage_quote_supplier_address'] ?? null)
                ? (string) $data['manage_quote_supplier_address']
                : self::resolveManageQuoteSupplierAddress($supplierId);
        }

        $isCourtesy = (bool) ($data['is_courtesy'] ?? false);

        $quote = OperationQuoteGenerator::query()->create([
            'telemedicine_patient_id' => $record->telemedicine_patient_id,
            'telemedicine_case_id' => $record->telemedicine_case_id,
            'operation_coordination_service_id' => $record->id,
            'type_service' => $quoteType,
            'supplier_id' => $supplierId > 0 ? $supplierId : null,
            'supplier_address' => $supplierAddress,
            'observations' => filled($data['manage_quote_observations'] ?? null)
                ? trim((string) $data['manage_quote_observations'])
                : null,
            'status' => OperationQuoteGenerator::STATUS_PENDING,
            'items' => $items,
            'costo_dolares' => $subtotal,
            'costo_bolivares' => $costoBs,
            'porcentaje_ganancia' => $porcentaje,
            'subtotal' => $subtotal,
            'total' => $total,
            'is_courtesy' => $isCourtesy,
            'generates_invoice' => $invoiceSnapshot !== null && ! $isCourtesy,
            'invoice_payer_type' => $isCourtesy ? null : ($invoiceSnapshot['invoice_payer_type'] ?? null),
            'invoice_payer_name' => $isCourtesy ? null : ($invoiceSnapshot['invoice_payer_name'] ?? null),
            'invoice_payer_identification' => $isCourtesy ? null : ($invoiceSnapshot['invoice_payer_identification'] ?? null),
            'invoice_payer_address' => $isCourtesy ? null : ($invoiceSnapshot['invoice_payer_address'] ?? null),
            'invoice_payer_phone' => $isCourtesy ? null : ($invoiceSnapshot['invoice_payer_phone'] ?? null),
            'invoice_payer_email' => $isCourtesy ? null : ($invoiceSnapshot['invoice_payer_email'] ?? null),
            'created_by' => Auth::user()?->name ?? 'system',
            'updated_by' => Auth::user()?->name,
        ]);

        $quote->update([
            'quote_pdf_path' => OperationQuoteGeneratorPdfService::store($quote, $record, $bcvRate),
        ]);

        $freshQuote = $quote->fresh() ?? $quote;
        AccountsReceivableManager::syncFromQuote($freshQuote);

        if ($isCourtesy) {
            CourtesyFinanceNotifier::dispatchForQuote((int) $freshQuote->id);
        }

        $record->neto = $subtotal;
        $record->porcen_tdec = $porcentaje;
        $record->quote_price = $total;
        $record->updated_by = Auth::user()?->name;
        $record->save();
    }

    /**
     * @param  array<int, string>  $nonCoveredKeys
     */
    public static function createQuoteFromManageModal(
        OperationCoordinationService $record,
        array $data,
        array $nonCoveredKeys,
        string $quoteType
    ): bool {
        $partitions = CoordinationServiceCourtesy::partitionKeysByCourtesy($record, $nonCoveredKeys);
        $created = 0;

        foreach (['regular' => false, 'courtesy' => true] as $group => $isCourtesy) {
            $keys = $partitions[$group];

            if ($keys === []) {
                continue;
            }

            $items = self::buildManageQuoteItemsPayload(
                $record,
                $keys,
                (array) ($data['manage_quote_line_items'] ?? [])
            );

            if ($items === []) {
                continue;
            }

            $groupData = $data;
            $groupData['is_courtesy'] = $isCourtesy;

            try {
                self::persistManageQuote($record, $groupData, $quoteType, $items);
                $created++;
            } catch (\Throwable) {
                continue;
            }
        }

        if ($created === 0) {
            Notification::make()
                ->title('Cotización')
                ->body('Los ítems no cubiertos seleccionados no estaban disponibles para registrar la cotización.')
                ->warning()
                ->send();

            return false;
        }

        if ($created > 1) {
            Notification::make()
                ->title('Cotizaciones separadas por cortesía')
                ->body('Se generaron documentos separados: uno regular y uno por CORTESÍA.')
                ->info()
                ->send();
        }

        return true;
    }
}
