<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\OperationAccountsReceivable;
use App\Models\OperationCoordinationService;
use App\Models\OperationInventory;
use App\Models\OperationInventoryEntry;
use App\Models\OperationInventoryProductStock;
use App\Models\OperationInventoryType;
use App\Models\OperationMedicationInvoice;
use App\Models\OperationMedicationInvoiceEvent;
use App\Models\OperationMedicationInvoiceItem;
use App\Models\TelemedicinePatientMedications;
use App\Models\User;
use App\Support\SecurityAudit;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Ciclo de una factura a paciente: PENDIENTE POR COBRAR → (FACTURADA) → COBRADA, o ANULADA.
 * Solo una factura por cobrar (pendiente o facturada) puede cobrarse o anularse. FACTURADA significa
 * que ya se le emitió la factura al cliente o a la empresa (exige el N.º de factura) y falta cobrarla.
 *
 * Anular devuelve las unidades al almacén del que salieron, deja el medicamento recetado
 * PENDIENTE (puede gestionarse de nuevo) y reabre la coordinación si estaba finalizada.
 */
final class MedicationInvoiceLifecycle
{
    public const AUDIT_PAID = 'AUDIT_OPERATIONS_MEDICATION_INVOICE_PAID';

    public const AUDIT_ANNULLED = 'AUDIT_OPERATIONS_MEDICATION_INVOICE_ANNULLED';

    public const AUDIT_NUMBER_SET = 'AUDIT_OPERATIONS_MEDICATION_INVOICE_NUMBER_SET';

    public const AUDIT_PAYMENT_REVERTED = 'AUDIT_OPERATIONS_MEDICATION_INVOICE_PAYMENT_REVERTED';

    public const AUDIT_INVOICED = 'AUDIT_OPERATIONS_MEDICATION_INVOICE_INVOICED';

    public const AUDIT_INVOICED_REVERTED = 'AUDIT_OPERATIONS_MEDICATION_INVOICE_INVOICED_REVERTED';

    public const REVERT_REASON_MIN = 10;

    public const RESTOCK_ENTRY_TYPE = 'REPOSICIÓN DE INVENTARIO';

    /**
     * @return array<string, string>
     */
    public static function paymentMethodOptions(): array
    {
        return [
            'TRANSFERENCIA_BS' => 'Transferencia en bolívares',
            'PAGO_MOVIL' => 'Pago móvil',
            'PUNTO_DE_VENTA' => 'Punto de venta',
            'EFECTIVO_BS' => 'Efectivo en bolívares',
            'EFECTIVO_USD' => 'Efectivo en dólares',
            'ZELLE' => 'Zelle',
            'TRANSFERENCIA_USD' => 'Transferencia en dólares',
        ];
    }

    public static function paymentMethodLabel(?string $method): string
    {
        return self::paymentMethodOptions()[(string) $method] ?? (filled($method) ? (string) $method : '—');
    }

    public static function paymentMethodRequiresReference(?string $method): bool
    {
        return ! in_array($method, ['EFECTIVO_BS', 'EFECTIVO_USD'], true);
    }

    /**
     * Deja el número tal como lo escribe el analista, en mayúsculas y sin espacios repetidos.
     */
    public static function normalizeManualNumber(mixed $number): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', is_scalar($number) ? (string) $number : '')));
    }

    /**
     * Motivo por el que el número no sirve, o null si sirve.
     */
    public static function manualNumberProblem(string $number): ?string
    {
        if ($number === '') {
            return 'Escriba el número de la factura.';
        }

        if (mb_strlen($number) > OperationMedicationInvoice::MANUAL_NUMBER_MAX) {
            return 'El número no puede pasar de '.OperationMedicationInvoice::MANUAL_NUMBER_MAX.' caracteres.';
        }

        if (preg_match('/^[A-Z0-9][A-Z0-9 .\/-]*$/u', $number) !== 1) {
            return 'Use solo letras, números, guion, barra, punto o espacio, empezando por una letra o un número.';
        }

        return null;
    }

    /**
     * Registra o corrige el número de factura que escribe el analista. Desde entonces es el número
     * que se muestra; el interno (FAC-…) no cambia. No se repite entre facturas (ni con el número
     * interno de otra) y no se registra en una factura anulada. Corregirlo exige un motivo.
     *
     * @throws MedicationInvoiceException
     */
    public static function setManualNumber(OperationMedicationInvoice $invoice, mixed $number, ?string $reason = null, ?User $user = null): OperationMedicationInvoice
    {
        $user ??= Auth::user();
        $userName = filled($user?->name) ? (string) $user->name : 'SISTEMA';
        $number = self::normalizeManualNumber($number);
        $reason = trim((string) $reason);

        if (($problem = self::manualNumberProblem($number)) !== null) {
            throw new MedicationInvoiceException($problem);
        }

        try {
            [$result, $previous] = DB::transaction(function () use ($invoice, $number, $reason, $userName, $user): array {
                $locked = OperationMedicationInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->first();

                if (! $locked instanceof OperationMedicationInvoice) {
                    throw new MedicationInvoiceException('La factura ya no existe.');
                }

                if ($locked->status === OperationMedicationInvoice::STATUS_ANNULLED) {
                    throw new MedicationInvoiceException('La factura '.$locked->displayNumber().' está anulada: no se le registra número.');
                }

                $previous = filled($locked->manual_invoice_number) ? (string) $locked->manual_invoice_number : null;

                if ($previous === $number) {
                    throw new MedicationInvoiceException('La factura ya tiene el número '.$number.'.');
                }

                if ($previous !== null && mb_strlen($reason) < 5) {
                    throw new MedicationInvoiceException('Indique el motivo de la corrección.');
                }

                $taken = OperationMedicationInvoice::query()
                    ->whereKeyNot($locked->getKey())
                    ->where(fn ($query) => $query->where('manual_invoice_number', $number)->orWhere('invoice_number', $number))
                    ->first(['id', 'invoice_number', 'manual_invoice_number', 'patient_name']);

                if ($taken instanceof OperationMedicationInvoice) {
                    throw new MedicationInvoiceException('El número '.$number.' ya lo tiene la factura de '.$taken->patient_name.' ('.$taken->invoice_number.').');
                }

                $locked->forceFill([
                    'manual_invoice_number' => $number,
                    'manual_invoice_number_set_at' => now(),
                    'manual_invoice_number_set_by_name' => $userName,
                ])->save();

                OperationMedicationInvoiceEvent::query()->create([
                    'operation_medication_invoice_id' => $locked->getKey(),
                    'event' => OperationMedicationInvoiceEvent::EVENT_NUMBER_SET,
                    'description' => $previous === null
                        ? 'Número de factura '.$number.' registrado por '.$userName.' (número interno '.$locked->invoice_number.').'
                        : 'Número de factura corregido por '.$userName.': '.$previous.' → '.$number.'. Motivo: '.$reason.'.',
                    'payload' => ['previous' => $previous, 'number' => $number, 'reason' => $reason !== '' ? $reason : null],
                    'user_id' => $user?->getKey(),
                    'user_name' => $userName,
                ]);

                return [$locked, $previous];
            });
        } catch (UniqueConstraintViolationException) {
            throw new MedicationInvoiceException('El número '.$number.' acaba de registrarse en otra factura. Revise e intente con otro.');
        }

        SecurityAudit::log(self::AUDIT_NUMBER_SET, MedicationInvoiceIssuer::AUDIT_ROUTE, [
            'operation_medication_invoice_id' => $result->getKey(),
            'previous' => $previous,
            'number' => $number,
        ], $user);

        return $result;
    }

    /**
     * @param  array{paid_at: mixed, payment_method: mixed, payment_reference?: mixed, payment_notes?: mixed}  $data
     *
     * @throws MedicationInvoiceException
     */
    public static function registerPayment(OperationMedicationInvoice $invoice, array $data, ?User $user = null): OperationMedicationInvoice
    {
        $user ??= Auth::user();
        $userName = filled($user?->name) ? (string) $user->name : 'SISTEMA';
        $method = (string) ($data['payment_method'] ?? '');
        $reference = trim((string) ($data['payment_reference'] ?? ''));
        $notes = trim((string) ($data['payment_notes'] ?? ''));
        $paidAt = self::parseDate($data['paid_at'] ?? null);

        if (! array_key_exists($method, self::paymentMethodOptions())) {
            throw new MedicationInvoiceException('Seleccione la forma de pago.');
        }

        if (self::paymentMethodRequiresReference($method) && $reference === '') {
            throw new MedicationInvoiceException('Indique la referencia del pago.');
        }

        if ($paidAt === null) {
            throw new MedicationInvoiceException('Indique la fecha del pago.');
        }

        $result = DB::transaction(function () use ($invoice, $method, $reference, $notes, $paidAt, $userName, $user): OperationMedicationInvoice {
            $locked = self::lockPending($invoice);

            if ($paidAt->isAfter(now()->endOfDay())) {
                throw new MedicationInvoiceException('La fecha del pago no puede ser posterior a hoy.');
            }

            if ($paidAt->lt($locked->issued_at->copy()->startOfDay())) {
                throw new MedicationInvoiceException('La fecha del pago no puede ser anterior a la emisión de la factura ('.$locked->issued_at->format('d/m/Y').').');
            }

            $locked->forceFill([
                'status' => OperationMedicationInvoice::STATUS_PAID,
                'paid_at' => $paidAt->toDateString(),
                'payment_method' => $method,
                'payment_reference' => $reference !== '' ? mb_substr($reference, 0, 120) : null,
                'payment_notes' => $notes !== '' ? mb_substr($notes, 0, 2000) : null,
                'payment_registered_at' => now(),
                'payment_registered_by_name' => $userName,
            ])->save();

            self::syncReceivable($locked, OperationAccountsReceivable::STATUS_PAID, $userName);

            OperationMedicationInvoiceEvent::query()->create([
                'operation_medication_invoice_id' => $locked->getKey(),
                'event' => OperationMedicationInvoiceEvent::EVENT_PAID,
                'description' => 'Pago total registrado por '.$userName.': '.self::paymentMethodLabel($method)
                    .($reference !== '' ? ', referencia '.$reference : '')
                    .', del '.$paidAt->format('d/m/Y').'. Monto US$ '.number_format((float) $locked->total_usd, 2, '.', ',').'.',
                'payload' => ['payment_method' => $method, 'payment_reference' => $reference, 'paid_at' => $paidAt->toDateString()],
                'user_id' => $user?->getKey(),
                'user_name' => $userName,
            ]);

            return $locked;
        });

        SecurityAudit::log(self::AUDIT_PAID, MedicationInvoiceIssuer::AUDIT_ROUTE, [
            'operation_medication_invoice_id' => $result->getKey(),
            'payment_method' => $method,
            'total_usd' => (float) $result->total_usd,
        ], $user);

        return $result;
    }

    /**
     * Marca como FACTURADA una factura pendiente por cobrar: ya se le emitió la factura al cliente o a la
     * empresa. Exige el N.º de factura: si no lo tiene, se registra aquí con las mismas reglas de siempre
     * (no se repite). Número y marca van juntos: si algo falla no queda ninguno. La cuenta por cobrar
     * sigue PENDIENTE (la deuda sigue abierta).
     *
     * @throws MedicationInvoiceException
     */
    public static function markInvoiced(OperationMedicationInvoice $invoice, mixed $number = null, ?User $user = null): OperationMedicationInvoice
    {
        $user ??= Auth::user();
        $userName = filled($user?->name) ? (string) $user->name : 'SISTEMA';

        $result = DB::transaction(function () use ($invoice, $number, $userName, $user): OperationMedicationInvoice {
            $current = OperationMedicationInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->first();

            if (! $current instanceof OperationMedicationInvoice) {
                throw new MedicationInvoiceException('La factura ya no existe.');
            }

            if (! $current->isPendingPayment()) {
                throw new MedicationInvoiceException('La factura '.$current->displayNumber().' está '.mb_strtolower(self::statusLabel($current->status)).': solo una pendiente por cobrar se marca como facturada.');
            }

            if (! $current->hasManualNumber()) {
                if (self::normalizeManualNumber($number) === '') {
                    throw new MedicationInvoiceException('La factura '.$current->displayNumber().' no tiene N.º de factura: regístrelo para marcarla como facturada.');
                }

                self::setManualNumber($current, $number, null, $user);
            }

            $locked = OperationMedicationInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            $locked->forceFill([
                'status' => OperationMedicationInvoice::STATUS_INVOICED,
                'invoiced_at' => now(),
                'invoiced_by_name' => mb_substr($userName, 0, 120),
            ])->save();

            OperationMedicationInvoiceEvent::query()->create([
                'operation_medication_invoice_id' => $locked->getKey(),
                'event' => OperationMedicationInvoiceEvent::EVENT_INVOICED,
                'description' => 'Marcada como facturada por '.$userName.' con el N.º de factura '.$locked->manual_invoice_number.'. Falta cobrarla.',
                'payload' => ['number' => $locked->manual_invoice_number],
                'user_id' => $user?->getKey(),
                'user_name' => $userName,
            ]);

            return $locked;
        });

        SecurityAudit::log(self::AUDIT_INVOICED, MedicationInvoiceIssuer::AUDIT_ROUTE, [
            'operation_medication_invoice_id' => $result->getKey(),
            'number' => $result->manual_invoice_number,
        ], $user);

        return $result;
    }

    /**
     * Quita la marca de FACTURADA (vuelve a PENDIENTE POR COBRAR). Exige motivo. El N.º de factura no se toca.
     *
     * @throws MedicationInvoiceException
     */
    public static function unmarkInvoiced(OperationMedicationInvoice $invoice, string $reason, ?User $user = null): OperationMedicationInvoice
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < self::REVERT_REASON_MIN) {
            throw new MedicationInvoiceException('Explique por qué se quita la marca de facturada (al menos '.self::REVERT_REASON_MIN.' caracteres).');
        }

        $user ??= Auth::user();
        $userName = filled($user?->name) ? (string) $user->name : 'SISTEMA';

        $result = DB::transaction(function () use ($invoice, $reason, $userName, $user): OperationMedicationInvoice {
            $locked = OperationMedicationInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->first();

            if (! $locked instanceof OperationMedicationInvoice) {
                throw new MedicationInvoiceException('La factura ya no existe.');
            }

            if (! $locked->isInvoiced()) {
                throw new MedicationInvoiceException('La factura '.$locked->displayNumber().' no está facturada (está '.mb_strtolower(self::statusLabel($locked->status)).').');
            }

            $previous = ['invoiced_at' => $locked->invoiced_at?->toDateTimeString(), 'invoiced_by_name' => $locked->invoiced_by_name];

            $locked->forceFill([
                'status' => OperationMedicationInvoice::STATUS_PENDING_PAYMENT,
                'invoiced_at' => null,
                'invoiced_by_name' => null,
            ])->save();

            OperationMedicationInvoiceEvent::query()->create([
                'operation_medication_invoice_id' => $locked->getKey(),
                'event' => OperationMedicationInvoiceEvent::EVENT_INVOICED_REVERTED,
                'description' => 'Marca de facturada quitada por '.$userName.'; vuelve a pendiente por cobrar. Motivo: '.mb_substr($reason, 0, 1500)
                    .(filled($previous['invoiced_by_name']) ? '. La había marcado '.$previous['invoiced_by_name'] : '').'.',
                'payload' => ['reason' => $reason, 'previous' => $previous],
                'user_id' => $user?->getKey(),
                'user_name' => $userName,
            ]);

            return $locked;
        });

        SecurityAudit::log(self::AUDIT_INVOICED_REVERTED, MedicationInvoiceIssuer::AUDIT_ROUTE, [
            'operation_medication_invoice_id' => $result->getKey(),
        ], $user);

        return $result;
    }

    /**
     * Deshace un pago registrado por error (solo SUPERADMIN, lo controla quien llama). La factura vuelve
     * a FACTURADA si ya se le había emitido al cliente, o a PENDIENTE POR COBRAR; su cuenta por cobrar
     * vuelve a PENDIENTE. Los datos del pago quedan en la bitácora.
     *
     * @throws MedicationInvoiceException
     */
    public static function revertPayment(OperationMedicationInvoice $invoice, string $reason, ?User $user = null): OperationMedicationInvoice
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < self::REVERT_REASON_MIN) {
            throw new MedicationInvoiceException('Explique por qué se deshace el pago (al menos '.self::REVERT_REASON_MIN.' caracteres).');
        }

        $user ??= Auth::user();
        $userName = filled($user?->name) ? (string) $user->name : 'SISTEMA';

        [$result, $previous] = DB::transaction(function () use ($invoice, $reason, $userName, $user): array {
            $locked = OperationMedicationInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->first();

            if (! $locked instanceof OperationMedicationInvoice) {
                throw new MedicationInvoiceException('La factura ya no existe.');
            }

            if ($locked->status !== OperationMedicationInvoice::STATUS_PAID) {
                throw new MedicationInvoiceException('La factura '.$locked->displayNumber().' no está cobrada (está '.self::statusLabel($locked->status).').');
            }

            $previous = [
                'paid_at' => $locked->paid_at?->toDateString(),
                'payment_method' => $locked->payment_method,
                'payment_reference' => $locked->payment_reference,
                'payment_notes' => $locked->payment_notes,
                'payment_registered_at' => $locked->payment_registered_at?->toDateTimeString(),
                'payment_registered_by_name' => $locked->payment_registered_by_name,
            ];

            // Si ya se le había emitido la factura al cliente, vuelve a FACTURADA; si no, a PENDIENTE.
            $backTo = $locked->wasInvoiced() ? OperationMedicationInvoice::STATUS_INVOICED : OperationMedicationInvoice::STATUS_PENDING_PAYMENT;

            $locked->forceFill([
                'status' => $backTo,
                'paid_at' => null,
                'payment_method' => null,
                'payment_reference' => null,
                'payment_notes' => null,
                'payment_registered_at' => null,
                'payment_registered_by_name' => null,
            ])->save();

            self::syncReceivable($locked, OperationAccountsReceivable::STATUS_PENDING_PAYMENT, $userName);

            OperationMedicationInvoiceEvent::query()->create([
                'operation_medication_invoice_id' => $locked->getKey(),
                'event' => OperationMedicationInvoiceEvent::EVENT_PAYMENT_REVERTED,
                'description' => 'Pago deshecho por '.$userName.'; la factura vuelve a '.mb_strtolower(self::statusLabel($backTo)).'. Motivo: '.mb_substr($reason, 0, 1500)
                    .'. Pago anterior: '.self::paymentMethodLabel($previous['payment_method'])
                    .(filled($previous['payment_reference']) ? ', referencia '.$previous['payment_reference'] : '')
                    .(filled($previous['paid_at']) ? ', del '.Carbon::parse($previous['paid_at'])->format('d/m/Y') : '')
                    .(filled($previous['payment_registered_by_name']) ? ', registrado por '.$previous['payment_registered_by_name'] : '').'.',
                'payload' => ['reason' => $reason, 'previous_payment' => $previous],
                'user_id' => $user?->getKey(),
                'user_name' => $userName,
            ]);

            return [$locked, $previous];
        });

        SecurityAudit::log(self::AUDIT_PAYMENT_REVERTED, MedicationInvoiceIssuer::AUDIT_ROUTE, [
            'operation_medication_invoice_id' => $result->getKey(),
            'previous_payment_method' => $previous['payment_method'],
            'previous_paid_at' => $previous['paid_at'],
            'total_usd' => (float) $result->total_usd,
        ], $user);

        return $result;
    }

    /**
     * @throws MedicationInvoiceException
     */
    public static function annul(OperationMedicationInvoice $invoice, string $reason, ?User $user = null): OperationMedicationInvoice
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 10) {
            throw new MedicationInvoiceException('Explique el motivo de la anulación (al menos 10 caracteres).');
        }

        $user ??= Auth::user();
        $userName = filled($user?->name) ? (string) $user->name : 'SISTEMA';

        $result = DB::transaction(function () use ($invoice, $reason, $userName, $user): OperationMedicationInvoice {
            $locked = self::lockPending($invoice);

            // Lo facturado desde una cotización lo entrega el proveedor: no hay existencia que devolver.
            if (! $locked->isMedications() || $locked->isFromQuote()) {
                return self::annulServiceInvoice($locked, $reason, $userName, $user);
            }

            $items = OperationMedicationInvoiceItem::query()
                ->where('operation_medication_invoice_id', $locked->getKey())
                ->orderBy('operation_inventory_product_id')
                ->orderBy('operation_inventory_ubication_id')
                ->lockForUpdate()
                ->get();

            $typeId = (int) (OperationInventoryType::query()->orderBy('id')->value('id') ?? 1);
            $restockLines = [];

            foreach ($items as $item) {
                if ($item->restocked_at !== null) {
                    continue;
                }

                $inventory = OperationInventory::query()
                    ->where('operation_inventory_product_id', $item->operation_inventory_product_id)
                    ->where('operation_inventory_ubication_id', $item->operation_inventory_ubication_id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();

                $stock = OperationInventoryProductStock::query()
                    ->where('operation_inventory_product_id', $item->operation_inventory_product_id)
                    ->where('operation_inventory_ubication_id', $item->operation_inventory_ubication_id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();

                if (! $inventory instanceof OperationInventory || ! $stock instanceof OperationInventoryProductStock) {
                    throw new MedicationInvoiceException(
                        '«'.$item->product_name.'» ya no está registrado en '.($item->ubication_name ?? 'su almacén').'. No se puede devolver la existencia; avise a soporte antes de anular.'
                    );
                }

                $inventory->existence = (int) $inventory->existence + (int) $item->quantity;
                $inventory->updated_by = $userName;
                $inventory->save();

                $stock->existence = (int) $stock->existence + (int) $item->quantity;
                $stock->updated_by = $userName;
                $stock->save();

                OperationInventoryEntry::query()->create([
                    'operation_inventory_id' => $inventory->getKey(),
                    'operation_inventory_product_id' => $item->operation_inventory_product_id,
                    'operation_inventory_ubication_id' => $item->operation_inventory_ubication_id,
                    'quantity' => (int) $item->quantity,
                    'operation_inventory_type_id' => $typeId,
                    'created_by' => $userName,
                    'type_entry' => self::RESTOCK_ENTRY_TYPE,
                ]);

                $item->forceFill(['restocked_at' => now()])->save();
                $restockLines[] = $item->product_name.' × '.$item->quantity.' ('.($item->ubication_name ?? '—').')';
            }

            $medicationIds = $items->pluck('telemedicine_patient_medication_id')->filter()->unique()->values()->all();

            TelemedicinePatientMedications::query()
                ->whereIn('id', $medicationIds === [] ? [0] : $medicationIds)
                ->where('inventory_dispatch_source', MedicationInvoiceIssuer::DISPATCH_SOURCE_INVOICE)
                ->lockForUpdate()
                ->get()
                ->each(fn (TelemedicinePatientMedications $medication) => $medication->forceFill([
                    'status' => 'PENDIENTE',
                    'inventory_dispatched_at' => null,
                    'inventory_dispatch_source' => null,
                    'inventory_dispatch_order_id' => null,
                ])->save());

            $locked->forceFill([
                'status' => OperationMedicationInvoice::STATUS_ANNULLED,
                'annulled_at' => now(),
                'annulled_by_name' => $userName,
                'annulment_reason' => mb_substr($reason, 0, 2000),
            ])->save();

            self::syncReceivable($locked, OperationAccountsReceivable::STATUS_ANNULLED, $userName);

            $description = 'Factura '.$locked->displayNumber().' anulada por '.$userName.'. Motivo: '.$reason.'. '
                .'Existencia devuelta: '.($restockLines !== [] ? implode('; ', $restockLines) : 'ninguna').'. '
                .'Los medicamentos volvieron a PENDIENTE.';

            OperationMedicationInvoiceEvent::query()->create([
                'operation_medication_invoice_id' => $locked->getKey(),
                'event' => OperationMedicationInvoiceEvent::EVENT_ANNULLED,
                'description' => $description,
                'payload' => ['reason' => $reason, 'medication_ids' => $medicationIds],
                'user_id' => $user?->getKey(),
                'user_name' => $userName,
            ]);

            $coordination = OperationCoordinationService::query()
                ->whereKey($locked->operation_coordination_service_id)
                ->lockForUpdate()
                ->first();

            if ($coordination instanceof OperationCoordinationService) {
                if (mb_strtoupper(trim((string) $coordination->status)) === 'FINALIZADO') {
                    $coordination->status = 'EN GESTION';
                }

                MedicationInvoiceIssuer::appendCoordinationLog($coordination, $description, $userName, $user?->getKey());
            }

            return $locked;
        });

        SecurityAudit::log(self::AUDIT_ANNULLED, MedicationInvoiceIssuer::AUDIT_ROUTE, [
            'operation_medication_invoice_id' => $result->getKey(),
            'reason' => $reason,
            'total_usd' => (float) $result->total_usd,
        ], $user);

        return $result;
    }

    /**
     * Anulación de una factura de laboratorios, estudios o especialistas. No hay existencia que
     * devolver y los ítems siguen el curso de su orden: si el servicio ya no se realizará, el
     * analista cancela o anula la orden después (antes no podía: la factura vigente lo impide).
     * Si la orden ya está finalizada, el servicio se realizó y la factura no se anula.
     *
     * @throws MedicationInvoiceException
     */
    private static function annulServiceInvoice(OperationMedicationInvoice $locked, string $reason, string $userName, ?User $user): OperationMedicationInvoice
    {
        $order = filled($locked->operation_service_order_id)
            ? \App\Models\OperationServiceOrder::query()->whereKey($locked->operation_service_order_id)->lockForUpdate()->first()
            : null;

        if ($order !== null && mb_strtoupper(trim((string) $order->status)) === 'FINALIZADO') {
            throw new MedicationInvoiceException(
                'La orden '.($order->order_number ?: '#'.$order->getKey()).' ya está FINALIZADA: el servicio se realizó y la factura no se puede anular.'
            );
        }

        $locked->forceFill([
            'status' => OperationMedicationInvoice::STATUS_ANNULLED,
            'annulled_at' => now(),
            'annulled_by_name' => $userName,
            'annulment_reason' => mb_substr($reason, 0, 2000),
        ])->save();

        self::syncReceivable($locked, OperationAccountsReceivable::STATUS_ANNULLED, $userName);

        $orderActive = $order !== null && ! in_array(mb_strtoupper(trim((string) $order->status)), ['CANCELADA', 'CANCELADO', 'CADUCADA', 'ANULADA'], true);
        $description = 'Factura '.$locked->displayNumber().' ('.mb_strtolower(OperationMedicationInvoice::typeLabel($locked->invoice_type)).') anulada por '.$userName.'. Motivo: '.$reason.'.'
            .($orderActive
                ? ' La orden '.($order->order_number ?: '#'.$order->getKey()).' sigue activa: si el servicio ya no se realizará, cancélela o anúlela.'
                : '');

        OperationMedicationInvoiceEvent::query()->create([
            'operation_medication_invoice_id' => $locked->getKey(),
            'event' => OperationMedicationInvoiceEvent::EVENT_ANNULLED,
            'description' => $description,
            'payload' => ['reason' => $reason, 'operation_service_order_id' => $order?->getKey(), 'order_active' => $orderActive],
            'user_id' => $user?->getKey(),
            'user_name' => $userName,
        ]);

        $coordination = OperationCoordinationService::query()->whereKey($locked->operation_coordination_service_id)->lockForUpdate()->first();

        if ($coordination instanceof OperationCoordinationService) {
            MedicationInvoiceIssuer::appendCoordinationLog($coordination, $description, $userName, $user?->getKey());
        }

        return $locked;
    }

    /**
     * @throws MedicationInvoiceException
     */
    private static function lockPending(OperationMedicationInvoice $invoice): OperationMedicationInvoice
    {
        $locked = OperationMedicationInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->first();

        if (! $locked instanceof OperationMedicationInvoice) {
            throw new MedicationInvoiceException('La factura ya no existe.');
        }

        if (! $locked->isCollectable()) {
            throw new MedicationInvoiceException('La factura '.$locked->displayNumber().' ya está '.self::statusLabel($locked->status).'. Recargue la página.');
        }

        return $locked;
    }

    private static function syncReceivable(OperationMedicationInvoice $invoice, string $status, string $userName): void
    {
        OperationAccountsReceivable::query()
            ->where('operation_medication_invoice_id', $invoice->getKey())
            ->update(['status' => $status, 'updated_by' => $userName, 'updated_at' => now()]);
    }

    private static function parseDate(mixed $value): ?CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            return $value->copy()->startOfDay();
        }

        if (! filled($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    public static function statusLabel(?string $status): string
    {
        return match ($status) {
            OperationMedicationInvoice::STATUS_PENDING_PAYMENT => 'Pendiente por cobrar',
            OperationMedicationInvoice::STATUS_INVOICED => 'Facturada',
            OperationMedicationInvoice::STATUS_PAID => 'Cobrada',
            OperationMedicationInvoice::STATUS_ANNULLED => 'Anulada',
            default => filled($status) ? (string) $status : '—',
        };
    }

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            OperationMedicationInvoice::STATUS_PENDING_PAYMENT => 'warning',
            OperationMedicationInvoice::STATUS_INVOICED => 'info',
            OperationMedicationInvoice::STATUS_PAID => 'success',
            OperationMedicationInvoice::STATUS_ANNULLED => 'danger',
            default => 'gray',
        };
    }
}
