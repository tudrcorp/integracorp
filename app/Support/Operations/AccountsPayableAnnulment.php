<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Enums\StatusCuentaPorPagar;
use App\Models\FiscalBookEntry;
use App\Models\OperationAccountsPayable;
use App\Models\OperationAccountsPayableAnnulment;
use App\Models\OperationCashPayment;
use App\Models\User;
use App\Support\SecurityAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Anular una cuenta por pagar (y revertir esa anulación). Operaciones → Cuentas por pagar.
 *
 * - Anular: la factura pasa a «ANULADA» sin borrarse. Deja de contar como pendiente, como factura
 *   de su orden de servicio (la orden puede recibir otra) y en la carga al libro de compras.
 *   No se anula una factura PAGADA, con pago de contado registrado o ya cargada al libro de compras.
 * - Revertir: vuelve al estatus que tenía, salvo que su orden ya tenga otra factura vigente.
 *
 * Permiso «Anular cuentas por pagar», nota obligatoria, fila bloqueada, historial en
 * `operation_accounts_payable_annulments`, auditoría de cambios y de seguridad. Los mensajes de las
 * excepciones se muestran tal cual al usuario.
 */
final class AccountsPayableAnnulment
{
    public const REASON_MIN_LENGTH = 15;

    public static function annulBlocker(OperationAccountsPayable $payable): ?string
    {
        $status = StatusCuentaPorPagar::fromStored($payable->getRawOriginal('payment_status'));

        return match (true) {
            $status === StatusCuentaPorPagar::Anulada => 'La cuenta por pagar ya está anulada.',
            $status === StatusCuentaPorPagar::Pagada => 'La factura está PAGADA: el dinero ya salió y no se puede anular.',
            self::hasCashPayment($payable) => 'Tiene un pago de contado registrado. Reviértalo primero desde la orden de servicio.',
            self::inPurchasesBook($payable) => 'Ya está cargada en el libro de compras. Administración debe sacarla del libro antes de anularla.',
            default => null,
        };
    }

    public static function revertBlocker(OperationAccountsPayable $payable): ?string
    {
        if (! $payable->isAnnulled()) {
            return 'La cuenta por pagar no está anulada.';
        }

        if ($payable->operation_service_order_id !== null) {
            $current = OperationAccountsPayable::currentForOrder((int) $payable->operation_service_order_id);

            if ($current !== null && (int) $current->getKey() !== (int) $payable->getKey()) {
                return 'Su orden de servicio ya tiene otra factura vigente ('.$current->invoiceDocumentLabel().'). Anule esa primero si esta es la correcta.';
            }
        }

        return null;
    }

    public static function annul(OperationAccountsPayable $payable, User $user, string $reason): OperationAccountsPayable
    {
        $reason = self::validReason($reason);

        $annulled = DB::transaction(static function () use ($payable, $user, $reason): OperationAccountsPayable {
            $locked = OperationAccountsPayable::query()->lockForUpdate()->findOrFail($payable->getKey());

            if (($blocker = self::annulBlocker($locked)) !== null) {
                throw new RuntimeException($blocker);
            }

            $before = (string) ($locked->getRawOriginal('payment_status') ?? StatusCuentaPorPagar::default()->value);

            $locked->forceFill([
                'payment_status' => StatusCuentaPorPagar::Anulada->value,
                'annulled_at' => now(),
                'annulled_by_id' => $user->getKey(),
                'annulled_by_name' => mb_substr((string) $user->name, 0, 255),
                'annulment_reason' => $reason,
                'status_before_annulment' => mb_substr($before, 0, 30),
                'updated_by' => mb_substr((string) $user->name, 0, 255),
            ])->save();

            self::log($locked, OperationAccountsPayableAnnulment::ACTION_ANNUL, $before, StatusCuentaPorPagar::Anulada->value, $reason, $user);

            return $locked;
        });

        self::audit('AUDIT_ACCOUNTS_PAYABLE_ANNULLED', $annulled, $reason, $user);

        return $annulled;
    }

    public static function revert(OperationAccountsPayable $payable, User $user, string $reason): OperationAccountsPayable
    {
        $reason = self::validReason($reason);

        $reverted = DB::transaction(static function () use ($payable, $user, $reason): OperationAccountsPayable {
            $locked = OperationAccountsPayable::query()->lockForUpdate()->findOrFail($payable->getKey());

            if ($locked->operation_service_order_id !== null) {
                OperationAccountsPayable::query()->where('operation_service_order_id', $locked->operation_service_order_id)->lockForUpdate()->get(['id']);
            }

            if (($blocker = self::revertBlocker($locked)) !== null) {
                throw new RuntimeException($blocker);
            }

            $restore = StatusCuentaPorPagar::fromStored($locked->status_before_annulment);
            if ($restore === null || $restore === StatusCuentaPorPagar::Anulada) {
                $restore = StatusCuentaPorPagar::default();
            }

            $locked->forceFill([
                'payment_status' => $restore->value,
                'annulled_at' => null,
                'annulled_by_id' => null,
                'annulled_by_name' => null,
                'annulment_reason' => null,
                'status_before_annulment' => null,
                'updated_by' => mb_substr((string) $user->name, 0, 255),
            ])->save();

            self::log($locked, OperationAccountsPayableAnnulment::ACTION_REVERT, StatusCuentaPorPagar::Anulada->value, $restore->value, $reason, $user);

            return $locked;
        });

        self::audit('AUDIT_ACCOUNTS_PAYABLE_ANNULMENT_REVERTED', $reverted, $reason, $user);

        return $reverted;
    }

    public static function validReason(string $reason): string
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < self::REASON_MIN_LENGTH) {
            throw new RuntimeException('Escriba la nota (mínimo '.self::REASON_MIN_LENGTH.' caracteres).');
        }

        return mb_substr($reason, 0, 1000);
    }

    private static function hasCashPayment(OperationAccountsPayable $payable): bool
    {
        return OperationCashPayment::query()
            ->where('operation_accounts_payable_id', $payable->getKey())
            ->where('status', OperationCashPayment::STATUS_REGISTERED)
            ->exists();
    }

    private static function inPurchasesBook(OperationAccountsPayable $payable): bool
    {
        return FiscalBookEntry::query()
            ->where('source', FiscalBookEntry::SOURCE_PAYABLE)
            ->where('source_id', $payable->getKey())
            ->exists();
    }

    private static function log(OperationAccountsPayable $payable, string $action, string $before, string $after, string $reason, User $user): void
    {
        OperationAccountsPayableAnnulment::query()->create([
            'operation_accounts_payable_id' => $payable->getKey(),
            'action' => $action,
            'status_before' => mb_substr($before, 0, 30),
            'status_after' => mb_substr($after, 0, 30),
            'reason' => $reason,
            'user_id' => $user->getKey(),
            'user_name' => mb_substr((string) $user->name, 0, 255),
            'ip' => request()?->ip(),
        ]);
    }

    private static function audit(string $event, OperationAccountsPayable $payable, string $reason, User $user): void
    {
        SecurityAudit::log($event, 'operations.accounts-payable.annulment', [
            'accounts_payable_id' => $payable->getKey(),
            'service_order_id' => $payable->operation_service_order_id,
            'invoice' => $payable->invoiceDocumentLabel(),
            'supplier' => $payable->supplier_name,
            'amount' => (string) $payable->invoice_amount,
            'currency' => $payable->invoice_currency,
            'status' => $payable->getRawOriginal('payment_status'),
            'reason' => Str::limit($reason, 1000, ''),
        ], $user);
    }
}
