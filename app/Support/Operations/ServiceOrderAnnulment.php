<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\OperationAccountsReceivable;
use App\Models\OperationCoordinationService;
use App\Models\OperationMedicalAppointment;
use App\Models\OperationServiceOrder;
use App\Models\User;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use App\Support\Filament\Operations\OperationsSupplierScope;
use App\Support\SecurityAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Anulación reversible de órdenes de servicio.
 *
 * Anular deja la orden en ANULADA, sus ítems clínicos en gestión en CANCELADA, sus cuentas
 * por cobrar en ANULADA y su cita (si la hay) cancelada. Antes de tocar nada guarda una foto
 * de esos estados en la propia orden (`annulment_snapshot`). El reverso restaura exactamente
 * esa foto y solo si nada cambió desde la anulación: si un ítem se volvió a gestionar o una
 * cuenta por cobrar se tocó, no revierte y dice por qué. La cotización no se toca en ninguno
 * de los dos sentidos. Cada paso queda en la traza de la orden, en la bitácora del caso (y de
 * la coordinación) y en la auditoría de seguridad.
 */
final class ServiceOrderAnnulment
{
    public const STATUS_ANNULLED = 'ANULADA';

    /** Estado de los ítems clínicos mientras la orden está anulada (el mismo de la cancelación). */
    public const ITEM_STATUS = 'CANCELADA';

    public const CONTEXT_ANNUL = 'ANNUL';

    public const CONTEXT_REVERSE = 'ANNUL_REVERSE';

    public const MIN_NOTE_LENGTH = 10;

    public const MAX_NOTE_LENGTH = 2000;

    /** Tope de órdenes por acción masiva: cada una corre en su propia transacción. */
    public const MAX_BULK = 200;

    /** @var list<string> */
    public const NOT_ANNULLABLE_STATUSES = ['FINALIZADO', 'CANCELADA', 'CANCELADO', self::STATUS_ANNULLED];

    public static function userCanAnnul(?User $user = null): bool
    {
        return self::internalUser($user) && BusinessFilamentActionAccess::userCan(BusinessFilamentActionPermissionRegistry::ANNUL_SERVICE_ORDERS);
    }

    public static function userCanReverse(?User $user = null): bool
    {
        return self::internalUser($user) && BusinessFilamentActionAccess::userCan(BusinessFilamentActionPermissionRegistry::REVERSE_SERVICE_ORDER_ANNULMENT);
    }

    public static function isAnnulled(OperationServiceOrder $order): bool
    {
        return self::status($order) === self::STATUS_ANNULLED;
    }

    /**
     * Por qué la orden no se puede anular, o null si se puede.
     */
    public static function annulBlockReason(OperationServiceOrder $order): ?string
    {
        $status = self::status($order);

        if ($status === '' || in_array($status, self::NOT_ANNULLABLE_STATUSES, true)) {
            return 'La orden '.ServiceOrderFlowTrace::orderLabel($order).' está '.($status !== '' ? $status : 'sin estado').': solo se anulan órdenes abiertas o caducadas.';
        }

        return OperationServiceOrderViewActions::documentBlockReason($order);
    }

    /**
     * Por qué la anulación no se puede revertir, o null si se puede.
     */
    public static function reverseBlockReason(OperationServiceOrder $order): ?string
    {
        if (! self::isAnnulled($order)) {
            return 'La orden '.ServiceOrderFlowTrace::orderLabel($order).' no está ANULADA.';
        }

        $snapshot = self::snapshotOf($order);

        if ($snapshot === null) {
            return 'La orden '.ServiceOrderFlowTrace::orderLabel($order).' no tiene la foto de la anulación: se anuló por otra vía y no se puede revertir aquí.';
        }

        return null;
    }

    /**
     * @return array{order: OperationServiceOrder, items: int, receivables: int, appointment: bool, in_case_log: bool}
     *
     * @throws ValidationException
     */
    public static function annul(OperationServiceOrder $order, string $note, User $actor): array
    {
        $note = self::cleanNote($note, 'note');
        $actorName = self::actorName($actor);

        $result = DB::transaction(function () use ($order, $note, $actorName): array {
            $locked = self::lock($order);
            $blockReason = self::annulBlockReason($locked);

            if ($blockReason !== null) {
                throw ValidationException::withMessages(['note' => $blockReason]);
            }

            $items = OperationServiceOrderCoordinationSync::clinicalItemsForOrder($locked);
            $receivables = OperationAccountsReceivable::query()
                ->where('operation_service_order_id', $locked->getKey())
                ->where('status', '!=', OperationAccountsReceivable::STATUS_ANNULLED)
                ->lockForUpdate()
                ->get(['id', 'status']);
            $appointment = OperationMedicalAppointment::query()
                ->where('operation_service_order_id', $locked->getKey())
                ->lockForUpdate()
                ->first();
            $appointment = $appointment instanceof OperationMedicalAppointment && ! ProviderPendingWork::isAppointmentCancelled($appointment)
                ? $appointment
                : null;

            $snapshot = [
                'order_status' => (string) $locked->status,
                'items' => array_map(static fn (Model $item): array => [
                    'model' => $item::class,
                    'id' => (int) $item->getKey(),
                    'status' => (string) $item->getAttribute('status'),
                ], $items),
                'receivables' => $receivables->map(static fn (OperationAccountsReceivable $receivable): array => [
                    'id' => (int) $receivable->getKey(),
                    'status' => (string) $receivable->status,
                ])->values()->all(),
                'appointment' => $appointment !== null ? ['id' => (int) $appointment->getKey(), 'status' => (string) $appointment->status] : null,
            ];

            ServiceOrderFlowTrace::withContext(
                ['action' => self::CONTEXT_ANNUL, 'reason' => $note],
                function () use ($locked, $snapshot, $note, $actorName): void {
                    $locked->update([
                        'status' => self::STATUS_ANNULLED,
                        'annulled_at' => now(),
                        'annulled_by' => $actorName,
                        'annulment_reason' => $note,
                        'annulment_snapshot' => $snapshot,
                        'updated_by' => $actorName,
                    ]);
                },
            );

            foreach ($items as $item) {
                $item->update(['status' => self::ITEM_STATUS]);
            }

            foreach ($receivables as $receivable) {
                $receivable->update(['status' => OperationAccountsReceivable::STATUS_ANNULLED, 'updated_by' => $actorName]);
            }

            $appointment?->forceFill([
                'status' => OperationMedicalAppointment::STATUS_CANCELLED,
                'last_change_reason' => 'Orden anulada: '.$note,
                'last_changed_at' => now(),
                'last_changed_by' => $actorName,
                'updated_by' => $actorName,
            ])->save();

            $inCaseLog = OperationServiceOrderViewActions::appendToCoordinationAndCase(
                $locked,
                self::logText('ORDEN DE SERVICIO ANULADA', $locked, $actorName, $note, array_filter([
                    count($items) > 0 ? count($items).' ítem(s) de la orden quedaron CANCELADOS.' : null,
                    $receivables->isNotEmpty() ? $receivables->count().' cuenta(s) por cobrar quedaron ANULADAS.' : null,
                    $appointment !== null ? 'La cita médica de la orden quedó CANCELADA.' : null,
                    'Se puede revertir con «Revertir anulación».',
                ])),
                $actorName,
            );

            self::refreshCoordination($locked);
            $order->setRawAttributes($locked->getAttributes(), true);

            return [
                'order' => $locked,
                'items' => count($items),
                'receivables' => $receivables->count(),
                'appointment' => $appointment !== null,
                'in_case_log' => $inCaseLog,
            ];
        });

        SecurityAudit::log('AUDIT_OPERATIONS_SERVICE_ORDER_ANNULLED', 'operations.operation-service-orders.annul', [
            'operation_service_order_id' => $result['order']->getKey(),
            'order_number' => $result['order']->order_number,
            'reason' => $note,
        ]);

        return $result;
    }

    /**
     * @return array{order: OperationServiceOrder, status: string, items: int, receivables: int, appointment: bool, in_case_log: bool, overdue: bool}
     *
     * @throws ValidationException
     */
    public static function reverse(OperationServiceOrder $order, string $note, User $actor): array
    {
        $note = self::cleanNote($note, 'reverse_note');
        $actorName = self::actorName($actor);

        $result = DB::transaction(function () use ($order, $note, $actorName): array {
            $locked = self::lock($order);
            $blockReason = self::reverseBlockReason($locked);

            if ($blockReason !== null) {
                throw ValidationException::withMessages(['reverse_note' => $blockReason]);
            }

            /** @var array{order_status: string, items: list<array{model: string, id: int, status: string}>, receivables: list<array{id: int, status: string}>, appointment: array{id: int, status: string}|null} $snapshot */
            $snapshot = self::snapshotOf($locked);
            $problems = [];

            $items = [];

            foreach ($snapshot['items'] as $entry) {
                $model = $entry['model'];
                $current = in_array($model, array_column(OperationServiceOrderCoordinationSync::CLINICAL_ITEM_SOURCES, 0), true)
                    ? $model::query()->lockForUpdate()->find($entry['id'])
                    : null;

                if (! $current instanceof Model || mb_strtoupper(trim((string) $current->getAttribute('status'))) !== self::ITEM_STATUS) {
                    $problems[] = 'un ítem de la orden ya no está CANCELADO (se volvió a gestionar o se eliminó)';

                    continue;
                }

                $items[] = [$current, $entry['status']];
            }

            $receivables = [];

            foreach ($snapshot['receivables'] as $entry) {
                $current = OperationAccountsReceivable::query()->lockForUpdate()->find($entry['id']);

                if (! $current instanceof OperationAccountsReceivable || $current->status !== OperationAccountsReceivable::STATUS_ANNULLED) {
                    $problems[] = 'una cuenta por cobrar de la orden cambió después de la anulación';

                    continue;
                }

                $receivables[] = [$current, $entry['status']];
            }

            $appointment = null;

            if (is_array($snapshot['appointment'] ?? null)) {
                $current = OperationMedicalAppointment::query()->lockForUpdate()->find($snapshot['appointment']['id']);

                if (! $current instanceof OperationMedicalAppointment || ! ProviderPendingWork::isAppointmentCancelled($current)) {
                    $problems[] = 'la cita médica de la orden cambió después de la anulación';
                } else {
                    $appointment = [$current, $snapshot['appointment']['status']];
                }
            }

            if ($problems !== []) {
                throw ValidationException::withMessages([
                    'reverse_note' => 'No se revirtió la anulación de '.ServiceOrderFlowTrace::orderLabel($locked).': '.implode('; ', array_unique($problems)).'. Revise la coordinación y gestione lo pendiente con una nueva orden.',
                ]);
            }

            $status = trim($snapshot['order_status']) !== '' ? $snapshot['order_status'] : 'EN GESTION';

            ServiceOrderFlowTrace::withContext(
                ['action' => self::CONTEXT_REVERSE, 'reason' => $note],
                function () use ($locked, $status, $actorName): void {
                    $locked->update([
                        'status' => $status,
                        'annulled_at' => null,
                        'annulled_by' => null,
                        'annulment_reason' => null,
                        'annulment_snapshot' => null,
                        'updated_by' => $actorName,
                    ]);
                },
            );

            foreach ($items as [$item, $previousStatus]) {
                $item->update(['status' => $previousStatus]);
            }

            foreach ($receivables as [$receivable, $previousStatus]) {
                $receivable->update(['status' => $previousStatus, 'updated_by' => $actorName]);
            }

            if ($appointment !== null) {
                [$appointmentModel, $previousStatus] = $appointment;
                $appointmentModel->forceFill([
                    'status' => $previousStatus,
                    'last_change_reason' => 'Anulación de la orden revertida: '.$note,
                    'last_changed_at' => now(),
                    'last_changed_by' => $actorName,
                    'updated_by' => $actorName,
                ])->save();
            }

            $overdue = OperationServiceOrderValidity::isExpired($locked);

            $inCaseLog = OperationServiceOrderViewActions::appendToCoordinationAndCase(
                $locked,
                self::logText('ANULACIÓN DE ORDEN DE SERVICIO REVERTIDA', $locked, $actorName, $note, array_filter([
                    'La orden volvió a '.$status.'.',
                    count($items) > 0 ? count($items).' ítem(s) volvieron a su estado anterior.' : null,
                    count($receivables) > 0 ? count($receivables).' cuenta(s) por cobrar volvieron a su estado anterior.' : null,
                    $appointment !== null ? 'La cita médica volvió a su estado anterior.' : null,
                    $overdue ? 'Su vigencia ya venció: caducará en el próximo barrido salvo que se extienda.' : null,
                ])),
                $actorName,
            );

            self::refreshCoordination($locked);
            $order->setRawAttributes($locked->getAttributes(), true);

            return [
                'order' => $locked,
                'status' => $status,
                'items' => count($items),
                'receivables' => count($receivables),
                'appointment' => $appointment !== null,
                'in_case_log' => $inCaseLog,
                'overdue' => $overdue,
            ];
        });

        SecurityAudit::log('AUDIT_OPERATIONS_SERVICE_ORDER_ANNULMENT_REVERSED', 'operations.operation-service-orders.annul-reverse', [
            'operation_service_order_id' => $result['order']->getKey(),
            'order_number' => $result['order']->order_number,
            'restored_status' => $result['status'],
            'reason' => $note,
        ]);

        return $result;
    }

    /**
     * @return array{order_status: string, items: list<array{model: string, id: int, status: string}>, receivables: list<array{id: int, status: string}>, appointment: array{id: int, status: string}|null}|null
     */
    public static function snapshotOf(OperationServiceOrder $order): ?array
    {
        $snapshot = $order->annulment_snapshot;

        if (is_string($snapshot)) {
            $snapshot = json_decode($snapshot, true);
        }

        if (! is_array($snapshot) || ! array_key_exists('order_status', $snapshot)) {
            return null;
        }

        return [
            'order_status' => (string) $snapshot['order_status'],
            'items' => array_values(array_filter((array) ($snapshot['items'] ?? []), 'is_array')),
            'receivables' => array_values(array_filter((array) ($snapshot['receivables'] ?? []), 'is_array')),
            'appointment' => is_array($snapshot['appointment'] ?? null) ? $snapshot['appointment'] : null,
        ];
    }

    private static function lock(OperationServiceOrder $order): OperationServiceOrder
    {
        $locked = OperationServiceOrder::query()->whereKey($order->getKey())->lockForUpdate()->first();

        if (! $locked instanceof OperationServiceOrder) {
            throw ValidationException::withMessages(['note' => 'La orden ya no existe.']);
        }

        return $locked;
    }

    /**
     * @throws ValidationException
     */
    private static function cleanNote(string $note, string $field): string
    {
        $note = trim((string) preg_replace('/[ \t]+/u', ' ', $note));

        if (mb_strlen($note) < self::MIN_NOTE_LENGTH) {
            throw ValidationException::withMessages([$field => 'Explique el motivo con al menos '.self::MIN_NOTE_LENGTH.' caracteres.']);
        }

        return mb_substr($note, 0, self::MAX_NOTE_LENGTH);
    }

    /**
     * @param  list<string>  $details
     */
    private static function logText(string $title, OperationServiceOrder $order, string $actorName, string $note, array $details): string
    {
        return $title
            ."\n".'Orden: '.ServiceOrderFlowTrace::orderLabel($order)
            ."\n".'Tipo: '.(filled($order->service_type) ? (string) $order->service_type : '—')
            ."\n".'Analista: '.$actorName.' · '.now()->format('d/m/Y h:i A')
            ."\n".'Motivo: '.$note
            .($details !== [] ? "\n".implode("\n", $details) : '');
    }

    private static function refreshCoordination(OperationServiceOrder $order): void
    {
        $coordination = OperationCoordinationService::query()->find($order->operation_coordination_service_id);

        if ($coordination instanceof OperationCoordinationService) {
            OperationServiceOrderCoordinationSync::refreshCoordinationStatus($coordination);
        }
    }

    private static function status(OperationServiceOrder $order): string
    {
        return mb_strtoupper(trim((string) ($order->status ?? '')));
    }

    private static function actorName(User $actor): string
    {
        return filled($actor->name) ? (string) $actor->name : 'Analista';
    }

    private static function internalUser(?User $user): bool
    {
        $user ??= Auth::user();

        return $user instanceof User && OperationsSupplierScope::authenticatedUserIsTdgAnalyst();
    }
}
