<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\OperationCoordinationService;
use App\Models\OperationMedicationInvoice;
use App\Models\OperationQuoteGenerator;
use App\Models\OperationServiceOrder;
use App\Models\TelemedicinePatient;
use App\Models\TelemedicinePatientLab;
use App\Models\TelemedicinePatientMedications;
use App\Models\TelemedicinePatientSpecialty;
use App\Models\TelemedicinePatientStudy;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Cotización directa de cada servicio del registro RETAIL (servicios principales, laboratorios,
 * estudios, especialistas y medicamentos).
 *
 * Al registrar, cada coordinación con proveedor jurídico queda EN GESTION con su cotización
 * (costo unitario, % de utilidad, tasa BCV y, donde aplica, responsable de la factura) por el mismo
 * camino que «Gestionar servicio». El analista decide después si las aprueba y genera las órdenes de
 * una vez ({@see approve()}, el mismo camino que «Gestionar cotizaciones»); si no, quedan pendientes.
 */
final class RetailServiceQuote
{
    public const NAME_MAX = 255;

    public const IDENTIFICATION_MAX = 60;

    public const MAX_UNIT_COST = 1000000;

    /** Prefijo de la clave del ítem de gestión → modelo clínico que lo guarda. */
    private const ITEM_MODELS = [
        'medication' => TelemedicinePatientMedications::class,
        'lab' => TelemedicinePatientLab::class,
        'study' => TelemedicinePatientStudy::class,
        'specialty' => TelemedicinePatientSpecialty::class,
    ];

    /**
     * Solo un proveedor jurídico (empresa) puede recibir la cotización automática.
     *
     * @param  array{supplier_id?: int|null}|null  $provider
     */
    public static function isQuotableProvider(?array $provider): bool
    {
        return ($provider['supplier_id'] ?? null) !== null;
    }

    /**
     * La factura automática existe solo para medicamentos, laboratorios, estudios y especialistas.
     */
    public static function supportsInvoice(string $quoteType): bool
    {
        return QuoteInvoiceIssuer::supportsServiceType($quoteType);
    }

    /**
     * Opciones del responsable de la factura para el paciente: tipo → etiqueta con el nombre.
     *
     * @return array{options: array<string, string>, corporate_unavailable_reason: string|null, patient_address: string|null, corporate_address: string|null}
     */
    public static function payerChoices(TelemedicinePatient $patient): array
    {
        $resolved = QuoteInvoicePayer::options(self::transientCoordination($patient));

        return [
            'options' => [
                OperationMedicationInvoice::PAYER_CORPORATE => 'Grupo corporativo'.($resolved['corporate'] !== null ? ': '.$resolved['corporate']['name'] : ''),
                OperationMedicationInvoice::PAYER_PATIENT => 'Paciente: '.$resolved['patient']['name'],
                OperationMedicationInvoice::PAYER_OTHER => 'Otro pagador (escribirlo a mano)',
            ],
            'corporate_unavailable_reason' => $resolved['corporate'] === null ? $resolved['corporate_unavailable_reason'] : null,
            'patient_address' => $resolved['patient']['address'],
            'corporate_address' => $resolved['corporate']['address'] ?? null,
        ];
    }

    /**
     * Responsable de la factura congelado en las cotizaciones y lo que le falta (solo «Otro pagador»:
     * RIF y dirección son opcionales y la factura sale sin ellos).
     *
     * @param  array<string, mixed>  $data
     * @return array{snapshot: array<string, string|null>, missing: list<string>}
     *
     * @throws RetailServiceRegistrationException
     */
    public static function invoice(TelemedicinePatient $patient, array $data): array
    {
        $type = $data['invoice_payer'] ?? null;

        if ($type === OperationMedicationInvoice::PAYER_OTHER) {
            $name = Str::squish((string) ($data['invoice_name'] ?? ''));
            $identification = Str::squish((string) ($data['invoice_identification'] ?? ''));
            $address = Str::squish((string) ($data['invoice_address'] ?? ''));

            if (mb_strlen($name) < 3) {
                throw RetailServiceRegistrationException::field('invoice_name', 'Factura: escriba el nombre o la razón social del pagador.');
            }

            return [
                'snapshot' => [
                    'invoice_payer_type' => OperationMedicationInvoice::PAYER_OTHER,
                    'invoice_payer_name' => mb_strtoupper(mb_substr($name, 0, self::NAME_MAX)),
                    'invoice_payer_identification' => $identification !== '' ? mb_strtoupper(mb_substr($identification, 0, self::IDENTIFICATION_MAX)) : null,
                    'invoice_payer_address' => $address !== '' ? mb_substr($address, 0, QuoteInvoicePayer::ADDRESS_MAX) : null,
                    'invoice_payer_phone' => null,
                    'invoice_payer_email' => null,
                ],
                'missing' => array_values(array_filter([
                    $identification === '' ? 'RIF o cédula' : null,
                    $address === '' ? 'dirección' : null,
                ])),
            ];
        }

        if (! in_array($type, [OperationMedicationInvoice::PAYER_PATIENT, OperationMedicationInvoice::PAYER_CORPORATE], true)) {
            throw RetailServiceRegistrationException::field('invoice_payer', 'Factura: indique a nombre de quién sale (grupo corporativo, paciente u otro pagador).');
        }

        try {
            return [
                'snapshot' => QuoteInvoicePayer::snapshot(self::transientCoordination($patient), $type, $data['invoice_address'] ?? null),
                'missing' => [],
            ];
        } catch (MedicationInvoiceException $exception) {
            $field = str_contains($exception->getMessage(), 'dirección') ? 'invoice_address' : 'invoice_payer';

            throw RetailServiceRegistrationException::field($field, 'Factura: '.$exception->getMessage());
        }
    }

    /**
     * Costo unitario y % de utilidad de un ítem cotizable. Ambos son opcionales al registrar: en blanco
     * la cotización se crea pendiente y se completa luego en «Gestionar cotizaciones» (no se puede
     * aprobar mientras falte un costo). Si se escriben, deben ser válidos. Los mensajes van tal cual
     * al analista.
     *
     * @return array{unit_cost: float|null, percentage: float|null}
     *
     * @throws RetailServiceRegistrationException
     */
    public static function pricing(mixed $cost, mixed $percentage, string $field, string $item): array
    {
        $cost = is_string($cost) ? trim($cost) : $cost;
        $percentage = is_string($percentage) ? trim($percentage) : $percentage;

        if (! self::isBlank($cost) && (! is_numeric($cost) || (float) $cost <= 0 || (float) $cost > self::MAX_UNIT_COST)) {
            throw RetailServiceRegistrationException::field($field, "{$item}: el costo unitario debe ser un monto en USD mayor que 0 (o déjelo en blanco y complételo después).");
        }

        if (! self::isBlank($percentage) && (! is_numeric($percentage) || (float) $percentage < 0 || (float) $percentage > QuoteLinePricing::MAX_PERCENTAGE)) {
            throw RetailServiceRegistrationException::field($field, "{$item}: el % de utilidad debe estar entre 0 y ".QuoteLinePricing::MAX_PERCENTAGE.' (o déjelo en blanco y complételo después).');
        }

        return [
            'unit_cost' => self::isBlank($cost) ? null : round((float) $cost, 2),
            'percentage' => self::isBlank($percentage) ? null : round((float) $percentage, 2),
        ];
    }

    public static function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    /**
     * Precio de una línea: costo unitario (el escrito o, en blanco, la referencia), venta y totales.
     *
     * @return array{unit_cost: float|null, percentage: float|null, unit_sale: float|null, unit_sale_ves: float|null, total: float|null, total_ves: float|null}
     */
    public static function line(mixed $cost, mixed $reference, mixed $percentage, mixed $quantity, ?float $bcvRate): array
    {
        $unitCost = is_numeric($cost) && (float) $cost > 0
            ? round((float) $cost, 2)
            : (is_numeric($reference) && (float) $reference > 0 ? round((float) $reference, 2) : null);
        $percentage = QuoteLinePricing::percentage($percentage);
        $unitSale = $unitCost !== null && $percentage !== null ? QuoteLinePricing::salePrice($unitCost, $percentage) : null;
        $quantity = QuoteLinePricing::parseQuantity($quantity);
        $total = $unitSale !== null && $quantity !== null ? round($unitSale * $quantity, 2) : null;
        $ves = fn (?float $usd): ?float => $usd !== null && $bcvRate !== null && $bcvRate > 0 ? round($usd * $bcvRate, 2) : null;

        return [
            'unit_cost' => $unitCost,
            'percentage' => $percentage,
            'unit_sale' => $unitSale,
            'unit_sale_ves' => $ves($unitSale),
            'total' => $total,
            'total_ves' => $ves($total),
        ];
    }

    /**
     * Cotización pendiente de los ítems recién registrados de una coordinación. Va dentro de la
     * transacción del registro: si falla, no queda nada.
     *
     * @param  list<array{key: string, quantity: int, unit_cost: float|null, percentage: float|null}>  $lines  clave del ítem de gestión (`lab:12`, `medication:5`…); costo o % en null quedan por completar
     * @param  array<string, string|null>|null  $invoiceSnapshot  null: la cotización no genera factura
     */
    public static function create(
        OperationCoordinationService $coordination,
        array $lines,
        string $quoteType,
        int $supplierId,
        ?array $invoiceSnapshot,
        float $bcvRate,
        User $actor,
    ): OperationQuoteGenerator {
        if ($lines === []) {
            throw new RuntimeException('No hay ítems para cotizar.');
        }

        $keys = [];
        $lineItems = [];
        $idsByType = [];

        foreach ($lines as $line) {
            [$type, $id] = array_pad(explode(':', $line['key'], 2), 2, '');

            if (! isset(self::ITEM_MODELS[$type]) || ! ctype_digit($id)) {
                throw new RuntimeException('Ítem de cotización no válido.');
            }

            $idsByType[$type][] = (int) $id;
            $keys[] = $line['key'];
            $lineItems[] = [
                'key' => $line['key'],
                QuoteLinePricing::QUANTITY_KEY => $line['quantity'],
                'unit_price_usd' => $line['unit_cost'],
                'unit_price_ves' => $line['unit_cost'] !== null ? round($line['unit_cost'] * $bcvRate, 2) : null,
                'profit_percentage' => $line['percentage'],
            ];
        }

        foreach ($idsByType as $type => $ids) {
            self::ITEM_MODELS[$type]::query()
                ->where('operation_coordination_service_id', $coordination->getKey())
                ->whereIn('id', $ids)
                ->update(['status' => 'EN GESTION']);
        }

        $coordination->forceFill(['status' => 'EN GESTION', 'updated_by' => $actor->name])->save();

        $items = CoordinationServiceItemsManager::buildManageQuoteItemsPayload($coordination, $keys, $lineItems);

        if (count($items) !== count($keys)) {
            throw new RuntimeException('No se encontraron los ítems registrados para cotizarlos.');
        }

        $unpriced = count(array_filter($lines, fn (array $line): bool => $line['unit_cost'] === null));

        CoordinationServiceItemsManager::persistManageQuote($coordination, [
            'manage_quote_bcv_rate' => $bcvRate,
            'manage_quote_supplier_id' => $supplierId,
            'manage_quote_observations' => 'Cotización creada desde el registro de servicios RETAIL por '.$actor->name.'.'
                .($unpriced > 0 ? ' Precios por completar en '.($unpriced === 1 ? '1 ítem' : $unpriced.' ítems').': edítela antes de aprobarla.' : ''),
            'manage_quote_invoice_snapshot' => $invoiceSnapshot,
        ], $quoteType, $items, allowInvoice: $invoiceSnapshot !== null && self::supportsInvoice($quoteType), allowUnpriced: true);

        return OperationQuoteGenerator::query()
            ->where('operation_coordination_service_id', $coordination->getKey())
            ->where('status', OperationQuoteGenerator::STATUS_PENDING)
            ->latest('id')
            ->firstOrFail();
    }

    /**
     * Aprueba la cotización y genera su orden de servicio (y la factura, si la lleva) por el mismo
     * camino que «Gestionar cotizaciones». Todo o nada; un segundo clic no aprueba dos veces.
     *
     * @return array{order_id: int, order_number: string}
     *
     * @throws RuntimeException con el motivo para el analista
     */
    public static function approve(int $quoteId, User $actor, ?int $patientId = null): array
    {
        return DB::transaction(function () use ($quoteId, $actor, $patientId): array {
            $quote = OperationQuoteGenerator::query()->whereKey($quoteId)->lockForUpdate()->first();

            if (! $quote instanceof OperationQuoteGenerator || ($patientId !== null && (int) $quote->telemedicine_patient_id !== $patientId)) {
                throw new RuntimeException('La cotización ya no existe.');
            }

            if (filled($quote->operation_service_order_id)) {
                throw new RuntimeException('La cotización '.ServiceOrderFlowTrace::quoteLabel($quote).' ya tiene su orden de servicio.');
            }

            if ($quote->status !== OperationQuoteGenerator::STATUS_PENDING) {
                throw new RuntimeException('La cotización '.ServiceOrderFlowTrace::quoteLabel($quote).' ya no está pendiente por aprobar (está '.mb_strtolower((string) $quote->status).').');
            }

            $unpriced = QuoteLinePricing::unpricedCount(is_array($quote->items) ? $quote->items : []);

            if ($unpriced > 0) {
                throw new RuntimeException('La cotización '.ServiceOrderFlowTrace::quoteLabel($quote).' tiene '.($unpriced === 1 ? '1 ítem' : $unpriced.' ítems').' sin precio del proveedor. Complete los precios en «Gestionar cotizaciones» y luego apruébela.');
            }

            $coordination = OperationCoordinationService::query()->whereKey($quote->operation_coordination_service_id)->first();

            if (! $coordination instanceof OperationCoordinationService || ! RetailServiceRegistration::isRetailCoordination($coordination)) {
                throw new RuntimeException('La cotización no pertenece a un registro RETAIL.');
            }

            $data = CoordinationServiceQuoteManager::formDefaults($coordination);
            $data['quote_statuses'] = array_map(
                fn (array $row): array => (int) $row['quote_id'] === $quoteId ? [...$row, 'status' => OperationQuoteGenerator::STATUS_APPROVED, 'is_cash' => false] : $row,
                $data['quote_statuses'],
            );
            $data['service_order_observations'] = 'Orden generada al aprobar de forma directa la cotización del registro RETAIL ('.$actor->name.').';

            $orderId = CoordinationServiceQuoteManager::save($coordination, $data);

            if ($orderId === null || $orderId <= 0) {
                throw new RuntimeException('No se pudo aprobar la cotización ni generar la orden. Revísela en «Gestionar cotizaciones».');
            }

            return [
                'order_id' => $orderId,
                'order_number' => (string) (OperationServiceOrder::query()->whereKey($orderId)->value('order_number') ?? 'la orden'),
            ];
        });
    }

    /**
     * Coordinación sin guardar que solo lleva al paciente: con ella {@see QuoteInvoicePayer} resuelve
     * paciente y grupo corporativo antes de que existan las coordinaciones.
     */
    private static function transientCoordination(TelemedicinePatient $patient): OperationCoordinationService
    {
        $coordination = new OperationCoordinationService;
        $coordination->telemedicine_patient_id = $patient->getKey();
        $coordination->setRelation('telemedicinePatient', $patient);

        return $coordination;
    }
}
