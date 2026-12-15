<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\OperationAccountsReceivable;
use App\Models\OperationMedicationInvoice;
use App\Models\OperationMedicationInvoiceEvent;
use App\Models\User;
use App\Support\BcvOfficialRate;
use App\Support\BcvRateHistory;
use App\Support\SecurityAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cambiar la fecha de emisión de facturas a pacientes, una o varias a la vez.
 *
 * - Solo facturas PENDIENTE POR COBRAR con N.º de siniestro; las demás se omiten con el motivo.
 * - La fecha nueva no puede ser futura ni anterior al servicio que originó la factura.
 * - Se conserva la hora de emisión (si con la fecha de hoy quedara en el futuro, se usa la hora actual).
 * - Los bolívares se recalculan con la tasa BCV de la fecha elegida (la publicada ese día o, si fue
 *   fin de semana o feriado, la última anterior), en la factura y en su cuenta por cobrar. Los US$ no cambian.
 * - Cada factura se cambia en su propia transacción con la fila bloqueada y deja su evento en la
 *   bitácora (antes → después y motivo); el lote queda en la auditoría de seguridad.
 */
final class MedicationInvoiceIssueDateChange
{
    public const AUDIT_ISSUE_DATE_CHANGED = 'AUDIT_OPERATIONS_MEDICATION_INVOICE_ISSUE_DATE_CHANGED';

    public const REASON_MIN = 5;

    public const REASON_MAX = 500;

    public static function isChangeable(OperationMedicationInvoice $invoice): bool
    {
        return $invoice->status === OperationMedicationInvoice::STATUS_PENDING_PAYMENT && filled($invoice->claim_number);
    }

    /**
     * Tasa BCV de la fecha (Bs. por US$). Para hoy, si el histórico aún no la tiene, la oficial del día.
     *
     * @return array{rate: float, published: string}|null
     */
    public static function rateFor(string $date): ?array
    {
        $found = BcvRateHistory::forDate($date);

        if ($found !== null && (float) $found['rate'] > 0) {
            return ['rate' => round((float) $found['rate'], 4), 'published' => $found['published']];
        }

        if ($date === now()->toDateString() && ($today = BcvOfficialRate::resolve()) !== null && $today > 0) {
            return ['rate' => round($today, 4), 'published' => $date];
        }

        return null;
    }

    /**
     * @param  list<int>  $ids
     * @return array{changed: list<array{number: string, before: string, after: string, total_ves_before: string, total_ves_after: string}>, skipped: list<array{number: string, reason: string}>, rate: float, published: string}
     *
     * @throws MedicationInvoiceException si la fecha, el motivo o la tasa no sirven (no se cambia nada)
     */
    public static function changeMany(array $ids, mixed $date, mixed $reason, ?User $user = null): array
    {
        $user ??= Auth::user();
        $userName = filled($user?->name) ? (string) $user->name : 'SISTEMA';
        $reason = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $reason) ?? ''), 0, self::REASON_MAX);
        $newDate = self::parseDate($date);

        if (mb_strlen($reason) < self::REASON_MIN) {
            throw new MedicationInvoiceException('Indique el motivo del cambio (mínimo '.self::REASON_MIN.' caracteres).');
        }

        if ($newDate === null) {
            throw new MedicationInvoiceException('Indique una fecha de emisión válida.');
        }

        if ($newDate->greaterThan(CarbonImmutable::today())) {
            throw new MedicationInvoiceException('La fecha de emisión no puede ser futura.');
        }

        $rate = self::rateFor($newDate->toDateString());

        if ($rate === null) {
            throw new MedicationInvoiceException('No hay tasa BCV registrada para el '.$newDate->format('d/m/Y').'. No se cambió ninguna factura.');
        }

        $invoices = OperationMedicationInvoice::query()
            ->with(['operationCoordinationService:id,created_at', 'telemedicineCase:id,created_at'])
            ->whereKey($ids)
            ->orderBy('id')
            ->get();

        $changed = [];
        $skipped = [];

        foreach ($invoices as $invoice) {
            $number = $invoice->displayNumber();

            try {
                $changed[] = self::changeOne($invoice, $newDate, $rate, $reason, $user, $userName);
            } catch (MedicationInvoiceException $exception) {
                $skipped[] = ['number' => $number, 'reason' => $exception->getMessage()];
            } catch (Throwable $exception) {
                report($exception);
                $skipped[] = ['number' => $number, 'reason' => 'Error inesperado; no se cambió.'];
            }
        }

        if ($changed !== []) {
            SecurityAudit::log(self::AUDIT_ISSUE_DATE_CHANGED, MedicationInvoiceIssuer::AUDIT_ROUTE, [
                'new_issue_date' => $newDate->toDateString(),
                'bcv_rate' => $rate['rate'],
                'bcv_rate_published' => $rate['published'],
                'reason' => $reason,
                'invoices' => array_column($changed, 'number'),
                'skipped' => count($skipped),
            ], $user);
        }

        return ['changed' => $changed, 'skipped' => $skipped, 'rate' => $rate['rate'], 'published' => $rate['published']];
    }

    /**
     * @param  array{rate: float, published: string}  $rate
     * @return array{number: string, before: string, after: string, total_ves_before: string, total_ves_after: string}
     *
     * @throws MedicationInvoiceException
     */
    private static function changeOne(OperationMedicationInvoice $invoice, CarbonImmutable $newDate, array $rate, string $reason, ?User $user, string $userName): array
    {
        $serviceDate = $invoice->operationCoordinationService?->created_at ?? $invoice->telemedicineCase?->created_at;

        if ($serviceDate !== null && $newDate->lt(CarbonImmutable::parse($serviceDate)->startOfDay())) {
            throw new MedicationInvoiceException('la fecha es anterior al servicio ('.Carbon::parse($serviceDate)->format('d/m/Y').').');
        }

        return DB::transaction(function () use ($invoice, $newDate, $rate, $reason, $user, $userName): array {
            $locked = OperationMedicationInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->first();

            if (! $locked instanceof OperationMedicationInvoice) {
                throw new MedicationInvoiceException('la factura ya no existe.');
            }

            if ($locked->status !== OperationMedicationInvoice::STATUS_PENDING_PAYMENT) {
                throw new MedicationInvoiceException('no está pendiente por cobrar.');
            }

            if (blank($locked->claim_number)) {
                throw new MedicationInvoiceException('no tiene N.º de siniestro.');
            }

            $before = $locked->issued_at ?? $locked->created_at ?? now();
            $after = Carbon::parse($newDate->toDateString().' '.$before->format('H:i:s'), $before->getTimezone());

            if ($after->isFuture()) {
                $after = now();
            }

            if ($before->toDateString() === $after->toDateString() && round((float) $locked->bcv_rate, 4) === $rate['rate']) {
                throw new MedicationInvoiceException('ya tiene esa fecha de emisión y esa tasa.');
            }

            $totalUsd = (float) $locked->total_usd;
            $totalVesAfter = round($totalUsd * $rate['rate'], 2);
            $snapshot = [
                'issued_at' => $before->toIso8601String(),
                'bcv_rate' => (string) $locked->bcv_rate,
                'total_ves' => (string) $locked->total_ves,
            ];

            $locked->forceFill([
                'issued_at' => $after,
                'bcv_rate' => $rate['rate'],
                'total_ves' => $totalVesAfter,
            ])->save();

            OperationAccountsReceivable::query()
                ->where('operation_medication_invoice_id', $locked->getKey())
                ->where('status', OperationAccountsReceivable::STATUS_PENDING_PAYMENT)
                ->update([
                    'bcv_rate' => $rate['rate'],
                    'quote_amount_ves' => $totalVesAfter,
                    'updated_by' => mb_substr($userName, 0, 255),
                    'updated_at' => now(),
                ]);

            $money = fn (float $value): string => number_format($value, 2, ',', '.');

            OperationMedicationInvoiceEvent::query()->create([
                'operation_medication_invoice_id' => $locked->getKey(),
                'event' => OperationMedicationInvoiceEvent::EVENT_ISSUE_DATE_CHANGED,
                'description' => 'Fecha de emisión cambiada por '.$userName.': '.$before->format('d/m/Y').' → '.$after->format('d/m/Y').'. '
                    .'Bs. recalculados con la tasa BCV del '.CarbonImmutable::parse($rate['published'])->format('d/m/Y').' ('.$money($rate['rate']).'): '
                    .'Bs. '.$money((float) $snapshot['total_ves']).' → Bs. '.$money($totalVesAfter).' (US$ '.$money($totalUsd).' sin cambio). '
                    .'Motivo: '.$reason.'.',
                'payload' => [
                    'before' => $snapshot,
                    'after' => ['issued_at' => $after->toIso8601String(), 'bcv_rate' => (string) $rate['rate'], 'total_ves' => (string) $totalVesAfter],
                    'bcv_rate_published' => $rate['published'],
                    'reason' => $reason,
                ],
                'user_id' => $user?->getKey(),
                'user_name' => $userName,
            ]);

            return [
                'number' => $locked->displayNumber(),
                'before' => $before->format('d/m/Y'),
                'after' => $after->format('d/m/Y'),
                'total_ves_before' => $money((float) $snapshot['total_ves']),
                'total_ves_after' => $money($totalVesAfter),
            ];
        });
    }

    private static function parseDate(mixed $date): ?CarbonImmutable
    {
        if (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}/', $date) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', substr($date, 0, 10))->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }
}
