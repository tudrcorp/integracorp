<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\OperationMedicationInvoice;
use App\Models\User;
use App\Support\Filament\UserNavigationAccess;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Cambio de estado de varias facturas a pacientes a la vez (solo SUPERADMIN). No hay atajos: cada
 * factura pasa por el mismo proceso que la acción individual, así la cuenta por cobrar, el inventario,
 * la bitácora y la auditoría quedan igual que si se hiciera una por una.
 *
 *   PENDIENTE POR COBRAR → COBRADA   registerPayment (mismos datos de pago para todas)
 *   PENDIENTE POR COBRAR → ANULADA   annul (devuelve existencia y libera los medicamentos)
 *   COBRADA → PENDIENTE POR COBRAR   revertPayment (deshace un pago registrado por error)
 *
 * Una factura anulada no cambia de estado. Cada una va en su propia transacción: si una falla se
 * omite con el motivo y las demás siguen.
 */
final class MedicationInvoiceStatusChange
{
    public const MAX_SELECTED = 200;

    /**
     * Estados a los que se puede llevar una selección, con la etiqueta para el formulario.
     *
     * @return array<string, string>
     */
    public static function targetOptions(): array
    {
        return [
            OperationMedicationInvoice::STATUS_PAID => 'Cobrada (registrar el pago)',
            OperationMedicationInvoice::STATUS_ANNULLED => 'Anulada',
            OperationMedicationInvoice::STATUS_PENDING_PAYMENT => 'Pendiente por cobrar (deshacer el pago)',
        ];
    }

    public static function canChange(?User $user = null): bool
    {
        $user ??= Auth::user();

        return $user instanceof User && UserNavigationAccess::isSuperAdmin($user);
    }

    /**
     * Por qué esta factura no puede pasar al estado pedido, o null si puede.
     */
    public static function blocker(?string $current, string $target): ?string
    {
        if ($current === $target) {
            return 'ya está '.mb_strtolower(MedicationInvoiceLifecycle::statusLabel($current));
        }

        return match (true) {
            $current === OperationMedicationInvoice::STATUS_ANNULLED => 'está anulada; una factura anulada no cambia de estado',
            $current === OperationMedicationInvoice::STATUS_PAID && $target === OperationMedicationInvoice::STATUS_ANNULLED => 'está cobrada; primero deshaga el pago (pasarla a pendiente) y luego anúlela',
            $current === OperationMedicationInvoice::STATUS_PENDING_PAYMENT && in_array($target, [OperationMedicationInvoice::STATUS_PAID, OperationMedicationInvoice::STATUS_ANNULLED], true) => null,
            $current === OperationMedicationInvoice::STATUS_PAID && $target === OperationMedicationInvoice::STATUS_PENDING_PAYMENT => null,
            default => 'ese cambio de estado no está permitido',
        };
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $data  paid_at, payment_method, payment_reference, payment_notes (→ cobrada) o reason (→ anulada / deshacer pago)
     * @return array{changed: list<string>, skipped: list<array{number: string, reason: string}>}
     *
     * @throws MedicationInvoiceException si el usuario no es SUPERADMIN o el estado pedido no existe
     */
    public static function changeMany(array $ids, string $target, array $data, ?User $user = null): array
    {
        $user ??= Auth::user();

        if (! self::canChange($user)) {
            throw new MedicationInvoiceException('Solo el SUPERADMIN puede cambiar el estado de varias facturas a la vez.');
        }

        if (! array_key_exists($target, self::targetOptions())) {
            throw new MedicationInvoiceException('Elija el estado nuevo.');
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id): bool => $id > 0)));
        $changed = [];
        $skipped = [];

        $invoices = OperationMedicationInvoice::query()
            ->whereKey($ids)
            ->orderBy('id')
            ->get();

        foreach ($invoices as $invoice) {
            $number = $invoice->displayNumber();
            $blocker = self::blocker($invoice->status, $target);

            if ($blocker !== null) {
                $skipped[] = ['number' => $number, 'reason' => $blocker];

                continue;
            }

            try {
                match ($target) {
                    OperationMedicationInvoice::STATUS_PAID => MedicationInvoiceLifecycle::registerPayment($invoice, $data, $user),
                    OperationMedicationInvoice::STATUS_ANNULLED => MedicationInvoiceLifecycle::annul($invoice, (string) ($data['reason'] ?? ''), $user),
                    default => MedicationInvoiceLifecycle::revertPayment($invoice, (string) ($data['reason'] ?? ''), $user),
                };
                $changed[] = $number;
            } catch (MedicationInvoiceException $exception) {
                $skipped[] = ['number' => $number, 'reason' => $exception->getMessage()];
            } catch (Throwable $exception) {
                report($exception);
                $skipped[] = ['number' => $number, 'reason' => 'error inesperado; quedó como estaba'];
            }
        }

        return ['changed' => $changed, 'skipped' => $skipped];
    }
}
