<?php

declare(strict_types=1);

namespace App\Support\Telemedicine;

use App\Models\ObservationCase;
use App\Models\OperationCoordinationService;
use App\Models\OperationDocumentList;
use App\Models\OperationMedicationInvoice;
use App\Models\TelemedicineCase;
use App\Models\TelemedicineConsultationPatient;
use App\Models\TelemedicineInventoryShortage;
use App\Models\TelemedicinePatientMedications;
use App\Models\TelemedicineReceiptUploadLink;
use App\Models\User;
use App\Support\Farmadoc\FarmadocDeliveryTrace;
use App\Support\Farmadoc\FarmadocServiceOrderDispatch;
use App\Support\Operations\CoordinationServiceCoveredItemsFinalizer;
use App\Support\Operations\CoordinationServiceQuoteManager;
use App\Support\Operations\OperationServiceOrderCoordinationSync;
use App\Support\Operations\OperationServiceOrderDocuments;
use App\Support\Operations\QuoteInvoicePayer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Gestión directa: el médico entrega en la consulta un medicamento del Inventario TDG (Farmadoc) con
 * existencia, y carga el comprobante. Reglas de negocio (08/12/2026):
 *
 * - Medicamentos elegidos del Inventario TDG de la sucursal, con existencia mayor a 0.
 * - No cubiertos: solo si el paciente tiene grupo corporativo con dirección; la cotización genera la
 *   factura a nombre de ese grupo. Sin grupo no hay gestión directa: lo gestiona Operaciones.
 * - El comprobante (imagen o documento) y su tipo de documento son obligatorios.
 * - Al registrar la consulta, lo entregado recorre la traza de Operaciones: cotización con TU DOCTOR EN
 *   CASA, C.A. al precio full de venta de Farmadoc (aprobada por el sistema), orden de servicio desde esa
 *   cotización y finalización con el comprobante, que deja los ítems FINALIZADOS y descuenta en Farmadoc
 *   (en cola, sin bloquear). La existencia y el precio se vuelven a consultar al guardar.
 * - Si lo recetado supera la existencia (receta 5, hay 3) el medicamento se divide: 3 FINALIZADOS por
 *   gestión directa y 2 PENDIENTES para que Operaciones los gestione como siempre. Esos 2 no son una
 *   falla al recetar; si al entregarlos tampoco hay existencia, la falla se registra entonces.
 */
final class TelemedicineDirectMedicationDelivery
{
    public const ROW_FLAG = 'direct_delivery';

    public const FORM_FIELD = 'direct_deliveries';

    public const DIRECTORY = 'operation-coordination-services/direct-deliveries';

    public const MAX_FILE_KB = 10240;

    /** Proveedor de la cotización y de la orden de la gestión directa. */
    public const SUPPLIER_NAME = FarmadocDeliveryTrace::OWN_SUPPLIER_NAME;

    /** El médico carga el comprobante en la consulta. */
    public const MODE_NOW = 'now';

    /** Lo carga un tercero desde un link (enfermera, secretaria). */
    public const MODE_LINK = 'link';

    /**
     * ¿La fila puede entregarse en gestión directa? Del Inventario TDG con existencia; si es no cubierto,
     * además el paciente debe tener grupo corporativo al que facturar.
     *
     * @param  array<string, mixed>  $row
     */
    public static function rowIsEligible(array $row, mixed $branchId, bool $corporatePayerAvailable = false): bool
    {
        $pick = self::rowPick($row);

        if ($pick === null || (! $pick['covered'] && ! $corporatePayerAvailable)) {
            return false;
        }

        return self::availableForRow($row, $branchId) > 0;
    }

    /**
     * No cubierto del Inventario TDG con existencia, pero sin grupo corporativo: lo gestiona Operaciones.
     *
     * @param  array<string, mixed>  $row
     */
    public static function rowNeedsCorporatePayer(array $row, mixed $branchId, bool $corporatePayerAvailable): bool
    {
        $pick = self::rowPick($row);

        return $pick !== null && ! $pick['covered'] && ! $corporatePayerAvailable && self::availableForRow($row, $branchId) > 0;
    }

    /**
     * Producto del Inventario TDG elegido en la fila: en «Inventario TDC (cubierto)» o en «No cubierto».
     *
     * @param  array<string, mixed>  $row
     * @return array{inventory_id: int, product_id: int|null, name: string, covered: bool}|null
     */
    public static function rowPick(array $row): ?array
    {
        $covered = TelemedicineMedicationCoverage::farmadocPickFromValue($row['operation_inventory_id'] ?? null);

        if ($covered !== null) {
            return [...$covered, 'covered' => true];
        }

        $uncovered = TelemedicineMedicationCoverage::farmadocPickFromValue($row['medicines'] ?? null);

        return $uncovered !== null ? [...$uncovered, 'covered' => false] : null;
    }

    /**
     * ¿El paciente tiene grupo corporativo con dirección para facturarle los no cubiertos?
     */
    public static function corporatePayerAvailable(?int $patientId): bool
    {
        static $memo = [];

        if ($patientId === null || $patientId <= 0) {
            return false;
        }

        return $memo[$patientId] ??= (function () use ($patientId): bool {
            $payer = QuoteInvoicePayer::options(new OperationCoordinationService(['telemedicine_patient_id' => $patientId]))['corporate'];

            return $payer !== null && filled($payer['address'] ?? null);
        })();
    }

    /**
     * Existencia en la sucursal del medicamento de la fila; null si no es del Inventario TDG.
     *
     * @param  array<string, mixed>  $row
     */
    public static function availableForRow(array $row, mixed $branchId): ?int
    {
        $pick = self::rowPick($row);

        if ($pick === null || blank($branchId)) {
            return null;
        }

        $item = TelemedicineFarmadocMedicationPicker::items($branchId)[$pick['inventory_id']] ?? null;

        return $item === null ? null : (int) $item['available'];
    }

    /**
     * Bloques de comprobante del formulario, uno por fila marcada. Conserva lo ya cargado.
     *
     * @param  array<array-key, mixed>  $rows  filas del repeater de medicamentos
     * @param  array<array-key, mixed>  $current  bloques actuales
     * @return array<string, array{row_key: string, medicine: string, covered: bool, quantity: int, available: int|null, receipt_mode: string, document_type_ids: list<int>, document_file: mixed}>
     */
    public static function formEntries(array $rows, array $current, mixed $branchId): array
    {
        $entries = [];

        foreach ($rows as $key => $row) {
            if (! is_array($row) || ! self::isFlagged($row)) {
                continue;
            }

            $pick = self::rowPick($row);

            if ($pick === null) {
                continue;
            }

            $previous = is_array($current[$key] ?? null) ? $current[$key] : [];
            $typeIds = array_values(array_filter(array_map('intval', (array) ($previous['document_type_ids'] ?? [])), fn (int $id): bool => $id > 0));

            $entries[(string) $key] = [
                'row_key' => (string) $key,
                'medicine' => $pick['name'],
                'covered' => $pick['covered'],
                'quantity' => max(1, (int) ($row['quantity'] ?? 1)),
                'available' => self::availableForRow($row, $branchId),
                'receipt_mode' => ($previous['receipt_mode'] ?? null) === self::MODE_LINK ? self::MODE_LINK : self::MODE_NOW,
                'document_type_ids' => $typeIds !== [] ? $typeIds : self::defaultDocumentTypeIds(),
                'document_file' => $previous['document_file'] ?? null,
            ];
        }

        return $entries;
    }

    /**
     * Clave original de cada fila de medicamentos, en orden, desde el estado del formulario (sin deshidratar).
     *
     * @param  mixed  $rawRows  estado de `medications` en el formulario
     * @return list<string>
     */
    public static function rowKeys(mixed $rawRows): array
    {
        if (! is_array($rawRows)) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $key): string => (string) $key,
            array_keys(array_filter($rawRows, static fn (mixed $row): bool => is_array($row))),
        ));
    }

    /**
     * Valida lo marcado en el formulario y devuelve el comprobante por fila (posición de la fila entre
     * los medicamentos, la misma con que se guardan).
     *
     * Filament renumera las filas al deshidratar el repeater (0, 1, 2…); el comprobante se ligó a la
     * clave original de la fila, por eso se recibe la clave de cada posición desde el estado del formulario.
     *
     * @param  array<string, mixed>  $data  datos deshidratados del formulario
     * @param  list<string>  $rowKeys  clave original de la fila de medicamentos en cada posición
     * @param  bool  $corporatePayerAvailable  el paciente tiene grupo corporativo (requisito de los no cubiertos)
     * @return array<int, array{mode: string, document_file: string|null, document_type_ids: list<int>}>
     *
     * @throws ValidationException
     */
    public static function planFromFormData(array $data, ?array $farmadocBranch, array $rowKeys = [], bool $corporatePayerAvailable = false): array
    {
        $rows = is_array($data['medications'] ?? null) ? $data['medications'] : [];
        $entries = is_array($data[self::FORM_FIELD] ?? null) ? $data[self::FORM_FIELD] : [];
        $entriesByRow = [];

        foreach ($entries as $key => $entry) {
            if (is_array($entry)) {
                $entriesByRow[(string) ($entry['row_key'] ?? $key)] = $entry;
            }
        }

        $plan = [];
        $errors = [];
        $position = 0;

        foreach ($rows as $key => $row) {
            if (! is_array($row)) {
                continue;
            }

            $rowNumber = $position + 1;

            if (self::isFlagged($row)) {
                $pick = self::rowPick($row);
                $entry = $entriesByRow[(string) ($rowKeys[$position] ?? $key)] ?? null;
                $file = is_array($entry) ? self::filePath($entry['document_file'] ?? null) : null;
                $typeIds = is_array($entry)
                    ? array_values(array_unique(array_filter(array_map('intval', (array) ($entry['document_type_ids'] ?? [])), fn (int $id): bool => $id > 0)))
                    : [];
                $viaLink = is_array($entry) && ($entry['receipt_mode'] ?? null) === self::MODE_LINK;

                if ($pick === null || $farmadocBranch === null) {
                    $errors[] = "En la fila {$rowNumber}: la gestión directa solo aplica a medicamentos del Inventario TDG de la sucursal.";
                } elseif (! $pick['covered'] && ! $corporatePayerAvailable) {
                    $errors[] = "En la fila {$rowNumber} ({$pick['name']}): el paciente no tiene grupo corporativo al que facturar; este no cubierto lo gestiona Operaciones.";
                } elseif ($viaLink) {
                    // El comprobante lo carga un tercero desde el link: no frena el registro.
                    $plan[$position] = ['mode' => self::MODE_LINK, 'document_file' => null, 'document_type_ids' => self::defaultDocumentTypeIds()];
                } elseif ($file === null) {
                    $errors[] = "En la fila {$rowNumber} ({$pick['name']}): cargue la imagen o el documento de la gestión directa, o elija «Enviar link» para que la cargue otra persona.";
                } elseif ($typeIds === []) {
                    $errors[] = "En la fila {$rowNumber} ({$pick['name']}): indique el tipo de documento del comprobante.";
                } else {
                    // La finalización de la orden exige el comprobante de entrega de medicamentos.
                    $plan[$position] = ['mode' => self::MODE_NOW, 'document_file' => $file, 'document_type_ids' => array_values(array_unique([...$typeIds, ...self::defaultDocumentTypeIds()]))];
                }
            }

            $position++;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(['data.'.self::FORM_FIELD => $errors]);
        }

        return $plan;
    }

    /**
     * ¿Algún medicamento del plan espera el comprobante por link?
     *
     * @param  array<int, array{mode?: string}>  $plan
     */
    public static function planNeedsLink(array $plan): bool
    {
        foreach ($plan as $entry) {
            if (($entry['mode'] ?? self::MODE_NOW) === self::MODE_LINK) {
                return true;
            }
        }

        return false;
    }

    /**
     * Registra la gestión directa de los medicamentos ya guardados y ligados al servicio, con la traza
     * completa de Operaciones: cotización con TU DOCTOR EN CASA, C.A. al precio full de venta (aprobada
     * por el sistema), orden de servicio desde esa cotización y finalización con el comprobante del
     * médico. La finalización es la de siempre: deja los ítems FINALIZADOS, escribe la bitácora y envía
     * el descuento a Farmadoc en cola.
     *
     * Todo va junto o no va nada. Si algo falla, la consulta sigue: los medicamentos quedan pendientes
     * para Operaciones y el comprobante se guarda en los documentos del servicio.
     *
     * Lo marcado «Enviar link» se registra igual (cotización, orden, factura y descuento en Farmadoc,
     * porque el medicamento ya se entregó), pero la orden queda EN GESTION hasta que el tercero cargue
     * la foto desde el link ({@see TelemedicineReceiptUploadLinks}).
     *
     * @param  array<int, array{mode?: string, document_file: string|null, document_type_ids: list<int>}>  $deliveriesByMedicationId
     * @param  array{id: int, name: string|null}  $farmadocBranch
     * @param  array{name: string|null, phone: string|null, email: string|null}|null  $linkRecipient
     * @return array{delivered: list<string>, pending: list<string>, without_stock: list<string>, quotes: list<string>, orders: list<string>, invoices: list<string>, awaiting: list<string>, awaiting_orders: list<string>, link_url: string|null, link: TelemedicineReceiptUploadLink|null, error: string|null}
     */
    public static function apply(
        TelemedicineConsultationPatient $consultation,
        OperationCoordinationService $coordination,
        array $deliveriesByMedicationId,
        array $farmadocBranch,
        User $actor,
        string $actorName,
        ?array $linkRecipient = null,
    ): array {
        $summary = self::emptySummary();

        if ($deliveriesByMedicationId === []) {
            return $summary;
        }

        $branchId = (int) $farmadocBranch['id'];
        $branchName = trim((string) ($farmadocBranch['name'] ?? '')) ?: 'Sucursal '.$branchId;
        $inventory = FarmadocDeliveryTrace::freshInventory($branchId);
        $typeNames = self::documentTypeNames($deliveriesByMedicationId);
        $consultationLabel = (string) ($consultation->code_reference ?: '#'.$consultation->getKey());

        try {
            DB::transaction(function () use ($consultation, $coordination, $deliveriesByMedicationId, $inventory, $typeNames, $actor, $actorName, $branchName, $consultationLabel, $linkRecipient, &$summary): void {
                $medications = TelemedicinePatientMedications::query()
                    ->whereKey(array_keys($deliveriesByMedicationId))
                    ->where('telemedicine_consultation_patient_id', $consultation->getKey())
                    ->where('operation_coordination_service_id', $coordination->getKey())
                    ->whereNotNull('farmadoc_inventory_id')
                    ->lockForUpdate()
                    ->orderBy('id')
                    ->get();

                $delivered = [];
                $withoutStockDocuments = [];
                $bitacora = [];

                foreach ($medications as $medication) {
                    $delivery = $deliveriesByMedicationId[(int) $medication->getKey()];
                    $name = trim((string) $medication->medicine);
                    $prescribed = max(1, (int) ($medication->quantity ?: 1));
                    $stock = $inventory[(int) $medication->farmadoc_inventory_id] ?? null;
                    $quantity = $stock === null ? 0 : min($prescribed, $stock['available']);

                    if ($quantity <= 0) {
                        // Sin existencia al guardar (o Farmadoc no respondió): todo queda para Operaciones.
                        $summary['without_stock'][] = $name;

                        if (filled($delivery['document_file'] ?? null)) {
                            $withoutStockDocuments[] = self::coordinationDocument($delivery, $typeNames);
                        }

                        $bitacora[] = $name.' × '.$prescribed.': '.($stock === null ? 'no se pudo confirmar la existencia en Farmadoc' : 'sin existencia al registrar la consulta (registrado en Fallas de inventario)').'; queda pendiente para Operaciones'.(filled($delivery['document_file'] ?? null) ? ' (el comprobante quedó en los documentos del servicio)' : '');

                        // Existencia confirmada en cero: falla al recetar, como cualquier cubierto sin existencia.
                        if ($stock !== null) {
                            self::recordOutOfStock($medication, $coordination, $consultation, $prescribed, $branchName, $actorName);
                        }

                        continue;
                    }

                    if ($stock['price'] === null || $stock['price'] <= 0) {
                        throw new RuntimeException('Farmadoc no informó el precio de venta de '.$name.'.'.
                            ' Revise en Farmadoc el % de ganancia del cliente del API de IntegraCorp y que el producto tenga costo.');
                    }

                    if ($quantity < $prescribed) {
                        $remainder = $medication->replicate();
                        $remainder->quantity = $prescribed - $quantity;
                        $remainder->status = 'PENDIENTE';
                        $remainder->inventory_dispatched_at = null;
                        $remainder->inventory_dispatch_source = null;
                        $remainder->inventory_dispatch_order_id = null;
                        $remainder->save();

                        $medication->forceFill(['quantity' => $quantity])->save();
                        $summary['pending'][] = $name.' × '.$remainder->quantity;
                    }

                    // Como al gestionar en Operaciones: la orden finaliza los medicamentos EN GESTION.
                    $medication->forceFill(['status' => 'EN GESTION'])->save();
                    $delivered[] = ['medication' => $medication, 'quantity' => $quantity, 'price' => (float) $stock['price'], 'delivery' => $delivery];
                    $summary['delivered'][] = $name.' × '.$quantity;
                    $bitacora[] = $name.' × '.$quantity.' entregado'
                        .($quantity < $prescribed ? ' (recetado '.$prescribed.'; los '.($prescribed - $quantity).' restantes quedan pendientes para Operaciones)' : '');
                }

                // Una cotización y una orden por cobertura: la cubierta sin factura y la no cubierta con
                // factura al grupo corporativo del paciente. Todas con TU DOCTOR EN CASA, C.A.
                $note = 'Gestión directa del médico '.$actorName.' en la consulta '.$consultationLabel.': entregado al paciente en la consulta.';

                $linkOrderIds = [];
                $linkMedicationIds = [];

                foreach ([self::MODE_NOW, self::MODE_LINK] as $mode) {
                    foreach (['covered' => true, 'uncovered' => false] as $isCovered) {
                        $group = array_values(array_filter($delivered, fn (array $line): bool => (bool) $line['medication']->is_covered === $isCovered
                            && (($line['delivery']['mode'] ?? self::MODE_NOW) === self::MODE_LINK) === ($mode === self::MODE_LINK)));

                        if ($group === []) {
                            continue;
                        }

                        [$quote, $order, $invoice] = FarmadocDeliveryTrace::createApprovedQuoteAndOrder(
                            $coordination,
                            $group,
                            $actorName,
                            $note,
                            $actor,
                            $isCovered ? null : QuoteInvoicePayer::snapshot($coordination, OperationMedicationInvoice::PAYER_CORPORATE, null),
                        );

                        if ($mode === self::MODE_NOW) {
                            OperationServiceOrderDocuments::finalize(
                                $order,
                                array_map(fn (array $line): array => self::orderDocument($line['delivery'], $typeNames), $group),
                                $actor,
                                OperationServiceOrderDocuments::ORIGIN_DIRECT_DELIVERY,
                                null,
                                authorizedBySystemFlow: true,
                            );
                            $summary['orders'][] = (string) $order->order_number;
                        } else {
                            // Entregado en la consulta: se descuenta ya; la orden espera la foto del link.
                            FarmadocServiceOrderDispatch::queue($order, $actorName);
                            $linkOrderIds[] = (int) $order->getKey();
                            $summary['awaiting_orders'][] = (string) $order->order_number;

                            foreach ($group as $line) {
                                $linkMedicationIds[] = (int) $line['medication']->getKey();
                                $summary['awaiting'][] = trim((string) $line['medication']->medicine).' × '.$line['quantity'];
                            }
                        }

                        $summary['quotes'][] = CoordinationServiceQuoteManager::formatCoordinationQuoteNumber((int) $quote->getKey());

                        if ($invoice !== null) {
                            $summary['invoices'][] = (string) $invoice->invoice_number.' ('.$invoice->payer_name.')';
                        }
                    }
                }

                if ($linkOrderIds !== []) {
                    if ($linkRecipient === null) {
                        throw new RuntimeException('Falta la persona a la que se envía el link del comprobante.');
                    }

                    $created = TelemedicineReceiptUploadLinks::create($consultation, $coordination, $linkOrderIds, $linkMedicationIds, $linkRecipient, $actor, $actorName);
                    $summary['link_url'] = $created['url'];
                    $summary['link'] = $created['link'];
                }

                if ($bitacora === []) {
                    return;
                }

                $fresh = OperationCoordinationService::query()->lockForUpdate()->findOrFail($coordination->getKey());
                $description = 'Gestión directa del médico '.$actorName.' en la consulta '.$consultationLabel.' (Inventario TDG '.$branchName.'): '.implode('; ', $bitacora).'.'
                    .($summary['quotes'] !== [] ? ' Cotización(es) '.implode(', ', $summary['quotes']).' aprobada(s) por el sistema (proveedor '.self::SUPPLIER_NAME.').' : '')
                    .($summary['orders'] !== [] ? ' Orden(es) '.implode(', ', $summary['orders']).' finalizada(s) con el comprobante del médico.' : '')
                    .($summary['awaiting_orders'] !== [] && $summary['link'] instanceof TelemedicineReceiptUploadLink
                        ? ' Orden(es) '.implode(', ', $summary['awaiting_orders']).' en gestión, ya descontada(s) de la sucursal, esperando el comprobante por link enviado a '.TelemedicineReceiptUploadLinks::recipientLabel($summary['link']).' (vence el '.$summary['link']->expires_at?->format('d/m/Y h:i A').'). Si no llega, Operaciones carga el comprobante y finaliza como siempre.'
                        : '')
                    .($summary['invoices'] !== [] ? ' Factura de los no cubiertos: '.implode(', ', $summary['invoices']).'.' : '');

                if ($withoutStockDocuments !== []) {
                    $existing = is_array($fresh->uploaded_documents) ? $fresh->uploaded_documents : [];
                    $fresh->uploaded_documents = array_values(array_merge($existing, $withoutStockDocuments));
                }

                self::appendLog($fresh, $description, $actorName);
            });
        } catch (Throwable $exception) {
            FarmadocDeliveryTrace::releaseOrderNumberLock();
            report($exception);
            // Algunas excepciones (p. ej. el bloqueo del número de orden) no traen mensaje.
            $reason = trim($exception->getMessage()) !== '' ? $exception->getMessage() : 'el sistema estaba ocupado generando otra orden; intente de nuevo en unos segundos';
            $summary = [...self::emptySummary(), 'error' => $reason];
            self::keepDocumentsForOperations($consultation, $coordination, $deliveriesByMedicationId, $typeNames, $actorName, $consultationLabel, $reason);
        }

        return $summary;
    }

    /**
     * @return array{delivered: list<string>, pending: list<string>, without_stock: list<string>, quotes: list<string>, orders: list<string>, invoices: list<string>, awaiting: list<string>, awaiting_orders: list<string>, link_url: string|null, link: TelemedicineReceiptUploadLink|null, error: string|null}
     */
    private static function emptySummary(): array
    {
        return ['delivered' => [], 'pending' => [], 'without_stock' => [], 'quotes' => [], 'orders' => [], 'invoices' => [], 'awaiting' => [], 'awaiting_orders' => [], 'link_url' => null, 'link' => null, 'error' => null];
    }

    /**
     * Si la gestión directa no se pudo registrar: los comprobantes quedan en el servicio y Operaciones
     * gestiona los medicamentos como siempre.
     *
     * @param  array<int, array{document_file: string, document_type_ids: list<int>}>  $deliveriesByMedicationId
     * @param  array<int, string>  $typeNames
     */
    private static function keepDocumentsForOperations(TelemedicineConsultationPatient $consultation, OperationCoordinationService $coordination, array $deliveriesByMedicationId, array $typeNames, string $actorName, string $consultationLabel, string $reason): void
    {
        try {
            DB::transaction(function () use ($coordination, $deliveriesByMedicationId, $typeNames, $actorName, $consultationLabel, $reason): void {
                $fresh = OperationCoordinationService::query()->lockForUpdate()->findOrFail($coordination->getKey());
                $existing = is_array($fresh->uploaded_documents) ? $fresh->uploaded_documents : [];
                $fresh->uploaded_documents = array_values(array_merge($existing, array_map(
                    fn (array $delivery): array => self::coordinationDocument($delivery, $typeNames),
                    array_values(array_filter($deliveriesByMedicationId, fn (array $delivery): bool => filled($delivery['document_file'] ?? null))),
                )));

                self::appendLog($fresh, 'Gestión directa del médico '.$actorName.' en la consulta '.$consultationLabel.': no se pudo registrar ('.$reason.'). Los medicamentos quedan pendientes para Operaciones y los comprobantes del médico están en los documentos del servicio.', $actorName);
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Falla «Sin existencia» al recetar: el médico marcó la gestión directa pero al guardar Farmadoc ya
     * estaba en cero. Mismos datos que {@see TelemedicineInventoryShortageRecorder}.
     */
    private static function recordOutOfStock(TelemedicinePatientMedications $medication, OperationCoordinationService $coordination, TelemedicineConsultationPatient $consultation, int $prescribed, string $branchName, string $actorName): void
    {
        if (! Schema::hasTable('telemedicine_inventory_shortages')) {
            return;
        }

        TelemedicineInventoryShortage::query()->create([
            'medicine' => TelemedicineMedicationCoverage::normalizeManualName((string) $medication->medicine),
            'reason' => TelemedicineInventoryShortage::REASON_OUT_OF_STOCK,
            'origin' => TelemedicineInventoryShortage::ORIGIN_PRESCRIPTION,
            'is_covered' => (bool) $medication->is_covered,
            'operation_inventory_id' => null,
            'existence' => 0,
            'requested_quantity' => $prescribed,
            'warehouse' => mb_substr($branchName, 0, 100),
            'farmadoc_branch_id' => $medication->farmadoc_branch_id,
            'farmadoc_inventory_id' => $medication->farmadoc_inventory_id,
            'farmadoc_product_id' => $medication->farmadoc_product_id,
            'telemedicine_case_id' => $medication->telemedicine_case_id ?? $coordination->telemedicine_case_id,
            'case_code' => TelemedicineCase::query()->whereKey($medication->telemedicine_case_id ?? $coordination->telemedicine_case_id)->value('code'),
            'telemedicine_patient_id' => $medication->telemedicine_patient_id ?? $coordination->telemedicine_patient_id,
            'patient_name' => mb_substr((string) TelemedicinePatientDisplayName::forCoordination($coordination), 0, 255) ?: null,
            'patient_identification' => filled($coordination->ci_patient) ? mb_substr((string) $coordination->ci_patient, 0, 50) : null,
            'telemedicine_doctor_id' => $medication->telemedicine_doctor_id ?? $consultation->telemedicine_doctor_id,
            'doctor_name' => mb_substr($actorName, 0, 255),
            'telemedicine_consultation_patient_id' => $consultation->getKey(),
            'telemedicine_patient_medication_id' => $medication->getKey(),
            'status' => TelemedicineInventoryShortage::STATUS_PENDING,
            'created_by' => mb_substr($actorName, 0, 255),
        ]);
    }

    private static function appendLog(OperationCoordinationService $coordination, string $description, string $actorName): void
    {
        $previous = trim((string) ($coordination->observations ?? ''));
        $coordination->observations = $previous !== '' ? $previous."\n\n".$description : $description;
        $coordination->updated_by = $actorName;
        $coordination->save();

        if (filled($coordination->telemedicine_case_id)) {
            ObservationCase::query()->create([
                'telemedicine_case_id' => $coordination->telemedicine_case_id,
                'description' => $description,
                'created_by' => $actorName,
            ]);
        }

        OperationServiceOrderCoordinationSync::refreshCoordinationStatus($coordination->fresh() ?? $coordination);
    }

    /**
     * @return list<int>
     */
    public static function defaultDocumentTypeIds(): array
    {
        $id = once(static fn (): ?int => OperationDocumentList::query()
            ->where('name', CoordinationServiceCoveredItemsFinalizer::MEDICATION_DELIVERY_RECEIPT_DOCUMENT_NAME)
            ->value('id'));

        return $id !== null ? [(int) $id] : [];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function isFlagged(array $row): bool
    {
        return filter_var($row[self::ROW_FLAG] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param  array<int, array{document_file: string, document_type_ids: list<int>}>  $deliveries
     * @return array<int, string>
     */
    private static function documentTypeNames(array $deliveries): array
    {
        return OperationDocumentList::query()
            ->whereIn('id', collect($deliveries)->pluck('document_type_ids')->flatten()->filter()->unique()->all())
            ->pluck('name', 'id')
            ->mapWithKeys(fn (mixed $name, mixed $id): array => [(int) $id => (string) $name])
            ->all();
    }

    /**
     * Documento para la orden, con la forma de {@see OperationServiceOrderDocuments::fromForm()}.
     *
     * @param  array{document_file: string, document_type_ids: list<int>}  $delivery
     * @param  array<int, string>  $typeNames
     * @return array{document_name: string, file_path: string, document_type_ids: list<int>, document_types: list<string>, uploaded_at: string}
     */
    private static function orderDocument(array $delivery, array $typeNames): array
    {
        $name = trim((string) pathinfo($delivery['document_file'], PATHINFO_FILENAME));

        return [
            'document_name' => $name !== '' ? $name : basename($delivery['document_file']),
            'file_path' => $delivery['document_file'],
            'document_type_ids' => $delivery['document_type_ids'],
            'document_types' => array_values(array_filter(array_map(fn (int $id): string => $typeNames[$id] ?? '', $delivery['document_type_ids']))),
            'uploaded_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * Documento para el servicio (cuando no hubo entrega por gestión directa).
     *
     * @param  array{document_file: string, document_type_ids: list<int>}  $delivery
     * @param  array<int, string>  $typeNames
     * @return array<string, mixed>
     */
    private static function coordinationDocument(array $delivery, array $typeNames): array
    {
        $documents = CoordinationServiceCoveredItemsFinalizer::mapFormDocuments([
            'documents' => [[
                'document_file' => $delivery['document_file'],
                'document_type_ids' => $delivery['document_type_ids'],
                'service_item_keys' => [],
            ]],
        ], $typeNames);

        return [...($documents[0] ?? ['file_path' => $delivery['document_file']]), 'origin' => 'GESTION DIRECTA'];
    }

    private static function filePath(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        $value = is_string($value) ? trim($value) : '';

        return $value !== '' ? $value : null;
    }
}
