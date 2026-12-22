<?php

declare(strict_types=1);

namespace App\Support\AffiliationLog;

use App\Models\AffiliateCorporateIlsVoucher;
use App\Models\AffiliationCorporateDocument;
use App\Models\AffiliationCorporateObservation;
use App\Models\AffiliationCorporateRenovationHistory;
use App\Models\AffiliationDocument;
use App\Models\AffiliationLogEntry as Entry;
use App\Models\AffiliationObservation;
use App\Models\AffiliationRenovationHistory;
use App\Models\PaidMembership;
use App\Models\PaidMembershipCorporate;
use App\Models\StatusLogAffiliation;
use App\Models\StatusLogAffiliationCorporate;
use Illuminate\Database\Eloquent\Model;

/**
 * Convierte en eventos de bitácora lo que la auditoría general no cubre: pagos y sus
 * comprobantes, vouchers ILS corporativos, documentos, notas de estatus, observaciones y
 * renovaciones aceptadas. Lo usan el observador (en vivo) y la carga del historial.
 */
final class AffiliationLogDescriber
{
    /** @var list<class-string<Model>> */
    public const MODELS = [
        PaidMembership::class,
        PaidMembershipCorporate::class,
        StatusLogAffiliation::class,
        StatusLogAffiliationCorporate::class,
        AffiliationObservation::class,
        AffiliationCorporateObservation::class,
        AffiliateCorporateIlsVoucher::class,
        AffiliationDocument::class,
        AffiliationCorporateDocument::class,
        AffiliationRenovationHistory::class,
        AffiliationCorporateRenovationHistory::class,
    ];

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes  solo en «updated»
     * @return array{type: string, id: int, category: string, event: string, title: string, affiliate_id?: int|null, affiliate_name?: string|null, details?: array<string, mixed>, actor?: array{id?: int|null, name?: string|null}|null}|null
     */
    public static function describe(Model $model, string $event, array $changes = []): ?array
    {
        return match (true) {
            $model instanceof PaidMembership => self::payment(Entry::TYPE_INDIVIDUAL, (int) $model->affiliation_id, $model, $event, $changes),
            $model instanceof PaidMembershipCorporate => self::payment(Entry::TYPE_CORPORATE, (int) $model->affiliation_corporate_id, $model, $event, $changes),
            $model instanceof StatusLogAffiliation => self::statusNote(Entry::TYPE_INDIVIDUAL, (int) $model->affiliation_id, $model, $event),
            $model instanceof StatusLogAffiliationCorporate => self::statusNote(Entry::TYPE_CORPORATE, (int) $model->affiliation_corporate_id, $model, $event),
            $model instanceof AffiliationObservation => self::observation(Entry::TYPE_INDIVIDUAL, (int) $model->affiliation_id, $model, $event),
            $model instanceof AffiliationCorporateObservation => self::observation(Entry::TYPE_CORPORATE, (int) $model->affiliation_corporate_id, $model, $event),
            $model instanceof AffiliateCorporateIlsVoucher => self::ilsVoucher($model, $event, $changes),
            $model instanceof AffiliationDocument => self::document(Entry::TYPE_INDIVIDUAL, (int) $model->affiliation_id, $model, $event),
            $model instanceof AffiliationCorporateDocument => self::document(Entry::TYPE_CORPORATE, (int) $model->affiliation_corporate_id, $model, $event),
            $model instanceof AffiliationRenovationHistory => self::renovation(Entry::TYPE_INDIVIDUAL, (int) $model->affiliation_id, $model->affiliate_id !== null ? (int) $model->affiliate_id : null, $model, $event),
            $model instanceof AffiliationCorporateRenovationHistory => self::renovation(Entry::TYPE_CORPORATE, (int) $model->affiliation_corporate_id, $model->affiliate_corporate_id !== null ? (int) $model->affiliate_corporate_id : null, $model, $event),
            default => null,
        };
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @return array<string, mixed>|null
     */
    private static function payment(string $type, int $affiliationId, Model $payment, string $event, array $changes): ?array
    {
        $amount = AffiliationLogger::money($payment->total_amount ?? 0);
        $method = trim((string) ($payment->payment_method ?? ''));
        $reference = trim((string) ($payment->reference_payment_usd ?: $payment->reference_payment_ves ?: ''));
        $summary = 'US$ '.$amount.($method !== '' ? ' · '.$method : '').($reference !== '' ? ' · ref. '.$reference : '');
        $base = ['type' => $type, 'id' => $affiliationId, 'category' => 'pagos'];
        $details = ['changes' => AffiliationLogger::changeList($event === 'updated' ? $changes : self::snapshot($payment, [
            'total_amount', 'pay_amount_usd', 'pay_amount_ves', 'tasa_bcv', 'payment_method', 'payment_method_usd', 'payment_method_ves',
            'reference_payment_usd', 'reference_payment_ves', 'bank_usd', 'bank_ves', 'payment_date', 'payment_frequency', 'prox_payment_date', 'invoice_number', 'status',
        ]))];

        if ($event === 'created') {
            return $base + ['event' => 'payment.created', 'title' => 'Pago registrado: '.$summary.' ('.self::upper($payment->status).')', 'details' => $details];
        }

        if ($event === 'deleted') {
            return $base + ['event' => 'payment.deleted', 'title' => 'Pago eliminado: '.$summary, 'details' => $details];
        }

        if (filled($changes['annulled_at']['new'] ?? null)) {
            return $base + ['event' => 'payment.annulled', 'title' => 'Pago anulado: '.$summary.(filled($payment->annulment_reason) ? ' · motivo: '.$payment->annulment_reason : ''), 'details' => $details];
        }

        $receipt = array_intersect_key($changes, array_flip(['document_usd', 'document_ves', 'date_payment_voucher']));

        if ($receipt !== [] && (filled($changes['document_usd']['new'] ?? null) || filled($changes['document_ves']['new'] ?? null))) {
            $replaced = filled($changes['document_usd']['old'] ?? null) || filled($changes['document_ves']['old'] ?? null);

            return ['event' => 'payment.receipt', 'category' => 'vouchers', 'title' => ($replaced ? 'Comprobante de pago reemplazado' : 'Comprobante de pago cargado').' · pago de '.$summary, 'details' => $details] + $base;
        }

        if (isset($changes['status'])) {
            return $base + ['event' => 'payment.status', 'title' => 'Pago de '.$summary.': '.self::upper($changes['status']['old']).' → '.self::upper($changes['status']['new']), 'details' => $details];
        }

        $list = AffiliationLogger::changeList($changes);

        return $list === [] ? null : $base + ['event' => 'payment.updated', 'title' => 'Pago de '.$summary.': se actualizó '.AffiliationLogger::fieldNames($list), 'details' => $details];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function statusNote(string $type, int $affiliationId, Model $log, string $event): ?array
    {
        if ($event !== 'created') {
            return null;
        }

        $action = trim((string) ($log->action ?? ''));
        $note = trim((string) ($log->observation ?? $log->description ?? ''));

        return [
            'type' => $type,
            'id' => $affiliationId,
            'category' => str_contains(mb_strtolower($action), 'estatus') || str_contains(mb_strtolower($action), 'excluy') ? 'estatus' : 'observaciones',
            'event' => 'status_note.created',
            'title' => $action !== '' ? $action.($note !== '' ? ' — '.$note : '') : 'Nota: '.$note,
            'actor' => filled($log->updated_by) ? ['id' => null, 'name' => (string) $log->updated_by] : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function observation(string $type, int $affiliationId, Model $observation, string $event): ?array
    {
        if ($event === 'updated') {
            return null;
        }

        return [
            'type' => $type,
            'id' => $affiliationId,
            'category' => 'observaciones',
            'event' => 'observation.'.$event,
            'title' => ($event === 'deleted' ? 'Observación eliminada: ' : 'Observación: ').trim((string) $observation->description),
            'actor' => filled($observation->created_by) && ! is_numeric($observation->created_by) ? ['id' => null, 'name' => (string) $observation->created_by] : null,
        ];
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @return array<string, mixed>|null
     */
    private static function ilsVoucher(AffiliateCorporateIlsVoucher $voucher, string $event, array $changes): ?array
    {
        $affiliate = $voucher->affiliate_corporate_id !== null ? AffiliationLogger::affiliate(Entry::TYPE_CORPORATE, (int) $voucher->affiliate_corporate_id) : null;
        $affiliationId = (int) ($voucher->affiliation_corporate_id ?: ($affiliate['affiliation_id'] ?? 0));
        $name = $affiliate['name'] ?? null;
        $code = trim((string) $voucher->voucher_code);
        $range = filled($voucher->date_init) ? ' · del '.AffiliationLogger::text($voucher->date_init).' al '.AffiliationLogger::text($voucher->date_end) : '';

        if ($event === 'updated' && AffiliationLogger::changeList($changes) === []) {
            return null;
        }

        return [
            'type' => Entry::TYPE_CORPORATE,
            'id' => $affiliationId,
            'category' => 'vouchers',
            'event' => 'ils_voucher.'.$event,
            'title' => match ($event) {
                'created' => 'Voucher ILS cargado',
                'deleted' => 'Voucher ILS eliminado',
                default => 'Voucher ILS actualizado',
            }.($name !== null ? ' para '.$name : '').($code !== '' ? ' (código '.$code.')' : '').$range,
            'affiliate_id' => $voucher->affiliate_corporate_id !== null ? (int) $voucher->affiliate_corporate_id : null,
            'affiliate_name' => $name,
            'details' => $event === 'updated' ? ['changes' => AffiliationLogger::changeList($changes)] : [],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function document(string $type, int $affiliationId, Model $document, string $event): ?array
    {
        if ($event === 'updated') {
            return null;
        }

        $name = trim((string) ($document->original_name ?: basename((string) $document->file_path)));

        return [
            'type' => $type,
            'id' => $affiliationId,
            'category' => 'documentos',
            'event' => 'document.'.$event,
            'title' => ($event === 'deleted' ? 'Documento eliminado: ' : 'Documento cargado: ').$name,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function renovation(string $type, int $affiliationId, ?int $affiliateId, Model $history, string $event): ?array
    {
        if ($event !== 'created') {
            return null;
        }

        $affiliate = $affiliateId !== null ? AffiliationLogger::affiliate($type, $affiliateId) : null;
        $early = (bool) ($history->is_early_acceptance ?? false);

        return [
            'type' => $type,
            'id' => $affiliationId,
            'category' => 'renovacion',
            'event' => 'renovation.accepted',
            'title' => 'Renovación aceptada'.($affiliate !== null ? ' para '.$affiliate['name'] : '')
                .': vigencia '.(AffiliationLogger::text($history->previous_effective_date) ?? '—').' → '.(AffiliationLogger::text($history->new_effective_date) ?? '—')
                .(filled($history->fee) ? ' · tarifa US$ '.AffiliationLogger::money($history->fee) : '')
                .($early ? ' · anticipada' : ''),
            'affiliate_id' => $affiliateId,
            'affiliate_name' => $affiliate['name'] ?? null,
            'actor' => filled($history->accepted_by) ? ['id' => $history->accepted_by_user_id !== null ? (int) $history->accepted_by_user_id : null, 'name' => (string) $history->accepted_by] : null,
        ];
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, array{old: null, new: mixed}>
     */
    private static function snapshot(Model $model, array $fields): array
    {
        $out = [];

        foreach ($fields as $field) {
            $value = $model->getRawOriginal($field) ?? $model->getAttribute($field);

            if ($value !== null && $value !== '') {
                $out[$field] = ['old' => null, 'new' => $value];
            }
        }

        return $out;
    }

    private static function upper(mixed $value): string
    {
        return mb_strtoupper(AffiliationLogger::text($value) ?? '(vacío)');
    }
}
