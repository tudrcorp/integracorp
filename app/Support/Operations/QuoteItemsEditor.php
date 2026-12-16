<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\ObservationCase;
use App\Models\OperationCoordinationService;
use App\Models\OperationQuoteGenerator;
use App\Models\TelemedicinePatientMedications;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Agregar y quitar ítems al editar una cotización pendiente («Gestionar cotizaciones» → Editar).
 *
 * Cada línea de una cotización pendiente es un ítem clínico de la coordinación (laboratorio, estudio,
 * especialista o medicamento): al aprobarla, la orden se arma con esos registros. Por eso:
 *
 * - Se agrega un ítem de la misma coordinación que aún no esté cotizado, o uno nuevo del catálogo
 *   (laboratorio, estudio, especialista) o escrito a mano (medicamento, con cantidad e indicaciones).
 *   Lo nuevo se crea en la coordinación en la misma transacción que guarda la cotización.
 * - Solo entra lo del mismo tipo de servicio y la misma condición de cortesía que la cotización, que
 *   no esté cancelado, finalizado ni en otra cotización activa.
 * - Lo que se quita sale de la cotización y vuelve a PENDIENTE en la coordinación (no se borra nada).
 * - Queda al menos un ítem. El servidor vuelve a validar todo: lo que ve el formulario es solo una guía.
 *
 * Las filas nuevas del formulario llevan una clave provisional `{tipo}:new-{token}`, así cantidad,
 * tipo y factura se calculan igual que en una fila ya guardada.
 */
final class QuoteItemsEditor
{
    public const MAX_ITEMS = 50;

    public const NEW_ID_PREFIX = 'new-';

    /** Valor del selector para un ítem nuevo del catálogo: `catalog:{tipo}:{id del catálogo}`. */
    public const OPTION_CATALOG = 'catalog:';

    /** Valor del selector para un medicamento nuevo escrito a mano: `manual:{nombre}`. */
    public const OPTION_MANUAL = 'manual:';

    public const MEDICATION_NAME_MIN = 3;

    public const MEDICATION_NAME_MAX = 255;

    public const INDICATIONS_MIN = 3;

    public const INDICATIONS_MAX = 2000;

    public const DURATION_MAX = 3650;

    public const SEARCH_LIMIT = 30;

    private const KIND_MEDICATION = 'medication';

    private const INACTIVE_STATUSES = ['EN GESTION', 'FINALIZADO', 'CANCELADA', 'CANCELADO', 'CADUCADA'];

    /**
     * Tipo de ítem de la cotización (`lab`, `study`, `specialty`, `medication`), o null si mezcla tipos
     * o no tiene ítems clínicos.
     */
    public static function kind(OperationQuoteGenerator $quote): ?string
    {
        $kinds = collect(is_array($quote->items) ? $quote->items : [])
            ->map(fn (mixed $item): ?string => is_array($item) ? self::kindOf((string) ($item['key'] ?? '')) : null)
            ->filter()
            ->unique()
            ->values();

        return $kinds->count() === 1 ? $kinds->first() : null;
    }

    /**
     * Se pueden crear ítems nuevos: cotización de un solo tipo clínico (no un servicio principal),
     * sin cortesía y con caso y paciente en la coordinación.
     */
    public static function allowsNewItems(OperationCoordinationService $record, OperationQuoteGenerator $quote): bool
    {
        $kind = self::kind($quote);

        return $kind !== null
            && ! (bool) $quote->is_courtesy
            && filled($record->telemedicine_case_id)
            && filled($record->telemedicine_patient_id)
            && CoordinationServiceItemsManager::serviceOrderTypeFromManagementKey($kind.':0') === trim((string) $quote->type_service);
    }

    public static function isNewKey(string $key): bool
    {
        return str_contains($key, ':') && str_starts_with(explode(':', $key, 2)[1], self::NEW_ID_PREFIX);
    }

    public static function newKey(string $kind): string
    {
        return $kind.':'.self::NEW_ID_PREFIX.Str::lower(Str::random(10));
    }

    /**
     * Ítems de la coordinación que se pueden sumar a la cotización: clave => «Categoría · nombre».
     *
     * @param  list<string>  $currentKeys  claves que ya están en el formulario
     * @return array<string, string>
     */
    public static function addableExisting(OperationCoordinationService $record, OperationQuoteGenerator $quote, array $currentKeys = []): array
    {
        $originalKeys = self::quoteKeys($quote);
        $kind = self::kind($quote);
        $takenElsewhere = self::keysInOtherActiveQuotes($record, $quote);
        $items = CoordinationServiceItemsManager::associatedServiceItemsForManagement($record);
        $quoteHasCovered = $items->contains(fn (array $item): bool => in_array($item['key'], $originalKeys, true) && $item['coverage'] === true);

        return $items
            ->filter(function (array $item) use ($originalKeys, $currentKeys, $kind, $takenElsewhere, $quote, $record, $quoteHasCovered): bool {
                $key = (string) $item['key'];

                if (in_array($key, $currentKeys, true) || in_array($key, $takenElsewhere, true) || self::kindOf($key) !== $kind) {
                    return false;
                }

                if (CoordinationServiceItemsManager::resolveManagementTypeForCoordination($record, CoordinationServiceItemsManager::serviceOrderTypeFromManagementKey($key)) !== trim((string) $quote->type_service)) {
                    return false;
                }

                // Uno que estaba en la cotización y se quitó en este mismo formulario puede volver.
                if (in_array($key, $originalKeys, true)) {
                    return true;
                }

                return ! in_array(mb_strtoupper(trim((string) $item['status'])), self::INACTIVE_STATUSES, true)
                    && ($item['courtesy_status'] !== null) === (bool) $quote->is_courtesy
                    && ($item['coverage'] === false || ($item['coverage'] === true && $quoteHasCovered));
            })
            ->mapWithKeys(fn (array $item): array => [(string) $item['key'] => trim((string) $item['category']).' · '.trim((string) $item['label'])])
            ->all();
    }

    /**
     * Resultados del buscador: ítems de la coordinación y, si se permite, nuevos del catálogo o un
     * medicamento escrito a mano.
     *
     * @param  list<string>  $currentKeys
     * @return array<string, string>
     */
    public static function search(OperationCoordinationService $record, OperationQuoteGenerator $quote, string $search, array $currentKeys = []): array
    {
        $term = trim(preg_replace('/\s+/u', ' ', $search) ?? '');
        $needle = mb_strtolower($term);

        $existing = collect(self::addableExisting($record, $quote, $currentKeys))
            ->filter(fn (string $label): bool => $needle === '' || str_contains(mb_strtolower($label), $needle))
            ->map(fn (string $label): string => $label.' · de esta coordinación')
            ->all();

        if (! self::allowsNewItems($record, $quote) || mb_strlen($term) < 2) {
            return $existing;
        }

        $kind = (string) self::kind($quote);

        if ($kind === self::KIND_MEDICATION) {
            return mb_strlen($term) >= self::MEDICATION_NAME_MIN
                ? [...$existing, self::OPTION_MANUAL.mb_strtoupper(mb_substr($term, 0, self::MEDICATION_NAME_MAX)) => '➕ Agregar «'.mb_strtoupper(mb_substr($term, 0, self::MEDICATION_NAME_MAX)).'» (nuevo, escrito a mano)']
                : $existing;
        }

        $definition = ClinicalServiceCatalog::definition($kind);
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        $catalog = $definition['catalog']::query()
            ->where('name', 'like', $like)
            ->orderBy('name')
            ->limit(self::SEARCH_LIMIT)
            ->get(['id', 'name'])
            ->mapWithKeys(fn (Model $entry): array => [
                self::OPTION_CATALOG.$kind.':'.$entry->getKey() => '➕ '.trim((string) $entry->getAttribute('name')).' · nuevo del catálogo',
            ])
            ->all();

        return [...$existing, ...$catalog];
    }

    /**
     * Fila del formulario para la opción elegida en «Agregar ítem». Los precios quedan para el
     * analista; un ítem del catálogo trae su costo y su % si el catálogo los tiene.
     *
     * @param  array{quantity?: mixed, indications?: mixed, duration?: mixed}  $medication
     * @return array<string, mixed>
     *
     * @throws ServiceOrderFlowException con el motivo para el analista
     */
    public static function rowFor(OperationCoordinationService $record, OperationQuoteGenerator $quote, string $option, array $currentKeys, array $medication = []): array
    {
        if (count($currentKeys) >= self::MAX_ITEMS) {
            throw new ServiceOrderFlowException('La cotización admite hasta '.self::MAX_ITEMS.' ítems.');
        }

        $empty = ['unit_price_usd' => null, 'unit_price_ves' => null, 'profit_percentage' => null, QuoteLinePricing::QUANTITY_KEY => 1];

        if (str_starts_with($option, self::OPTION_CATALOG)) {
            [$kind, $catalogId] = array_pad(explode(':', substr($option, strlen(self::OPTION_CATALOG)), 2), 2, '');
            $entry = self::assertNewAllowed($record, $quote, $kind) ? ClinicalServiceCatalog::find($kind, $catalogId) : null;

            if ($entry === null) {
                throw new ServiceOrderFlowException('Ese ítem ya no está en el catálogo. Búsquelo de nuevo.');
            }

            $cost = $entry->getAttribute('cost');
            $percentage = $entry->getAttribute('profit_percentage');

            return [
                ...$empty,
                'key' => self::newKey($kind),
                'category' => ClinicalServiceCatalog::definition($kind)['label'],
                'label' => trim((string) $entry->getAttribute('name')).' (nuevo)',
                'new_catalog_id' => (int) $entry->getKey(),
                'unit_price_usd' => is_numeric($cost) && (float) $cost > 0 ? round((float) $cost, 2) : null,
                'profit_percentage' => is_numeric($percentage) ? QuoteLinePricing::percentage($percentage) : null,
            ];
        }

        if (str_starts_with($option, self::OPTION_MANUAL)) {
            self::assertNewAllowed($record, $quote, self::KIND_MEDICATION);
            $clean = self::cleanMedication(substr($option, strlen(self::OPTION_MANUAL)), $medication['quantity'] ?? null, $medication['indications'] ?? null, $medication['duration'] ?? null);

            return [
                ...$empty,
                'key' => self::newKey(self::KIND_MEDICATION),
                'category' => 'Medicamento',
                'label' => $clean['name'].' (nuevo)',
                'new_name' => $clean['name'],
                'new_indications' => $clean['indications'],
                'new_duration' => $clean['duration'],
                QuoteLinePricing::QUANTITY_KEY => $clean['quantity'],
            ];
        }

        $addable = self::addableExisting($record, $quote, $currentKeys);

        if (! array_key_exists($option, $addable)) {
            throw new ServiceOrderFlowException('Ese ítem ya no se puede agregar: está en otra cotización, cambió de estado o ya está en esta.');
        }

        $quantity = 1;

        if (self::kindOf($option) === self::KIND_MEDICATION) {
            $stored = TelemedicinePatientMedications::query()->whereKey(ClinicalServiceCatalog::idFromKey($option))->value('quantity');
            $quantity = QuoteLinePricing::parseQuantity(is_numeric($stored) ? (int) $stored : null) ?? 1;
        }

        $original = collect(is_array($quote->items) ? $quote->items : [])->firstWhere('key', $option);

        return [
            ...$empty,
            'key' => $option,
            'category' => explode(' · ', $addable[$option], 2)[0],
            'label' => explode(' · ', $addable[$option], 2)[1] ?? $addable[$option],
            QuoteLinePricing::QUANTITY_KEY => $quantity,
            // Si estaba en la cotización y se quitó por error, vuelve con su precio.
            'unit_price_usd' => is_array($original) ? ($original['unit_price_usd'] ?? null) : null,
            'unit_price_ves' => is_array($original) ? ($original['unit_price_ves'] ?? null) : null,
            'profit_percentage' => is_array($original) ? ($original['profit_percentage'] ?? null) : null,
        ];
    }

    /**
     * Aplica las filas del formulario dentro de la transacción del guardado (con la cotización ya
     * bloqueada): crea los ítems nuevos, pasa a EN GESTION los agregados y devuelve a PENDIENTE los
     * quitados. Devuelve las filas con su clave definitiva, en el orden del formulario.
     *
     * @param  array<int|string, mixed>  $lineItems
     * @return array{rows: list<array<string, mixed>>, added_keys: list<string>, added: list<string>, removed: list<string>}
     *
     * @throws ServiceOrderFlowException si algo ya no es válido (el llamador revierte todo)
     */
    public static function apply(OperationCoordinationService $record, OperationQuoteGenerator $quote, array $lineItems, ?int $actorId): array
    {
        $rows = array_values(array_filter($lineItems, fn (mixed $row): bool => is_array($row) && filled($row['key'] ?? null)));

        if ($rows === []) {
            throw new ServiceOrderFlowException('Deje al menos un ítem en la cotización.');
        }

        if (count($rows) > self::MAX_ITEMS) {
            throw new ServiceOrderFlowException('La cotización admite hasta '.self::MAX_ITEMS.' ítems.');
        }

        $keys = array_map(fn (array $row): string => (string) $row['key'], $rows);

        if (count(array_unique($keys)) !== count($keys)) {
            throw new ServiceOrderFlowException('Hay un ítem repetido en la cotización. Quite la fila duplicada.');
        }

        $originalKeys = self::quoteKeys($quote);
        $newRows = array_filter($rows, fn (array $row): bool => self::isNewKey((string) $row['key']));
        $addedExisting = array_values(array_diff(
            array_map(fn (array $row): string => (string) $row['key'], array_filter($rows, fn (array $row): bool => ! self::isNewKey((string) $row['key']))),
            $originalKeys,
        ));

        // Lo existente que se suma tiene que seguir disponible ahora, no cuando se abrió el formulario.
        $addable = self::addableExisting($record, $quote, array_values(array_intersect($keys, $originalKeys)));

        foreach ($addedExisting as $key) {
            if (! array_key_exists($key, $addable)) {
                $label = collect($rows)->firstWhere('key', $key)['label'] ?? $key;

                throw new ServiceOrderFlowException('«'.trim((string) $label).'» ya no se puede agregar: está en otra cotización, cambió de estado o no es del tipo de esta cotización.');
            }
        }

        $kind = self::kind($quote);
        $finalRows = [];
        $created = [];

        foreach ($rows as $row) {
            $key = (string) $row['key'];

            if (! self::isNewKey($key)) {
                $finalRows[] = $row;

                continue;
            }

            $rowKind = self::kindOf($key);

            if ($rowKind !== $kind) {
                throw new ServiceOrderFlowException('Un ítem nuevo no es del tipo de esta cotización.');
            }

            self::assertNewAllowed($record, $quote, $rowKind);
            $item = $rowKind === self::KIND_MEDICATION
                ? self::createMedication($record, $row)
                : self::createCatalogItem($record, $rowKind, $row, $actorId);
            $realKey = $rowKind.':'.$item->getKey();
            $created[] = $realKey;
            $finalRows[] = [...$row, 'key' => $realKey];
        }

        $removedKeys = array_values(array_diff($originalKeys, $keys));
        $originalLabels = collect(is_array($quote->items) ? $quote->items : [])->filter(fn (mixed $item): bool => is_array($item))->pluck('label', 'key');

        self::setStatus([...$addedExisting, ...$created], 'EN GESTION', $record);
        self::releaseRemoved($record, $quote, $removedKeys);
        CoordinationServiceItemsManager::flushClinicalItemsCache();

        $labelOf = fn (string $key): string => trim((string) (collect($finalRows)->firstWhere('key', $key)['label'] ?? $key));

        return [
            'rows' => $finalRows,
            'added_keys' => [...$addedExisting, ...$created],
            'added' => array_map($labelOf, [...$addedExisting, ...$created]),
            'removed' => array_map(fn (string $key): string => trim((string) ($originalLabels[$key] ?? $key)), $removedKeys),
        ];
    }

    /**
     * Deja en la bitácora del caso qué ítems se agregaron y cuáles se quitaron.
     *
     * @param  list<string>  $added
     * @param  list<string>  $removed
     */
    public static function logChanges(OperationQuoteGenerator $quote, array $added, array $removed, string $userName, ?int $actorId): void
    {
        if (($added === [] && $removed === []) || blank($quote->telemedicine_case_id)) {
            return;
        }

        ObservationCase::query()->create([
            'telemedicine_case_id' => (int) $quote->telemedicine_case_id,
            'description' => self::changesText($quote, $added, $removed, $userName),
            'created_by' => (string) ($actorId ?? $userName),
        ]);
    }

    /**
     * @param  list<string>  $added
     * @param  list<string>  $removed
     */
    public static function changesText(OperationQuoteGenerator $quote, array $added, array $removed, string $userName): string
    {
        return 'Cotización '.ServiceOrderFlowTrace::quoteLabel($quote).' editada por '.$userName.'.'
            .($added !== [] ? ' Ítems agregados: '.implode(', ', $added).'.' : '')
            .($removed !== [] ? ' Ítems quitados (vuelven a PENDIENTE en la coordinación): '.implode(', ', $removed).'.' : '');
    }

    /**
     * @return array{name: string, quantity: int, indications: string, duration: int|null}
     *
     * @throws ServiceOrderFlowException
     */
    public static function cleanMedication(mixed $name, mixed $quantity, mixed $indications, mixed $duration): array
    {
        $name = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $name) ?? ''));
        $indications = trim(preg_replace('/\s+/u', ' ', (string) $indications) ?? '');
        $parsedQuantity = QuoteLinePricing::parseQuantity(is_numeric($quantity) && (float) $quantity === floor((float) $quantity) ? (int) $quantity : $quantity);

        if (mb_strlen($name) < self::MEDICATION_NAME_MIN || mb_strlen($name) > self::MEDICATION_NAME_MAX) {
            throw new ServiceOrderFlowException('Escriba el nombre del medicamento (mínimo '.self::MEDICATION_NAME_MIN.' caracteres).');
        }

        if ($parsedQuantity === null) {
            throw new ServiceOrderFlowException('Indique la cantidad de «'.$name.'»: un número entero entre 1 y '.QuoteLinePricing::MAX_QUANTITY.'.');
        }

        if (mb_strlen($indications) < self::INDICATIONS_MIN) {
            throw new ServiceOrderFlowException('Escriba las indicaciones de «'.$name.'».');
        }

        $parsedDuration = null;

        if ($duration !== null && $duration !== '') {
            if (! is_numeric($duration) || (int) $duration < 1 || (int) $duration > self::DURATION_MAX || (float) $duration !== floor((float) $duration)) {
                throw new ServiceOrderFlowException('La duración de «'.$name.'» debe estar entre 1 y '.self::DURATION_MAX.' días.');
            }

            $parsedDuration = (int) $duration;
        }

        return ['name' => $name, 'quantity' => $parsedQuantity, 'indications' => mb_substr($indications, 0, self::INDICATIONS_MAX), 'duration' => $parsedDuration];
    }

    /**
     * Ítems de las demás cotizaciones activas (pendientes o aprobadas) de la coordinación.
     *
     * @return list<string>
     */
    public static function keysInOtherActiveQuotes(OperationCoordinationService $record, OperationQuoteGenerator $quote): array
    {
        return OperationQuoteGenerator::query()
            ->where('operation_coordination_service_id', $record->getKey())
            ->whereKeyNot($quote->getKey())
            ->whereIn('status', [OperationQuoteGenerator::STATUS_PENDING, OperationQuoteGenerator::STATUS_APPROVED])
            ->whereNull('annulled_at')
            ->get(['id', 'items'])
            ->flatMap(fn (OperationQuoteGenerator $other): array => self::quoteKeys($other))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private static function quoteKeys(OperationQuoteGenerator $quote): array
    {
        return collect(is_array($quote->items) ? $quote->items : [])
            ->map(fn (mixed $item): string => is_array($item) ? trim((string) ($item['key'] ?? '')) : '')
            ->filter()
            ->values()
            ->all();
    }

    private static function kindOf(string $key): ?string
    {
        return ClinicalServiceCatalog::kindFromKey($key);
    }

    /**
     * @throws ServiceOrderFlowException
     */
    private static function assertNewAllowed(OperationCoordinationService $record, OperationQuoteGenerator $quote, string $kind): bool
    {
        if (! self::allowsNewItems($record, $quote) || self::kind($quote) !== $kind) {
            throw new ServiceOrderFlowException('En esta cotización no se pueden crear ítems nuevos: solo puede sumar ítems de la misma coordinación.');
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $row
     *
     * @throws ServiceOrderFlowException
     */
    private static function createCatalogItem(OperationCoordinationService $record, string $kind, array $row, ?int $actorId): Model
    {
        $entry = ClinicalServiceCatalog::find($kind, $row['new_catalog_id'] ?? null);

        if ($entry === null) {
            throw new ServiceOrderFlowException('«'.trim((string) ($row['label'] ?? 'Un ítem nuevo')).'» ya no está en el catálogo. Quítelo y búsquelo de nuevo.');
        }

        $definition = ClinicalServiceCatalog::definition($kind);

        return $definition['item']::query()->create([
            'telemedicine_patient_id' => (int) $record->telemedicine_patient_id,
            'telemedicine_case_id' => (int) $record->telemedicine_case_id,
            $definition['name_column'] => trim((string) $entry->getAttribute('name')),
            'type' => RetailServiceRegistration::NOT_COVERED,
            'assigned_by' => $actorId !== null ? (string) $actorId : null,
            'status' => 'EN GESTION',
            'operation_coordination_service_id' => (int) $record->getKey(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     *
     * @throws ServiceOrderFlowException
     */
    private static function createMedication(OperationCoordinationService $record, array $row): TelemedicinePatientMedications
    {
        $clean = self::cleanMedication($row['new_name'] ?? null, $row[QuoteLinePricing::QUANTITY_KEY] ?? null, $row['new_indications'] ?? null, $row['new_duration'] ?? null);

        return TelemedicinePatientMedications::query()->create([
            'telemedicine_patient_id' => (int) $record->telemedicine_patient_id,
            'telemedicine_case_id' => (int) $record->telemedicine_case_id,
            'telemedicine_doctor_id' => null,
            'medicine' => $clean['name'],
            'indications' => $clean['indications'],
            'quantity' => $clean['quantity'],
            'duration' => $clean['duration'],
            'is_covered' => false,
            'operation_inventory_id' => null,
            'status' => 'EN GESTION',
            'operation_coordination_service_id' => (int) $record->getKey(),
        ]);
    }

    /**
     * @param  list<string>  $keys
     */
    private static function setStatus(array $keys, string $status, OperationCoordinationService $record, ?string $onlyFrom = null): void
    {
        foreach (self::idsByModel($keys) as $model => $ids) {
            $model::query()
                ->where('operation_coordination_service_id', $record->getKey())
                ->whereIn('id', $ids)
                ->when($onlyFrom !== null, fn ($query) => $query->where('status', $onlyFrom))
                ->update(['status' => $status]);
        }
    }

    /**
     * Lo quitado vuelve a PENDIENTE si estaba EN GESTION por esta cotización (no si otra activa lo usa).
     *
     * @param  list<string>  $removedKeys
     */
    private static function releaseRemoved(OperationCoordinationService $record, OperationQuoteGenerator $quote, array $removedKeys): void
    {
        $release = array_values(array_diff($removedKeys, self::keysInOtherActiveQuotes($record, $quote)));

        self::setStatus($release, 'PENDIENTE', $record, onlyFrom: 'EN GESTION');
    }

    /**
     * @param  list<string>  $keys
     * @return array<class-string<Model>, list<int>>
     */
    private static function idsByModel(array $keys): array
    {
        $byModel = [];

        foreach ($keys as $key) {
            $kind = self::kindOf($key);
            $id = ClinicalServiceCatalog::idFromKey($key);

            if ($kind === null || $id <= 0) {
                continue;
            }

            $model = $kind === self::KIND_MEDICATION ? TelemedicinePatientMedications::class : ClinicalServiceCatalog::definition($kind)['item'];
            $byModel[$model][] = $id;
        }

        return $byModel;
    }

    /**
     * @return Collection<int, string>
     */
    public static function rowKeys(mixed $rows): Collection
    {
        return collect(is_array($rows) ? $rows : [])
            ->map(fn (mixed $row): string => is_array($row) ? trim((string) ($row['key'] ?? '')) : '')
            ->filter()
            ->values();
    }
}
