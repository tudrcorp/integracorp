<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Filament\Operations\Resources\OperationCoordinationServices\Pages\ManageCoordinationServiceQuotes;
use App\Filament\Operations\Resources\OperationCoordinationServices\Tables\OperationCoordinationServicesTable;
use App\Http\Controllers\OperationServiceOrderController;
use App\Models\OperationCoordinationService;
use App\Models\OperationMedicationInvoice;
use App\Models\OperationQuoteGenerator;
use App\Models\OperationServiceOrder;
use App\Models\TelemedicinePatientMedications;
use App\Services\OperationQuoteGeneratorPdfService;
use App\Support\BcvOfficialRate;
use App\Support\Operations\PatientWhatsApp\ServiceOrderPatientNotifier;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;

final class CoordinationServiceQuoteManager
{
    /** @var list<string> Facturas emitidas en el guardado en curso (para el aviso final). */
    private static array $issuedInvoiceNumbers = [];

    /** @var list<OperationMedicationInvoice> facturas emitidas en esta gestión (para avisar si falta el siniestro) */
    private static array $issuedInvoices = [];

    /** @var list<array{quote_id: int, items_reverted: int, coordination_reopened: bool, is_courtesy: bool}> Anulaciones del guardado en curso (para el aviso final). */
    private static array $annulmentOutcomes = [];

    public static function coordinationQuotes(OperationCoordinationService $record): Collection
    {
        return OperationQuoteGenerator::query()
            ->where('operation_coordination_service_id', $record->id)
            ->latest('id')
            ->get();
    }

    /**
     * Cotizaciones para pintar el cuadro de control: usa la relación que la
     * tabla precargó para toda la página y sólo consulta si no está cargada.
     * Las páginas de gestión siguen leyendo con `coordinationQuotes()`.
     *
     * @return Collection<int, OperationQuoteGenerator>
     */
    public static function coordinationQuotesForDisplay(OperationCoordinationService $record): Collection
    {
        if ($record->relationLoaded('operationQuoteGenerators')) {
            return $record->operationQuoteGenerators->sortByDesc('id')->values();
        }

        return self::coordinationQuotes($record);
    }

    public static function hasCoordinationQuotesForDisplay(OperationCoordinationService $record): bool
    {
        return self::coordinationQuotesForDisplay($record)->isNotEmpty();
    }

    public static function formatCoordinationQuoteNumber(int $quoteId): string
    {
        return 'COT-'.str_pad((string) $quoteId, 6, '0', STR_PAD_LEFT);
    }

    public static function approvalUrlForQuote(OperationCoordinationService $record, int $quoteId): string
    {
        return ManageCoordinationServiceQuotes::getUrl(['record' => $record->id]).'?quote_id='.$quoteId;
    }

    /**
     * @return array<string, array{id: int, quote_number: string, url: string}>
     */
    public static function quoteLinksByClinicalItemKey(OperationCoordinationService $record): array
    {
        $map = [];

        // Solo las que se pueden aprobar: el enlace lleva a aprobar la cotización, y una
        // rechazada o ya convertida en orden no tiene nada que aprobar.
        self::coordinationQuotesForDisplay($record)
            ->filter(fn (OperationQuoteGenerator $quote): bool => self::isQuotePendingForApproval($quote))
            ->each(function (OperationQuoteGenerator $quote) use (&$map, $record): void {
                $items = is_array($quote->items) ? $quote->items : [];

                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $key = trim((string) ($item['key'] ?? ''));

                    if ($key === '' || isset($map[$key])) {
                        continue;
                    }

                    $map[$key] = [
                        'id' => (int) $quote->id,
                        'quote_number' => self::formatCoordinationQuoteNumber((int) $quote->id),
                        'url' => self::approvalUrlForQuote($record, (int) $quote->id),
                    ];
                }
            });

        return $map;
    }

    public static function nextServiceOrderNumber(): string
    {
        return 'ORD-'.str_pad((string) (((int) (OperationServiceOrder::max('id') ?? 0)) + 1), 4, '0', STR_PAD_LEFT);
    }

    public static function contextHeader(OperationCoordinationService $record): HtmlString
    {
        return new HtmlString(
            '<div class="rounded-2xl border border-black/[0.06] bg-zinc-50/90 px-4 py-3.5 dark:border-white/[0.08] dark:bg-zinc-900/90">'
            .'<div class="space-y-2 text-sm text-gray-600 dark:text-gray-300">'
            .'<p><span class="font-semibold text-gray-900 dark:text-white">Paciente:</span> '.e($record->patient ?? '—').'</p>'
            .'<p><span class="font-semibold text-gray-900 dark:text-white">Referencia:</span> '.e($record->reference_number ?? '—')
            .' · <span class="font-semibold text-gray-900 dark:text-white">Servicio:</span> '.e($record->specific_service ?? $record->servicie ?? '—').'</p>'
            .'<p class="text-xs text-gray-500 dark:text-gray-400">Seleccione una o varias cotizaciones pendientes para aprobarlas, revise el detalle y complete la orden de servicio cuando corresponda.</p>'
            .'</div>'
            .'</div>'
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

    /**
     * @return array<string, mixed>
     */
    public static function formDefaults(OperationCoordinationService $record): array
    {
        return [
            'quote_statuses' => self::coordinationQuotes($record)
                ->map(fn (OperationQuoteGenerator $quote): array => [
                    'quote_id' => $quote->id,
                    'status' => $quote->status ?? OperationQuoteGenerator::STATUS_PENDING,
                    'is_cash' => (bool) $quote->is_cash,
                    'has_service_order' => filled($quote->operation_service_order_id),
                    'status_locked' => self::quoteStatusUpdateIsLocked($quote),
                    'annulment_reason' => null,
                ])
                ->all(),
            'selected_pending_quote_ids' => [],
            'approved_quote_id' => null,
            'order_number' => self::nextServiceOrderNumber(),
            'telemedicine_priority_id' => $record->telemedicine_priority_id,
            'operation_inventory_ubication_id' => null,
            'service_order_description' => null,
            'service_order_observations' => null,
        ];
    }

    public static function renderCoordinationQuotesSummary(OperationCoordinationService $record): HtmlString
    {
        $quotes = self::coordinationQuotes($record);

        if ($quotes->isEmpty()) {
            return new HtmlString(
                '<div class="rounded-2xl border border-dashed border-gray-300/80 px-4 py-3 text-sm text-gray-600 dark:border-white/15 dark:text-gray-300">No hay cotizaciones registradas para esta coordinación.</div>'
            );
        }

        $rows = $quotes->map(function (OperationQuoteGenerator $quote): string {
            $statusClass = match ($quote->status) {
                OperationQuoteGenerator::STATUS_APPROVED => 'bg-emerald-100 text-emerald-800 ring-emerald-300/70 dark:bg-emerald-500/20 dark:text-emerald-100',
                OperationQuoteGenerator::STATUS_REJECTED => 'bg-rose-100 text-rose-800 ring-rose-300/70 dark:bg-rose-500/20 dark:text-rose-100',
                OperationQuoteGenerator::STATUS_PRIVATE_CARE => 'bg-gray-100 text-gray-800 ring-gray-300/70 dark:bg-gray-500/20 dark:text-gray-100',
                OperationQuoteGenerator::STATUS_ANNULLED => 'bg-zinc-200 text-zinc-700 ring-zinc-400/60 line-through decoration-zinc-500/60 dark:bg-zinc-700/40 dark:text-zinc-200',
                default => 'bg-amber-100 text-amber-900 ring-amber-300/70 dark:bg-amber-500/20 dark:text-amber-100',
            };

            return '<tr class="border-b border-gray-100 last:border-0 dark:border-white/10">'
                .'<td class="px-3 py-2 font-medium">#'.e((string) $quote->id).'</td>'
                .'<td class="px-3 py-2">'.e((string) $quote->type_service).'</td>'
                .'<td class="px-3 py-2">'.e(self::formatManageQuoteAmountPreview((float) $quote->total)).'</td>'
                .'<td class="px-3 py-2"><span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 '.$statusClass.'">'.e((string) ($quote->status ?? OperationQuoteGenerator::STATUS_PENDING)).'</span>'.self::renderAnnulmentDetail($quote).'</td>'
                .'<td class="px-3 py-2">'.self::renderQuoteGeneratorPdfCell($quote).'</td>'
                .'<td class="px-3 py-2">'.e(optional($quote->created_at)->format('d/m/Y H:i') ?? '—').'</td>'
                .'</tr>';
        })->implode('');

        return new HtmlString(
            '<div class="overflow-x-auto rounded-2xl border border-black/[0.06] dark:border-white/10">'
            .'<table class="min-w-full divide-y divide-gray-100 text-sm dark:divide-white/10">'
            .'<thead class="bg-gray-50/90 dark:bg-white/5"><tr>'
            .'<th class="px-3 py-2 text-left font-semibold">ID</th>'
            .'<th class="px-3 py-2 text-left font-semibold">Tipo</th>'
            .'<th class="px-3 py-2 text-left font-semibold">Total</th>'
            .'<th class="px-3 py-2 text-left font-semibold">Estatus</th>'
            .'<th class="px-3 py-2 text-left font-semibold">Documento</th>'
            .'<th class="px-3 py-2 text-left font-semibold">Creada</th>'
            .'</tr></thead><tbody>'.$rows.'</tbody></table></div>'
        );
    }

    /**
     * Opciones del select de estatus. «Anulada» solo aparece cuando su migración ya
     * está aplicada; mientras tanto no se ofrece en lugar de fallar al guardar.
     *
     * @return array<string, string>
     */
    public static function quoteStatusOptions(): array
    {
        $options = OperationQuoteGenerator::statusOptions();

        if (! CoordinationServiceQuoteAnnulment::isAvailable()) {
            unset($options[OperationQuoteGenerator::STATUS_ANNULLED]);
        }

        return $options;
    }

    /**
     * Motivo, analista y fecha de una cotización anulada, para el resumen.
     */
    public static function renderAnnulmentDetail(OperationQuoteGenerator $quote): string
    {
        if ($quote->status !== OperationQuoteGenerator::STATUS_ANNULLED) {
            return '';
        }

        $meta = collect([
            filled($quote->annulled_by_name) ? (string) $quote->annulled_by_name : null,
            $quote->annulled_at?->format('d/m/Y H:i'),
        ])->filter()->implode(' · ');

        return '<div class="mt-1 max-w-xs text-xs leading-snug text-gray-600 dark:text-gray-300">'
            .'<span class="font-semibold">Motivo:</span> '.e(filled($quote->annulment_reason) ? (string) $quote->annulment_reason : '—')
            .($meta !== '' ? '<div class="text-gray-500 dark:text-gray-400">'.e($meta).'</div>' : '')
            .'</div>';
    }

    /**
     * Texto de ayuda de una cotización cuyo estatus ya no puede cambiarse.
     */
    public static function lockedStatusHelperText(int $quoteId): string
    {
        $quote = OperationQuoteGenerator::query()->find($quoteId, ['id', 'status', 'annulled_by_name', 'annulled_at', 'annulment_reason']);

        if ($quote instanceof OperationQuoteGenerator && $quote->status === OperationQuoteGenerator::STATUS_ANNULLED) {
            return 'Cotización anulada'
                .(filled($quote->annulled_by_name) ? ' por '.$quote->annulled_by_name : '')
                .($quote->annulled_at !== null ? ' el '.$quote->annulled_at->format('d/m/Y H:i') : '')
                .'. Motivo: '.(filled($quote->annulment_reason) ? trim((string) $quote->annulment_reason) : '—');
        }

        return 'El estatus de esta cotización ya fue definido y no puede modificarse.';
    }

    public static function renderQuoteGeneratorPdfCell(OperationQuoteGenerator $quote): string
    {
        if (! filled($quote->quote_pdf_path)) {
            return '<span class="text-xs text-gray-500 dark:text-gray-400">Sin PDF</span>';
        }

        $pdfUrl = URL::to(Storage::url((string) $quote->quote_pdf_path));
        $downloadName = e(OperationQuoteGeneratorPdfService::filename($quote));

        return '<a href="'.e($pdfUrl).'" download="'.$downloadName.'" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 rounded-full border-b-2 border-primary-600 bg-primary-500/15 px-3 py-1.5 text-xs font-semibold text-primary-700 no-underline dark:border-primary-500 dark:bg-primary-500/25 dark:text-primary-300">'
            .'<svg class="size-3.5 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" /></svg>'
            .'Descargar'
            .'</a>';
    }

    public static function renderOperationQuotePreview(OperationQuoteGenerator $quote): HtmlString
    {
        $quote->loadMissing('supplier');

        $items = collect(is_array($quote->items) ? $quote->items : []);

        $itemRows = $items->map(function (array $item): string {
            return '<tr class="border-b border-gray-100 last:border-0 dark:border-white/10">'
                .'<td class="px-3 py-2">'.e((string) ($item['category'] ?? '—')).'</td>'
                .'<td class="px-3 py-2 font-medium">'.e((string) ($item['label'] ?? '—')).'</td>'
                .'<td class="px-3 py-2">'.e((string) ($item['detail'] ?? '—')).'</td>'
                .'<td class="px-3 py-2">'.e((string) ($item['coverage_label'] ?? '—')).'</td>'
                .'</tr>';
        })->implode('');

        $itemsTable = $items->isEmpty()
            ? '<p class="text-sm text-gray-600 dark:text-gray-300">Sin ítems registrados en la cotización.</p>'
            : '<div class="overflow-x-auto rounded-xl border border-gray-200/90 dark:border-white/10">'
                .'<table class="min-w-full divide-y divide-gray-100 text-sm dark:divide-white/10">'
                .'<thead class="bg-gray-50/90 dark:bg-white/5"><tr>'
                .'<th class="px-3 py-2 text-left font-semibold">Categoría</th>'
                .'<th class="px-3 py-2 text-left font-semibold">Ítem</th>'
                .'<th class="px-3 py-2 text-left font-semibold">Detalle</th>'
                .'<th class="px-3 py-2 text-left font-semibold">Cobertura</th>'
                .'</tr></thead><tbody>'.$itemRows.'</tbody></table></div>';

        return new HtmlString(
            '<div class="space-y-4 rounded-2xl border border-amber-200/70 bg-gradient-to-br from-amber-50/70 via-white to-white p-4 dark:border-amber-500/20 dark:from-amber-950/20 dark:via-zinc-900/90 dark:to-zinc-900/90">'
            .'<div class="flex flex-wrap items-start justify-between gap-3">'
            .'<div><p class="text-xs font-semibold uppercase tracking-wide text-amber-800/80 dark:text-amber-200/70">Cotización #'.e((string) $quote->id).'</p>'
            .'<p class="mt-1 text-sm font-semibold text-gray-900 dark:text-white">'.e((string) $quote->type_service).'</p></div>'
            .'<div class="text-right"><p class="text-xs text-gray-500 dark:text-gray-400">Total</p>'
            .'<p class="text-lg font-bold text-emerald-700 dark:text-emerald-300">'.e(self::formatManageQuoteAmountPreview((float) $quote->total)).'</p>'
            .'<p class="text-xs text-gray-500 dark:text-gray-400">'.e(self::formatManageQuoteAmountPreview((float) $quote->costo_bolivares, 'VES')).'</p></div>'
            .'</div>'
            .'<div class="grid gap-3 sm:grid-cols-3">'
            .self::manageQuoteSummaryRow('Costo base', self::formatManageQuoteAmountPreview((float) $quote->costo_dolares), 'slate')
            .self::manageQuoteSummaryRow(
                'Ganancia',
                self::formatManageQuoteAmountPreview(round((float) $quote->total - (float) $quote->costo_dolares, 2))
                    .' · '.number_format((float) $quote->porcentaje_ganancia, 2, '.', '').'%',
                'amber'
            )
            .self::manageQuoteSummaryRow('Total', self::formatManageQuoteAmountPreview((float) $quote->total), 'slate')
            .'</div>'
            .self::renderQuoteInvoicePreviewBlock($quote)
            .self::renderQuoteSupplierPreviewBlock($quote)
            .$itemsTable
            .(filled($quote->observations)
                ? '<div class="rounded-xl border border-amber-200/80 bg-amber-50/60 px-3 py-2.5 dark:border-amber-500/20 dark:bg-amber-950/20">'
                    .'<p class="text-xs font-semibold uppercase tracking-wide text-amber-800/80 dark:text-amber-200/70">Observaciones</p>'
                    .'<p class="mt-1 whitespace-pre-wrap text-sm text-gray-700 dark:text-gray-200">'.e((string) $quote->observations).'</p>'
                    .'</div>'
                : '')
            .'</div>'
        );
    }

    /**
     * Si la cotización genera factura al aprobarse, a quién y si ya se emitió.
     */
    public static function renderQuoteInvoicePreviewBlock(OperationQuoteGenerator $quote): string
    {
        if (! (bool) $quote->generates_invoice) {
            return '';
        }

        $invoiceNumber = filled($quote->operation_medication_invoice_id)
            ? \App\Models\OperationMedicationInvoice::query()->whereKey($quote->operation_medication_invoice_id)->first(['id', 'invoice_number', 'manual_invoice_number'])?->displayNumber()
            : null;
        $payer = \App\Models\OperationMedicationInvoice::payerLabel($quote->invoice_payer_type) ?? 'Responsable';

        return '<div class="rounded-xl border border-sky-200/80 bg-sky-50/60 px-3 py-2.5 text-sm dark:border-sky-500/25 dark:bg-sky-950/20">'
            .'<p class="text-xs font-semibold uppercase tracking-wide text-sky-800/80 dark:text-sky-200/70">'
            .e($invoiceNumber !== null ? 'Factura '.$invoiceNumber : 'Genera factura al aprobarse').'</p>'
            .'<p class="mt-1 text-gray-800 dark:text-gray-100"><span class="font-semibold">'.e($payer).':</span> '
            .e((string) $quote->invoice_payer_name)
            .(filled($quote->invoice_payer_identification) ? ' · '.e((string) $quote->invoice_payer_identification) : '')
            .'</p>'
            .'<p class="mt-0.5 text-xs text-gray-600 dark:text-gray-300">'.e((string) $quote->invoice_payer_address).'</p>'
            .'</div>';
    }

    public static function renderQuoteSupplierPreviewBlock(OperationQuoteGenerator $quote): string
    {
        $quote->loadMissing('supplier');

        $supplierName = filled($quote->supplier?->name)
            ? (string) $quote->supplier->name
            : null;
        $supplierAddress = filled($quote->supplier_address)
            ? trim((string) $quote->supplier_address)
            : null;

        if ($supplierName === null && $supplierAddress === null) {
            return '';
        }

        return '<div class="rounded-xl border border-sky-200/80 bg-sky-50/60 px-3 py-2.5 dark:border-sky-500/20 dark:bg-sky-950/20">'
            .'<p class="text-xs font-semibold uppercase tracking-wide text-sky-800/80 dark:text-sky-200/70">Proveedor</p>'
            .($supplierName !== null
                ? '<p class="mt-1 text-sm font-semibold text-gray-900 dark:text-white">'.e($supplierName).'</p>'
                : '')
            .($supplierAddress !== null
                ? '<p class="mt-1 text-sm text-gray-600 dark:text-gray-300">'.e($supplierAddress).'</p>'
                : '')
            .'</div>';
    }

    /**
     * @return array<int, string>
     */
    public static function pendingQuoteApprovalOptions(OperationCoordinationService $record): array
    {
        return self::coordinationQuotes($record)
            ->filter(fn (OperationQuoteGenerator $quote): bool => self::isQuotePendingForApproval($quote))
            ->mapWithKeys(fn (OperationQuoteGenerator $quote): array => [
                $quote->id => '#'.$quote->id.' · '.(string) $quote->type_service.' · '.self::formatManageQuoteAmountPreview((float) $quote->total),
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function pendingQuoteApprovalDescriptions(OperationCoordinationService $record): array
    {
        return self::coordinationQuotes($record)
            ->filter(fn (OperationQuoteGenerator $quote): bool => self::isQuotePendingForApproval($quote))
            ->mapWithKeys(fn (OperationQuoteGenerator $quote): array => [
                $quote->id => 'Creada '.(optional($quote->created_at)->format('d/m/Y H:i') ?? '—'),
            ])
            ->all();
    }

    public static function hasPendingQuotesForApproval(OperationCoordinationService $record): bool
    {
        return self::pendingQuoteApprovalOptions($record) !== [];
    }

    /**
     * @return Collection<int, OperationQuoteGenerator>
     */
    public static function pendingQuotesForApproval(OperationCoordinationService $record): Collection
    {
        return self::coordinationQuotes($record)
            ->load('supplier')
            ->filter(fn (OperationQuoteGenerator $quote): bool => self::isQuotePendingForApproval($quote))
            ->values();
    }

    public static function resolveBcvRateFromQuote(OperationQuoteGenerator $quote): ?float
    {
        $totalUsd = (float) ($quote->total ?? 0);

        if ($totalUsd > 0 && (float) ($quote->costo_bolivares ?? 0) > 0) {
            return round((float) $quote->costo_bolivares / $totalUsd, 4);
        }

        // Sin total (p. ej. una cotización RETAIL registrada con los precios por completar) no hay de
        // dónde deducir la tasa: la oficial del día en caché y, si no, la API.
        $rate = BcvOfficialRate::cached() ?? OperationCoordinationServicesTable::referenciaTasaBcvDesdeApi();

        return $rate !== null && $rate > 0 ? $rate : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function syncQuoteStatusesFromFormData(array &$data, OperationCoordinationService $record): void
    {
        $selected = array_map(intval(...), (array) ($data['selected_pending_quote_ids'] ?? []));
        $entries = is_array($data['quote_statuses'] ?? null) ? $data['quote_statuses'] : [];
        $lastSelectedForOrder = 0;

        foreach ($entries as $index => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $quoteId = (int) ($entry['quote_id'] ?? 0);
            $hasOrder = (bool) ($entry['has_service_order'] ?? false);
            $statusLocked = (bool) ($entry['status_locked'] ?? false);
            $status = (string) ($entry['status'] ?? OperationQuoteGenerator::STATUS_PENDING);

            if ($statusLocked) {
                continue;
            }

            if (! $hasOrder && $status === OperationQuoteGenerator::STATUS_PENDING && in_array($quoteId, $selected, true)) {
                $entries[$index]['status'] = OperationQuoteGenerator::STATUS_APPROVED;
                $lastSelectedForOrder = $quoteId;
            }
        }

        $data['quote_statuses'] = $entries;

        if ($lastSelectedForOrder > 0 && count($selected) === 1) {
            $data = self::prefillServiceOrderFormDataFromQuote($data, $record, $lastSelectedForOrder);

            return;
        }

        if ($selected === []) {
            $data['approved_quote_id'] = null;

            return;
        }

        $data['approved_quote_id'] = (int) $selected[array_key_last($selected)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function prefillServiceOrderFormDataFromQuote(
        array $data,
        OperationCoordinationService $record,
        int $quoteId
    ): array {
        $quote = OperationQuoteGenerator::query()->find($quoteId);

        if (! $quote instanceof OperationQuoteGenerator || filled($quote->operation_service_order_id)) {
            return $data;
        }

        $data['approved_quote_id'] = $quote->id;
        $data['order_number'] = self::nextServiceOrderNumber();
        $data['telemedicine_priority_id'] = $record->telemedicine_priority_id;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function updatePendingQuote(
        OperationQuoteGenerator $quote,
        OperationCoordinationService $record,
        array $data
    ): bool {
        if (! self::isQuotePendingForApproval($quote)) {
            Notification::make()
                ->title('Cotización no editable')
                ->body('Solo puede editar cotizaciones pendientes sin orden de servicio vinculada.')
                ->warning()
                ->send();

            return false;
        }

        $lineItems = (array) ($data['edit_quote_line_items'] ?? []);
        $bcvRate = OperationCoordinationServicesTable::decimalOrNull($data['edit_quote_bcv_rate'] ?? null)
            ?? self::resolveBcvRateFromQuote($quote);
        $supplierId = (int) ($data['edit_quote_supplier_id'] ?? 0);
        $percentageError = QuoteLinePricing::validationMessage($lineItems);

        if ($percentageError !== null) {
            Notification::make()
                ->title('% de utilidad no válido')
                ->body($percentageError)
                ->warning()
                ->send();

            return false;
        }

        // Se valida con las filas del formulario antes de escribir nada; los ítems se aplican después,
        // en la transacción (ver QuoteItemsEditor).
        $rows = array_values(array_filter($lineItems, fn (mixed $row): bool => is_array($row) && filled($row['key'] ?? null)));

        if ($rows === []) {
            Notification::make()
                ->title('Cotización sin ítems')
                ->body('Deje al menos un ítem en la cotización.')
                ->warning()
                ->send();

            return false;
        }

        if (! self::pricesAreComplete($rows, $bcvRate)) {
            Notification::make()
                ->title('Datos incompletos')
                ->body('Indique el precio del proveedor (mayor a cero) de cada ítem y revise la tasa BCV de la cotización.')
                ->warning()
                ->send();

            return false;
        }

        if ($supplierId <= 0) {
            Notification::make()
                ->title('Proveedor requerido')
                ->body('Seleccione el proveedor de la cotización.')
                ->warning()
                ->send();

            return false;
        }

        $invoice = [
            'generates_invoice' => false,
            'invoice_payer_type' => null,
            'invoice_payer_name' => null,
            'invoice_payer_identification' => null,
            'invoice_payer_address' => null,
            'invoice_payer_phone' => null,
            'invoice_payer_email' => null,
        ];

        $wantsInvoice = (bool) ($data['edit_quote_generates_invoice'] ?? false)
            && ! (bool) $quote->is_courtesy
            && QuoteInvoiceIssuer::supportsServiceType($quote->type_service)
            && MedicationInvoiceWizard::userCanInvoice();

        $keepsOtherPayer = ($data['edit_quote_invoice_payer_type'] ?? null) === OperationMedicationInvoice::PAYER_OTHER
            && $quote->invoice_payer_type === OperationMedicationInvoice::PAYER_OTHER;

        if ($wantsInvoice && $keepsOtherPayer) {
            // «Otro pagador» (registro RETAIL): no se edita aquí; se conservan los datos congelados.
            $invoice = ['generates_invoice' => true, ...$quote->only(array_diff(array_keys($invoice), ['generates_invoice']))];
        } elseif ($wantsInvoice) {
            try {
                $invoice = ['generates_invoice' => true, ...QuoteInvoicePayer::snapshot(
                    $record,
                    is_string($data['edit_quote_invoice_payer_type'] ?? null) ? $data['edit_quote_invoice_payer_type'] : null,
                    $data['edit_quote_invoice_payer_address'] ?? null,
                    $data['edit_quote_invoice_payer_phone'] ?? null,
                    $data['edit_quote_invoice_payer_email'] ?? null,
                )];
            } catch (MedicationInvoiceException $exception) {
                Notification::make()
                    ->title('Factura de la cotización')
                    ->body($exception->getMessage())
                    ->warning()
                    ->send();

                return false;
            }
        } elseif (! MedicationInvoiceWizard::userCanInvoice() && (bool) $quote->generates_invoice) {
            // Sin permiso de facturar no se ve el bloque: se conserva lo que decidió quien sí lo tiene.
            $invoice = $quote->only(array_keys($invoice));
        }

        $supplierAddress = filled($data['edit_quote_supplier_address'] ?? null)
            ? trim((string) $data['edit_quote_supplier_address'])
            : CoordinationServiceItemsManager::resolveManageQuoteSupplierAddress($supplierId);
        $observations = filled($data['edit_quote_observations'] ?? null) ? trim((string) $data['edit_quote_observations']) : null;
        $actor = Auth::user();
        $actorId = $actor !== null ? (int) $actor->getKey() : null;
        $userName = filled($actor?->name) ? (string) $actor->name : 'SISTEMA';

        try {
            // Todo o nada: crear los ítems nuevos, cambiar estados y guardar la cotización.
            $outcome = DB::transaction(function () use ($quote, $record, $rows, $bcvRate, $supplierId, $supplierAddress, $observations, $invoice, $actorId, $userName): array {
                $locked = OperationQuoteGenerator::query()->whereKey($quote->getKey())->lockForUpdate()->first();

                if (! $locked instanceof OperationQuoteGenerator || ! self::isQuotePendingForApproval($locked)) {
                    throw new ServiceOrderFlowException('La cotización ya no está pendiente por aprobar: otro analista la aprobó o la cambió. Recargue la página.');
                }

                $plan = QuoteItemsEditor::apply($record, $locked, $rows, $actorId);
                $byKey = collect([
                    ...self::mergeQuoteLineItemsIntoItemsPayload($locked, $plan['rows'], (float) $bcvRate),
                    ...CoordinationServiceItemsManager::buildManageQuoteItemsPayload($record, $plan['added_keys'], $plan['rows']),
                ])->keyBy('key');
                $ordered = collect($plan['rows'])
                    ->map(fn (array $row): ?array => $byKey->get((string) $row['key']))
                    ->filter()
                    ->map(fn (array $item): array => [
                        ...$item,
                        'unit_price_ves' => $item['unit_price_ves'] ?? (is_numeric($item['unit_price_usd'] ?? null) ? round((float) $item['unit_price_usd'] * (float) $bcvRate, 2) : null),
                    ])
                    ->values()
                    ->all();

                if (count($ordered) !== count($plan['rows'])) {
                    throw new ServiceOrderFlowException('Algunos ítems ya no están en la coordinación. Recargue la página e intente de nuevo.');
                }

                $updatedItems = CoordinationServiceItemsManager::withSalePrices($ordered, $bcvRate);
                $totals = QuoteLinePricing::totals($updatedItems);

                if (! self::pricesAreComplete($updatedItems, $bcvRate)) {
                    throw new ServiceOrderFlowException('Indique el precio del proveedor (mayor a cero) de cada ítem y revise la tasa BCV de la cotización.');
                }

                $changes = $plan['added'] !== [] || $plan['removed'] !== []
                    ? QuoteItemsEditor::changesText($locked, $plan['added'], $plan['removed'], $userName)
                    : null;

                ServiceOrderFlowTrace::withContext(['action' => 'Editar cotización', 'reason' => $changes], fn (): bool => $locked->update([
                    'supplier_id' => $supplierId,
                    'supplier_address' => $supplierAddress,
                    'observations' => $observations,
                    'items' => $updatedItems,
                    'costo_dolares' => (float) $totals['cost'],
                    'costo_bolivares' => round((float) $totals['total'] * (float) $bcvRate, 2),
                    'porcentaje_ganancia' => $totals['effective_percentage'] ?? 0.0,
                    'subtotal' => (float) $totals['cost'],
                    'total' => (float) $totals['total'],
                    ...$invoice,
                    'updated_by' => $userName,
                ]));

                QuoteItemsEditor::logChanges($locked, $plan['added'], $plan['removed'], $userName, $actorId);

                return ['quote' => $locked, 'totals' => $totals];
            });
        } catch (ServiceOrderFlowException $exception) {
            Notification::make()
                ->title('No se guardó la cotización')
                ->body($exception->getMessage().' No se cambió nada.')
                ->warning()
                ->persistent()
                ->send();

            return false;
        }

        $quote = $outcome['quote'];
        $totals = $outcome['totals'];

        $quote->update([
            'quote_pdf_path' => OperationQuoteGeneratorPdfService::store($quote->fresh(), $record, $bcvRate),
        ]);

        AccountsReceivableManager::syncFromQuote($quote->fresh() ?? $quote);

        $record->neto = (float) $totals['cost'];
        $record->porcen_tdec = $totals['effective_percentage'] ?? 0.0;
        $record->quote_price = (float) $totals['total'];
        $record->updated_by = $userName;
        $record->save();

        return true;
    }

    /**
     * Todas las líneas con precio del proveedor y cantidad, total mayor que cero y tasa BCV.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    private static function pricesAreComplete(array $lines, ?float $bcvRate): bool
    {
        $totals = QuoteLinePricing::totals(CoordinationServiceItemsManager::withSalePrices($lines, $bcvRate));

        return $lines !== []
            && $totals['cost'] !== null && $totals['cost'] > 0
            && $totals['priced'] === $totals['count']
            && $bcvRate !== null && $bcvRate > 0;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lineItems
     * @return array<int, array<string, mixed>>
     */
    private static function mergeQuoteLineItemsIntoItemsPayload(
        OperationQuoteGenerator $quote,
        array $lineItems,
        float $bcvRate
    ): array {
        $original = collect(is_array($quote->items) ? $quote->items : [])->keyBy('key');

        return collect($lineItems)
            ->filter(fn (mixed $line): bool => is_array($line) && $original->has((string) ($line['key'] ?? '')))
            ->map(function (array $line) use ($original, $bcvRate): array {
                $key = (string) ($line['key'] ?? '');
                $orig = $original->get($key, []);
                $unitUsd = OperationCoordinationServicesTable::decimalOrNull($line['unit_price_usd'] ?? null);
                $unitVes = OperationCoordinationServicesTable::decimalOrNull($line['unit_price_ves'] ?? null)
                    ?? ($unitUsd !== null ? round($unitUsd * $bcvRate, 2) : null);

                return array_merge(is_array($orig) ? $orig : [], [
                    QuoteLinePricing::QUANTITY_KEY => QuoteLinePricing::storedQuantity(['key' => $key, QuoteLinePricing::QUANTITY_KEY => $line[QuoteLinePricing::QUANTITY_KEY] ?? null]),
                    'unit_price_usd' => $unitUsd,
                    'unit_price_ves' => $unitVes,
                    'profit_percentage' => QuoteLinePricing::percentage($line['profit_percentage'] ?? null),
                ]);
            })
            ->values()
            ->all();
    }

    /**
     * Cantidad cotizada por medicamento (id de `telemedicine_patient_medications` => unidades).
     *
     * @return array<int, int>
     */
    public static function quotedMedicationQuantities(OperationQuoteGenerator $quote): array
    {
        $quantities = [];

        foreach ((array) $quote->items as $item) {
            if (! is_array($item) || ! QuoteLinePricing::quantityApplies($item['key'] ?? null)) {
                continue;
            }

            $id = ClinicalServiceCatalog::idFromKey((string) $item['key']);
            $quantity = QuoteLinePricing::quantity($item);

            if ($id > 0 && $quantity !== null) {
                $quantities[$id] = $quantity;
            }
        }

        return $quantities;
    }

    public static function isQuotePendingForApproval(OperationQuoteGenerator $quote): bool
    {
        return ($quote->status ?? OperationQuoteGenerator::STATUS_PENDING) === OperationQuoteGenerator::STATUS_PENDING
            && blank($quote->operation_service_order_id);
    }

    public static function quoteStatusUpdateIsLocked(OperationQuoteGenerator $quote): bool
    {
        if (filled($quote->operation_service_order_id)) {
            return true;
        }

        return OperationQuoteGenerator::isTerminalStatus($quote->status);
    }

    public static function shouldShowQuoteInManagementRepeater(Get $get, mixed $selectedPendingIds): bool
    {
        if ((bool) $get('has_service_order')) {
            return true;
        }

        $status = (string) ($get('status') ?? OperationQuoteGenerator::STATUS_PENDING);

        if ($status !== OperationQuoteGenerator::STATUS_PENDING) {
            return true;
        }

        $quoteId = (int) $get('quote_id');
        $selected = array_map(intval(...), is_array($selectedPendingIds) ? $selectedPendingIds : []);

        return in_array($quoteId, $selected, true);
    }

    public static function syncQuoteStatusesFromPendingSelection(Get $get, Set $set, OperationCoordinationService $record): void
    {
        $selected = array_map(intval(...), (array) ($get('selected_pending_quote_ids') ?? []));
        $entries = is_array($get('quote_statuses')) ? $get('quote_statuses') : [];
        $updated = [];
        $lastSelectedForOrder = 0;

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $quoteId = (int) ($entry['quote_id'] ?? 0);
            $hasOrder = (bool) ($entry['has_service_order'] ?? false);
            $status = (string) ($entry['status'] ?? OperationQuoteGenerator::STATUS_PENDING);

            if (! $hasOrder && $status === OperationQuoteGenerator::STATUS_PENDING) {
                if (in_array($quoteId, $selected, true)) {
                    $entry['status'] = OperationQuoteGenerator::STATUS_APPROVED;
                    $lastSelectedForOrder = $quoteId;
                }
            }

            $updated[] = $entry;
        }

        $set('quote_statuses', $updated);

        if ($lastSelectedForOrder > 0 && count($selected) === 1) {
            self::prefillServiceOrderFormFromQuote($set, $record, $lastSelectedForOrder);

            return;
        }

        if (count($selected) === 0) {
            $set('approved_quote_id', null);

            return;
        }

        $set('approved_quote_id', (int) $selected[array_key_last($selected)]);
    }

    public static function syncSelectedPendingQuotesFromStatusChange(Get $get, Set $set, int $quoteId, ?string $status): void
    {
        $selected = array_map(intval(...), (array) ($get('selected_pending_quote_ids') ?? []));

        if ($status === OperationQuoteGenerator::STATUS_APPROVED && ! in_array($quoteId, $selected, true)) {
            $selected[] = $quoteId;
            $set('selected_pending_quote_ids', array_values(array_unique($selected)));

            return;
        }

        if (! in_array($status, [OperationQuoteGenerator::STATUS_APPROVED], true)) {
            $set(
                'selected_pending_quote_ids',
                array_values(array_filter($selected, fn (int $id): bool => $id !== $quoteId))
            );
        }

        if (in_array($status, [OperationQuoteGenerator::STATUS_PRIVATE_CARE, OperationQuoteGenerator::STATUS_ANNULLED], true)) {
            $set('approved_quote_id', null);
        }

        if ($status !== OperationQuoteGenerator::STATUS_ANNULLED) {
            $set('annulment_reason', null);
        }
    }

    public static function multiOrderCreationNotice(Get $get): HtmlString
    {
        $quoteIds = self::approvedQuoteIdsPendingOrderInForm($get('quote_statuses'));

        if (count($quoteIds) <= 1) {
            return new HtmlString('');
        }

        $types = OperationQuoteGenerator::query()
            ->whereIn('id', $quoteIds)
            ->pluck('type_service')
            ->unique()
            ->values();

        if ($types->count() > 1) {
            return new HtmlString(
                '<div class="rounded-xl border border-rose-200/90 bg-rose-50/90 px-4 py-3 text-sm text-rose-950 dark:border-rose-500/30 dark:bg-rose-950/35 dark:text-rose-50">'
                .'Las cotizaciones seleccionadas deben ser del mismo tipo de servicio para crear órdenes en un solo guardado. Ajuste la selección o guarde por separado.'
                .'</div>'
            );
        }

        return new HtmlString(
            '<div class="rounded-xl border border-sky-200/90 bg-sky-50/90 px-4 py-3 text-sm text-sky-950 dark:border-sky-500/30 dark:bg-sky-950/35 dark:text-sky-50">'
            .'Se crearán <strong>'.count($quoteIds).'</strong> órdenes de servicio (tipo <strong>'.e((string) $types->first()).'</strong>) con los mismos datos operativos y números consecutivos.'
            .'</div>'
        );
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $quoteStatuses
     * @return array<int>
     */
    public static function approvedQuoteIdsPendingOrderInForm(mixed $quoteStatuses): array
    {
        if (! is_array($quoteStatuses)) {
            return [];
        }

        return collect($quoteStatuses)
            ->filter(
                fn (array $entry): bool => ($entry['status'] ?? null) === OperationQuoteGenerator::STATUS_APPROVED
                    && ! (bool) ($entry['has_service_order'] ?? false)
            )
            ->map(fn (array $entry): int => (int) ($entry['quote_id'] ?? 0))
            ->filter(fn (int $quoteId): bool => $quoteId > 0)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function applyPendingSelectionToFormData(array $data): array
    {
        $selected = array_map(intval(...), (array) ($data['selected_pending_quote_ids'] ?? []));
        $entries = is_array($data['quote_statuses'] ?? null) ? $data['quote_statuses'] : [];

        foreach ($entries as $index => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $quoteId = (int) ($entry['quote_id'] ?? 0);
            $hasOrder = (bool) ($entry['has_service_order'] ?? false);
            $statusLocked = (bool) ($entry['status_locked'] ?? false);
            $status = (string) ($entry['status'] ?? OperationQuoteGenerator::STATUS_PENDING);

            if ($statusLocked) {
                continue;
            }

            if (! $hasOrder && $status === OperationQuoteGenerator::STATUS_PENDING && in_array($quoteId, $selected, true)) {
                $entries[$index]['status'] = OperationQuoteGenerator::STATUS_APPROVED;
            }
        }

        $data['quote_statuses'] = $entries;

        return $data;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $quoteStatuses
     */
    public static function hasApprovedQuotePendingOrderInForm(mixed $quoteStatuses): bool
    {
        if (! is_array($quoteStatuses)) {
            return false;
        }

        return collect($quoteStatuses)->contains(
            fn (array $entry): bool => ($entry['status'] ?? null) === OperationQuoteGenerator::STATUS_APPROVED
                && ! (bool) ($entry['has_service_order'] ?? false)
        );
    }

    public static function approvedQuoteServiceType(int $quoteId): ?string
    {
        if ($quoteId <= 0) {
            return null;
        }

        return OperationQuoteGenerator::query()->whereKey($quoteId)->value('type_service');
    }

    /**
     * Qué contacto de cita falta en la ficha del proveedor de la cotización y debe pedirse a mano.
     * Sin cotización o sin proveedor no hay ficha de la que tomarlos, así que se piden ambos.
     *
     * @return array{email: bool, phone: bool}
     */
    public static function approvedQuoteMissingSupplierContacts(int $quoteId): array
    {
        $quote = $quoteId > 0
            ? OperationQuoteGenerator::query()
                ->with('supplier:id,correo_principal,personal_phone,local_phone')
                ->find($quoteId, ['id', 'supplier_id'])
            : null;

        $contacts = MedicalAppointmentManager::resolveSupplierNotifyContacts($quote?->supplier);

        return [
            'email' => $contacts['email'] === null,
            'phone' => $contacts['phone'] === null,
        ];
    }

    public static function approvedQuoteOrderNotice(int $quoteId): HtmlString
    {
        $quote = OperationQuoteGenerator::query()->with('supplier')->find($quoteId);

        if (! $quote instanceof OperationQuoteGenerator) {
            return new HtmlString(
                '<div class="rounded-xl border border-amber-200/80 bg-amber-50/80 px-4 py-3 text-sm text-amber-950 dark:border-amber-500/25 dark:bg-amber-950/25 dark:text-amber-50">Seleccione una cotización aprobada para completar la orden de servicio.</div>'
            );
        }

        $providerLine = filled($quote->supplier?->name)
            ? '<p class="mt-2 text-sm opacity-90">Proveedor asignado en cotización: <strong>'.e((string) $quote->supplier->name).'</strong>'
                .(filled($quote->supplier_address)
                    ? ' · '.e((string) $quote->supplier_address)
                    : '')
                .'</p>'
            : '<p class="mt-2 text-sm text-amber-800/90 dark:text-amber-200/80">Esta cotización no tiene proveedor asignado. Edítela antes de crear la orden.</p>';

        return new HtmlString(
            '<div class="rounded-2xl border border-emerald-200/90 bg-gradient-to-br from-emerald-50/95 to-white px-4 py-3 text-sm text-emerald-950 dark:border-emerald-500/30 dark:from-emerald-950/35 dark:to-zinc-900/90 dark:text-emerald-50">'
            .'<p class="font-semibold">Orden para cotización #'.e((string) $quote->id).'</p>'
            .'<p class="mt-1 opacity-90">Tipo <strong>'.e((string) $quote->type_service).'</strong> · Total '.e(self::formatManageQuoteAmountPreview((float) $quote->total)).'. Los campos operativos se completaron automáticamente y puede ajustarlos antes de guardar.</p>'
            .$providerLine
            .'</div>'
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    public static function mergeOrderDataWithQuoteProvider(array $data, OperationQuoteGenerator $quote): ?array
    {
        $quote->loadMissing('supplier');

        if (! filled($quote->supplier_id)) {
            Notification::make()
                ->title('Orden de servicio')
                ->body('La cotización #'.$quote->id.' no tiene proveedor asignado. Edite la cotización y seleccione un proveedor antes de crear la orden.')
                ->warning()
                ->send();

            return null;
        }

        return array_merge($data, [
            'supplier_id' => (int) $quote->supplier_id,
            'doctor_nurse_id' => null,
            'supplier_external' => null,
            'register_unregistered_provider' => false,
            'unregistered_provider_type' => null,
            'unregistered_name' => null,
            'unregistered_rif' => null,
            'unregistered_phone' => null,
            'unregistered_correo_principal' => null,
            'unregistered_ubicacion_principal' => null,
        ]);
    }

    public static function prefillServiceOrderFormFromQuote(Set $set, OperationCoordinationService $record, int $quoteId): void
    {
        $quote = OperationQuoteGenerator::query()->find($quoteId);

        if (! $quote instanceof OperationQuoteGenerator || filled($quote->operation_service_order_id)) {
            return;
        }

        $set('approved_quote_id', $quote->id);
        $set('order_number', self::nextServiceOrderNumber());
        $set('supplier_notify_email', null);
        $set('supplier_notify_phone', null);
        $set('telemedicine_priority_id', $record->telemedicine_priority_id);
    }

    /**
     * Descripción que el sistema guarda en la orden creada desde una cotización.
     *
     * Sale impresa en el PDF que recibe el proveedor: no lleva montos, porque el
     * total de la cotización es el precio de venta de TDG (costo + ganancia).
     */
    public static function serviceOrderDescriptionForQuote(OperationQuoteGenerator $quote): string
    {
        return sprintf(
            'Orden por cotización #%d · %s · %d ítem(s)',
            $quote->id,
            $quote->type_service,
            count(is_array($quote->items) ? $quote->items : [])
        );
    }

    /**
     * @return int|null ID de la orden creada (> 0), 0 si guardó sin crear orden, null si la validación falló.
     */
    public static function save(OperationCoordinationService $record, array $data): ?int
    {
        $data = self::applyPendingSelectionToFormData($data);
        $entries = is_array($data['quote_statuses'] ?? null) ? $data['quote_statuses'] : [];
        $quotesPendingOrder = self::approvedQuoteIdsPendingOrderInForm($entries);
        $shouldCreateOrder = $quotesPendingOrder !== [];

        if ($shouldCreateOrder) {
            if (blank($data['order_number'] ?? null)) {
                Notification::make()
                    ->title('Orden de servicio')
                    ->body('Complete el número de la orden para las cotizaciones aprobadas.')
                    ->warning()
                    ->send();

                return null;
            }

            $types = OperationQuoteGenerator::query()
                ->whereIn('id', $quotesPendingOrder)
                ->pluck('type_service')
                ->unique();

            if ($types->count() > 1) {
                Notification::make()
                    ->title('Orden de servicio')
                    ->body('Las cotizaciones aprobadas pendientes de orden deben ser del mismo tipo de servicio para guardar en un solo paso.')
                    ->warning()
                    ->send();

                return null;
            }
        }

        self::$issuedInvoiceNumbers = [];
        self::$issuedInvoices = [];
        self::$annulmentOutcomes = [];
        $ordersCreated = 0;
        $createdOrderId = 0;
        $privateCareItemsFinalized = 0;
        $contadoQuoteIds = [];

        try {
            self::assertQuotesCanBecomeOrders($record, $quotesPendingOrder);
        } catch (ServiceOrderFlowException $exception) {
            self::notifyApprovalBlocked($record, $quotesPendingOrder, $exception->getMessage());

            return null;
        }

        try {
            DB::transaction(function () use ($record, $data, $entries, $shouldCreateOrder, $quotesPendingOrder, &$ordersCreated, &$createdOrderId, &$privateCareItemsFinalized, &$contadoQuoteIds): void {
                // Serializa las aprobaciones de una misma coordinación: dos analistas no
                // pueden convertir a la vez cotizaciones de los mismos ítems en órdenes.
                OperationCoordinationService::query()->lockForUpdate()->find($record->getKey());

                if ($shouldCreateOrder) {
                    self::assertQuotesCanBecomeOrders($record, $quotesPendingOrder);
                }

                self::persistQuoteStatusesAndOrders($record, $data, $entries, $shouldCreateOrder, $quotesPendingOrder, $ordersCreated, $createdOrderId, $privateCareItemsFinalized, $contadoQuoteIds);
            });
        } catch (QuoteAnnulmentException $exception) {
            Notification::make()
                ->title('No se anuló la cotización')
                ->body($exception->getMessage().' No se guardó ningún cambio.')
                ->warning()
                ->persistent()
                ->send();

            return null;
        } catch (ServiceOrderFlowException $exception) {
            self::notifyApprovalBlocked($record, $quotesPendingOrder, $exception->getMessage());

            return null;
        }

        return self::finishSave($ordersCreated, $createdOrderId, $privateCareItemsFinalized, $contadoQuoteIds);
    }

    /**
     * Comprueba que cada cotización aprobada pueda convertirse en orden sin duplicar
     * servicio: sus ítems existen, no están cerrados y no están en otra orden vigente.
     *
     * @param  list<int>  $quoteIds
     *
     * @throws ServiceOrderFlowException
     */
    public static function assertQuotesCanBecomeOrders(OperationCoordinationService $record, array $quoteIds): void
    {
        /** @var array<string, string> $quoteByItemKey */
        $quoteByItemKey = [];

        foreach ($quoteIds as $quoteId) {
            $quote = OperationQuoteGenerator::query()->find($quoteId);

            if (! $quote instanceof OperationQuoteGenerator) {
                throw new ServiceOrderFlowException('La cotización '.ServiceOrderFlowTrace::quoteLabel($quoteId).' ya no existe.');
            }

            $reason = self::approvalBlockReason($record, $quote);

            if ($reason !== null) {
                throw new ServiceOrderFlowException($reason);
            }

            foreach (is_array($quote->items) ? $quote->items : [] as $item) {
                $key = is_array($item) ? trim((string) ($item['key'] ?? '')) : '';

                if ($key === '') {
                    continue;
                }

                if (isset($quoteByItemKey[$key])) {
                    throw new ServiceOrderFlowException(sprintf(
                        'El ítem «%s» está en las cotizaciones %s y %s. Apruebe solo una; si no, el servicio quedaría en dos órdenes.',
                        trim((string) ($item['label'] ?? $key)),
                        $quoteByItemKey[$key],
                        ServiceOrderFlowTrace::quoteLabel($quote),
                    ));
                }

                $quoteByItemKey[$key] = ServiceOrderFlowTrace::quoteLabel($quote);
            }
        }
    }

    /**
     * Por qué la cotización no puede convertirse en orden, o null si puede.
     */
    public static function approvalBlockReason(OperationCoordinationService $record, OperationQuoteGenerator $quote): ?string
    {
        $label = ServiceOrderFlowTrace::quoteLabel($quote);

        if (in_array(mb_strtoupper(trim((string) $quote->status)), [OperationQuoteGenerator::STATUS_REJECTED, OperationQuoteGenerator::STATUS_PRIVATE_CARE, OperationQuoteGenerator::STATUS_ANNULLED], true)) {
            return 'La cotización '.$label.' está '.$quote->status.' y no puede generar una orden. Registre una nueva cotización.';
        }

        if (filled($quote->operation_service_order_id)) {
            return 'La cotización '.$label.' ya generó la orden '.ServiceOrderFlowTrace::orderLabel((int) $quote->operation_service_order_id).'.';
        }

        $quoteItems = collect(is_array($quote->items) ? $quote->items : [])
            ->filter(fn (mixed $item): bool => is_array($item) && is_string($item['key'] ?? null) && $item['key'] !== '')
            ->values();

        if ($quoteItems->isEmpty()) {
            return 'La cotización '.$label.' no tiene ítems: no se puede generar una orden con ella.';
        }

        $unpriced = QuoteLinePricing::usesItemPricing($quote->items) ? QuoteLinePricing::unpricedCount($quoteItems->all()) : 0;

        if ($unpriced > 0) {
            return 'La cotización '.$label.' tiene '.($unpriced === 1 ? '1 ítem' : $unpriced.' ítems').' sin precio del proveedor. Edítela, complete los precios y luego apruébela.';
        }

        $records = OperationCoordinationServicesTable::selectedServiceOrderRecordsByType(
            $record,
            OperationCoordinationServicesTable::managementKeysToNumericIds($quoteItems->pluck('key')->all()),
            (string) $quote->type_service
        );

        if ($records->count() < $quoteItems->count()) {
            return 'Algunos ítems de la cotización '.$label.' ya no existen en la coordinación. Registre una nueva cotización con los ítems vigentes.';
        }

        foreach ($records as $item) {
            $status = mb_strtoupper(trim((string) ($item->status ?? '')));

            if (in_array($status, ['FINALIZADO', 'CANCELADA', 'CANCELADO'], true)) {
                return 'Un ítem de la cotización '.$label.' ya está '.$status.': no puede generarse una orden con él.';
            }
        }

        $activeOrderByItem = OperationServiceOrder::query()
            ->where('operation_coordination_service_id', $record->getKey())
            ->whereNotIn('status', OperationServiceOrderValidity::closedStatuses())
            ->with('operationServiceOrderItems:id,operation_service_order_id,item_name,category')
            ->get(['id', 'order_number', 'status'])
            ->flatMap(fn (OperationServiceOrder $order): array => $order->operationServiceOrderItems
                ->mapWithKeys(fn ($orderItem): array => [
                    mb_strtoupper(trim((string) $orderItem->category)).'|'.mb_strtoupper(trim((string) $orderItem->item_name)) => $order,
                ])
                ->all());

        foreach ($quoteItems as $item) {
            $key = CoordinationServiceItemsManager::clinicalItemServiceOrderKey((string) ($item['category'] ?? ''), (string) ($item['label'] ?? ''));
            $order = $activeOrderByItem->get($key);

            if ($order instanceof OperationServiceOrder) {
                return sprintf(
                    'El ítem «%s» ya está en la orden %s, que sigue %s. Anúlela por error desde la orden antes de aprobar la cotización %s; si no, el servicio quedaría en dos órdenes.',
                    trim((string) ($item['label'] ?? '')),
                    ServiceOrderFlowTrace::orderLabel($order),
                    (string) $order->status,
                    $label,
                );
            }
        }

        return null;
    }

    /**
     * @param  list<int>  $quoteIds
     */
    private static function notifyApprovalBlocked(OperationCoordinationService $record, array $quoteIds, string $message): void
    {
        ServiceOrderFlowTrace::record(
            ServiceOrderFlowTrace::ACTION_BLOCKED,
            'Se intentó aprobar '.collect($quoteIds)->map(fn (int $id): string => ServiceOrderFlowTrace::quoteLabel($id))->implode(', ').' y el sistema lo impidió: '.$message,
            ['coordination' => $record, 'quote' => count($quoteIds) === 1 ? $quoteIds[0] : null],
        );

        Notification::make()
            ->title('No se generó la orden de servicio')
            ->body($message.' La cotización sigue pendiente; no se guardó ningún cambio.')
            ->warning()
            ->persistent()
            ->send();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $entries
     * @param  list<int>  $quotesPendingOrder
     * @param  list<int>  $contadoQuoteIds
     *
     * @throws ServiceOrderFlowException
     */
    private static function persistQuoteStatusesAndOrders(
        OperationCoordinationService $record,
        array $data,
        array $entries,
        bool $shouldCreateOrder,
        array $quotesPendingOrder,
        int &$ordersCreated,
        int &$createdOrderId,
        int &$privateCareItemsFinalized,
        array &$contadoQuoteIds,
    ): void {
        foreach ($entries as $entry) {
            $quoteId = (int) ($entry['quote_id'] ?? 0);
            $quote = OperationQuoteGenerator::query()->find($quoteId);

            if (! $quote instanceof OperationQuoteGenerator) {
                continue;
            }

            if (self::quoteStatusUpdateIsLocked($quote)) {
                continue;
            }

            $status = (string) ($entry['status'] ?? OperationQuoteGenerator::STATUS_PENDING);

            if ($status === OperationQuoteGenerator::STATUS_ANNULLED) {
                self::$annulmentOutcomes[] = CoordinationServiceQuoteAnnulment::annul(
                    $record,
                    $quote,
                    (string) ($entry['annulment_reason'] ?? ''),
                );

                continue;
            }

            $isCash = $status === OperationQuoteGenerator::STATUS_APPROVED
                && (bool) ($entry['is_cash'] ?? false);

            $quote->status = $status;
            $quote->is_cash = $isCash;
            $quote->updated_by = Auth::user()?->name;
            $quote->save();

            if ($isCash) {
                $contadoQuoteIds[] = (int) $quote->id;
            }

            if ($status === OperationQuoteGenerator::STATUS_PRIVATE_CARE) {
                $privateCareItemsFinalized += self::finalizeClinicalItemsForPrivateCareQuote($record, $quote);
            }
        }

        if ($shouldCreateOrder) {
            foreach ($quotesPendingOrder as $index => $quoteId) {
                $quote = OperationQuoteGenerator::query()->lockForUpdate()->find($quoteId);

                if (! $quote instanceof OperationQuoteGenerator || filled($quote->operation_service_order_id)) {
                    throw new ServiceOrderFlowException('La cotización '.ServiceOrderFlowTrace::quoteLabel($quoteId).' ya no está disponible para generar una orden (otro analista pudo haberla usado).');
                }

                $orderData = self::mergeOrderDataWithQuoteProvider($data, $quote);

                if ($orderData === null) {
                    throw new ServiceOrderFlowException('La cotización '.ServiceOrderFlowTrace::quoteLabel($quote).' no tiene proveedor asignado. Edítela y seleccione el proveedor antes de aprobarla.');
                }

                if ($index > 0) {
                    $orderData['order_number'] = self::nextServiceOrderNumber();
                }

                // Sin orden no hay aprobación: si la orden no se crea, se revierte todo y
                // la cotización queda pendiente, nunca «aprobada» y bloqueada sin orden.
                $orderId = ServiceOrderFlowTrace::withContext(
                    ['action' => ServiceOrderFlowTrace::CONTEXT_APPROVE_QUOTE, 'quote_id' => (int) $quote->id],
                    fn (): int => self::createServiceOrderFromApprovedQuote($record, $orderData, $quote),
                );

                if ($orderId <= 0) {
                    throw new ServiceOrderFlowException('No fue posible crear la orden para la cotización '.ServiceOrderFlowTrace::quoteLabel($quote).'. Revise los datos de la orden e intente de nuevo.');
                }

                $quote->status = OperationQuoteGenerator::STATUS_APPROVED;
                $quote->operation_service_order_id = $orderId;
                $quote->updated_by = Auth::user()?->name;
                $quote->save();
                AccountsReceivableManager::syncFromQuote($quote->fresh() ?? $quote);

                // La factura al paciente nace con la aprobación y en la misma transacción: si no
                // se puede emitir, tampoco se aprueba ni queda la orden.
                try {
                    $invoice = QuoteInvoiceIssuer::issueForApprovedQuote($record, $quote->fresh() ?? $quote);
                } catch (MedicationInvoiceException $exception) {
                    throw new ServiceOrderFlowException($exception->getMessage());
                }

                if ($invoice !== null) {
                    self::$issuedInvoiceNumbers[] = (string) $invoice->invoice_number;
                    self::$issuedInvoices[] = $invoice;
                }

                $ordersCreated++;
                $createdOrderId = $orderId;
            }
        }
    }

    /**
     * @param  list<int>  $contadoQuoteIds
     */
    private static function finishSave(int $ordersCreated, int $createdOrderId, int $privateCareItemsFinalized, array $contadoQuoteIds): int
    {
        $body = 'Se actualizaron los estatus de las cotizaciones.';

        if ($ordersCreated > 0) {
            $body .= $ordersCreated === 1
                ? ' Se creó la orden de servicio vinculada a la cotización aprobada.'
                : ' Se crearon '.$ordersCreated.' órdenes de servicio.';
        }

        if ($privateCareItemsFinalized > 0) {
            $body .= ' Se finalizaron '.$privateCareItemsFinalized.' ítem(s) clínico(s) por atención particular sin generar orden de servicio.';
        }

        $body .= self::annulmentSummary();

        if (self::$issuedInvoiceNumbers !== []) {
            $body .= ' Se emitió la factura '.implode(', ', self::$issuedInvoiceNumbers).' al paciente, con su cuenta por cobrar pendiente.';
        }

        foreach (array_unique($contadoQuoteIds) as $contadoQuoteId) {
            ContadoQuotePaymentNotifier::dispatchForQuote((int) $contadoQuoteId);
        }

        foreach (self::$annulmentOutcomes as $outcome) {
            if ($outcome['is_courtesy']) {
                CourtesyFinanceNotifier::dispatchForAnnulledQuote($outcome['quote_id']);
            }
        }

        Notification::make()
            ->title('Cotizaciones gestionadas')
            ->body($body)
            ->success()
            ->send();

        TelemedicineCaseClaimNumber::notifyMissing(self::$issuedInvoices);

        return $createdOrderId > 0 ? $createdOrderId : 0;
    }

    private static function annulmentSummary(): string
    {
        $summary = '';

        foreach (self::$annulmentOutcomes as $outcome) {
            $summary .= ' Se anuló la cotización '.ServiceOrderFlowTrace::quoteLabel($outcome['quote_id']).'.';

            if ($outcome['items_reverted'] > 0) {
                $summary .= ' '.$outcome['items_reverted'].' ítem(s) volvieron a PENDIENTE y pueden cotizarse de nuevo.';
            }

            if ($outcome['coordination_reopened']) {
                $summary .= ' El servicio volvió a PENDIENTE para gestionarse de nuevo.';
            }
        }

        return $summary;
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     */
    public static function resolveApprovedQuoteIdForOrderCreation(array $entries, int $approvedQuoteId): int
    {
        if ($approvedQuoteId > 0) {
            return $approvedQuoteId;
        }

        foreach ($entries as $entry) {
            $entryQuoteId = (int) ($entry['quote_id'] ?? 0);

            if (
                $entryQuoteId > 0
                && ($entry['status'] ?? null) === OperationQuoteGenerator::STATUS_APPROVED
                && ! (bool) ($entry['has_service_order'] ?? false)
            ) {
                return $entryQuoteId;
            }
        }

        return 0;
    }

    public static function finalizeClinicalItemsForPrivateCareQuote(
        OperationCoordinationService $record,
        OperationQuoteGenerator $quote
    ): int {
        $keys = collect(is_array($quote->items) ? $quote->items : [])
            ->pluck('key')
            ->filter(fn (mixed $key): bool => is_string($key) && $key !== '')
            ->values()
            ->all();

        $records = OperationCoordinationServicesTable::selectedServiceOrderRecordsByType(
            $record,
            OperationCoordinationServicesTable::managementKeysToNumericIds($keys),
            (string) $quote->type_service
        );

        if ($records->isEmpty()) {
            return 0;
        }

        $terminalStatuses = ['FINALIZADO', 'CANCELADA', 'CANCELADO', 'CADUCADA'];
        $updated = 0;

        foreach ($records as $item) {
            $currentStatus = mb_strtoupper(trim((string) ($item->status ?? '')));

            if (in_array($currentStatus, $terminalStatuses, true)) {
                continue;
            }

            $item->update(['status' => 'FINALIZADO']);
            $updated++;
        }

        if ($updated > 0) {
            $freshRecord = $record->fresh() ?? $record;
            OperationServiceOrderCoordinationSync::refreshCoordinationStatus($freshRecord);
        }

        return $updated;
    }

    public static function createServiceOrderFromApprovedQuote(
        OperationCoordinationService $record,
        array $data,
        OperationQuoteGenerator $quote
    ): int {
        $keys = collect(is_array($quote->items) ? $quote->items : [])
            ->pluck('key')
            ->filter(fn (mixed $key): bool => is_string($key) && $key !== '')
            ->values()
            ->all();

        $records = OperationCoordinationServicesTable::selectedServiceOrderRecordsByType(
            $record,
            OperationCoordinationServicesTable::managementKeysToNumericIds($keys),
            (string) $quote->type_service
        );

        if ($records->isEmpty()) {
            Notification::make()
                ->title('Orden de servicio')
                ->body('Los ítems de la cotización aprobada no están disponibles para crear la orden.')
                ->warning()
                ->send();

            return 0;
        }

        // El analista ya no escribe la descripción: se guarda siempre la del sistema,
        // que identifica la cotización de origen y sale en el PDF de la orden.
        $data['service_order_description'] = self::serviceOrderDescriptionForQuote($quote);

        $payload = OperationCoordinationServicesTable::buildServiceOrderPayload($record, $data, (string) $quote->type_service);

        if ($payload === null) {
            return 0;
        }

        $payload['is_courtesy'] = (bool) $quote->is_courtesy;
        $payload[OperationServiceOrderController::FROM_APPROVED_QUOTE] = (int) $quote->getKey();

        if ($quote->type_service === 'MEDICAMENTOS') {
            $quotedQuantities = self::quotedMedicationQuantities($quote);
            $payload['medications_list'] = $records->map(fn (TelemedicinePatientMedications $item): array => [
                // La cantidad que cotizó el analista; 1 en cotizaciones anteriores a la cantidad.
                'quantity' => $quotedQuantities[(int) $item->getKey()] ?? 1,
                'indications' => $item->indications ?? null,
            ])->values()->all();
        }

        OperationServiceOrderController::create($payload, $record->toArray(), $records);

        $order = OperationServiceOrder::query()
            ->where('operation_coordination_service_id', $record->id)
            ->where('order_number', (string) ($payload['order_number'] ?? ''))
            ->latest('id')
            ->first();

        if ($order instanceof OperationServiceOrder) {
            $order->associated_quote_pdf_path = self::resolveQuotePdfPathForOrder($quote, $record);
            $order->updated_by = Auth::user()?->name;
            $order->save();

            $record->service_order_number = $payload['order_number'];
            $record->updated_by = Auth::user()?->name;
            $record->save();

            AccountsReceivableManager::syncFromServiceOrder($order);
            AccountsReceivableManager::syncFromQuote($quote->fresh() ?? $quote);
            MedicalAppointmentManager::createFromServiceOrder($order, [
                'email' => $data['supplier_notify_email'] ?? null,
                'phone' => $data['supplier_notify_phone'] ?? null,
            ]);

            // WhatsApp al paciente con la orden y la pregunta SI/NO: sale tras el commit y
            // nunca tumba la aprobación si falla.
            ServiceOrderPatientNotifier::queueForOrder($order, Auth::user()?->name);

            return (int) $order->id;
        }

        return 0;
    }

    public static function resolveQuotePdfPathForOrder(
        OperationQuoteGenerator $quote,
        OperationCoordinationService $record
    ): ?string {
        if (filled($quote->quote_pdf_path)) {
            return (string) $quote->quote_pdf_path;
        }

        try {
            $bcvRate = self::resolveBcvRateFromQuote($quote) ?? 0.0;

            $path = OperationQuoteGeneratorPdfService::store($quote, $record, $bcvRate);
            $quote->quote_pdf_path = $path;
            $quote->updated_by = Auth::user()?->name;
            $quote->save();

            return $path;
        } catch (\Throwable) {
            return null;
        }
    }
}
