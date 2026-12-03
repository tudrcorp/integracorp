<?php

declare(strict_types=1);

namespace App\Support\Affiliations\Reactivation;

use App\Models\Affiliate;
use App\Models\AffiliateCorporate;
use App\Models\Affiliation;
use App\Models\AffiliationCorporate;
use App\Models\AffiliateStatusMovement;
use App\Models\User;
use App\Support\AffiliationCorporates\ActivePopulationTotals;
use App\Support\AffiliationCorporates\CorporatePlanRowSync;
use App\Support\AffiliationCorporates\Population\PopulationUpdateApplier;
use App\Support\Affiliations\ActiveBilling\ActivePopulationBilling;
use App\Support\Affiliations\PersonIdentity\DuplicatePersonIdentityException;
use App\Support\Affiliations\PersonIdentity\PersonIdentityGuard;
use App\Support\Affiliations\PersonIdentity\PersonIdentityRecord;
use App\Support\Collections\CollectionDueDate;
use App\Support\Collections\DroppedAffiliationCollections;
use App\Support\SecurityAudit;
use App\Support\Telemedicine\TelemedicinePatientPlanBridge;
use App\Support\Upgrades\UpgradeFirstPaymentBilling;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Reactivación de afiliaciones excluidas y de sus afiliados (individuales y corporativas).
 *
 * Es la operación inversa de «Excluir afiliación»: retoma el MISMO contrato, como si no se
 * hubiera excluido.
 *
 * - Los afiliados elegidos vuelven a ACTIVO uno por uno (queda su «alta» en la bitácora de
 *   movimientos y sus pacientes de telemedicina vuelven a quedar vigentes).
 * - Si la afiliación estaba dada de baja, vuelve a ACTIVA con su fecha de activación original.
 *   El observador de cobranza restituye las cuotas que anuló la baja y que nadie tocó después.
 * - Población, tarifa anual, cuota y avisos POR PAGAR del año se recalculan con los afiliados
 *   activos ({@see ActivePopulationBilling::sync()}, el mismo cálculo de Administración); en
 *   corporativas también las filas de plan. Lo pagado no se toca.
 *
 * No se reactiva si la persona ya está activa en otra afiliación, si un afiliado no tiene tarifa,
 * o si la afiliación cumplió aniversario mientras estuvo excluida (eso es una renovación).
 * Todo o nada, con la afiliación bloqueada. Los mensajes se muestran tal cual al usuario.
 */
final class AffiliationReactivation
{
    public const REASON_MIN_LENGTH = 15;

    /** Estatus de afiliado que se pueden reactivar. */
    public const REACTIVABLE_STATUSES = ['EXCLUIDO', 'EXCLUIDA', 'INACTIVO', 'INACTIVA'];

    public const ACTIVE_AFFILIATE_STATUS = 'ACTIVO';

    public const ACTIVE_AFFILIATION_STATUS = 'ACTIVA';

    public static function isCorporate(Model $owner): bool
    {
        return $owner instanceof AffiliationCorporate;
    }

    public static function assertSupported(Model $owner): void
    {
        if (! $owner instanceof Affiliation && ! $owner instanceof AffiliationCorporate) {
            throw new RuntimeException('Solo se reactivan afiliaciones individuales o corporativas.');
        }
    }

    public static function isDropped(Model $owner): bool
    {
        return DroppedAffiliationCollections::isDroppedStatus($owner->getAttribute('status'));
    }

    /**
     * @return Builder<Affiliate>|Builder<AffiliateCorporate>
     */
    public static function affiliatesQuery(Model $owner): Builder
    {
        self::assertSupported($owner);

        return self::isCorporate($owner)
            ? AffiliateCorporate::query()->where('affiliation_corporate_id', $owner->getKey())
            : Affiliate::query()->where('affiliation_id', $owner->getKey());
    }

    /**
     * Afiliados que se pueden reactivar.
     *
     * @return EloquentCollection<int, Affiliate|AffiliateCorporate>
     */
    public static function candidates(Model $owner): EloquentCollection
    {
        return self::affiliatesQuery($owner)
            ->whereRaw('UPPER(TRIM(status)) in ('.implode(', ', array_fill(0, count(self::REACTIVABLE_STATUSES), '?')).')', self::REACTIVABLE_STATUSES)
            ->orderBy('id')
            ->get();
    }

    public static function hasCandidates(Model $owner): bool
    {
        return ! $owner->trashed() && self::candidates($owner)->isNotEmpty();
    }

    public static function personName(Model $affiliate): string
    {
        return $affiliate instanceof AffiliateCorporate
            ? trim((string) $affiliate->first_name.' '.(string) $affiliate->last_name)
            : trim((string) $affiliate->full_name);
    }

    /**
     * Qué pasará si se reactivan estos afiliados. No escribe.
     *
     * @param  list<int>  $affiliateIds
     * @return array{
     *     blockers: list<string>,
     *     warnings: list<string>,
     *     owner_dropped: bool,
     *     activated_at: ?string,
     *     affiliates: list<array{id: int, name: string, document: string, status: string, fee: float, patients: int}>,
     *     before: array{persons: int, fee_anual: float, total_amount: float},
     *     after: array{persons: int, fee_anual: float, total_amount: float},
     *     restore: list<array{id: int, invoice: string, due: ?string, amount: float}>,
     *     not_restored: list<array{id: int, invoice: string, due: ?string, reason: string}>,
     *     selection_hash: string
     * }
     */
    public static function preview(Model $owner, array $affiliateIds): array
    {
        self::assertSupported($owner);

        $ids = self::normalizeIds($affiliateIds);
        $blockers = [];
        $warnings = [];
        $dropped = self::isDropped($owner);

        if ($owner->trashed()) {
            $blockers[] = 'La afiliación está eliminada. Restáurela antes de reactivarla.';
        }

        $candidates = self::candidates($owner)->keyBy('id');
        $selected = $candidates->only($ids)->values();

        if ($ids === []) {
            $blockers[] = 'Elija al menos un afiliado para reactivar.';
        } elseif ($selected->count() !== count($ids)) {
            $blockers[] = 'Algún afiliado elegido ya no está excluido. Cierre y vuelva a abrir la reactivación.';
        }

        $rows = [];

        foreach ($selected as $affiliate) {
            $name = self::personName($affiliate);
            $fee = round((float) $affiliate->fee, 2);

            if ($fee <= 0) {
                $blockers[] = '«'.$name.'» no tiene tarifa anual: corríjala antes de reactivar (si no, la afiliación quedaría cobrando de menos).';
            }

            if ((int) ($affiliate->plan_id ?? 0) < 1) {
                $blockers[] = '«'.$name.'» no tiene plan asignado.';
            }

            if (($duplicate = self::duplicateMessage($affiliate)) !== null) {
                $blockers[] = $duplicate;
            }

            $rows[] = [
                'id' => (int) $affiliate->getKey(),
                'name' => $name,
                'document' => (string) $affiliate->nro_identificacion,
                'status' => Str::upper(trim((string) $affiliate->status)),
                'fee' => $fee,
                'patients' => TelemedicinePatientPlanBridge::linkedPatientsFor($affiliate)->count(),
            ];
        }

        if ($dropped && ($renewal = self::renewalBlocker($owner)) !== null) {
            $blockers[] = $renewal;
        }

        $billingPlan = ActivePopulationBilling::plan($owner);
        if ($billingPlan['blocker'] !== null) {
            $blockers[] = 'Cobranza: '.$billingPlan['blocker'];
        }

        $live = ActivePopulationBilling::live($owner);
        $annualAfter = round($live['fee_anual'] + array_sum(array_column($rows, 'fee')), 2);
        $after = [
            'persons' => $live['persons'] + count($rows),
            'fee_anual' => $annualAfter,
            'total_amount' => round($owner instanceof AffiliationCorporate
                ? UpgradeFirstPaymentBilling::corporateRegular($owner, $annualAfter)
                : UpgradeFirstPaymentBilling::individualRegular($owner, $annualAfter), 2),
        ];

        $restore = [];
        $notRestored = [];

        if ($dropped) {
            foreach (DroppedAffiliationCollections::restorePreview((string) $owner->getAttribute('code')) as $item) {
                $collection = $item['collection'];
                $row = [
                    'id' => (int) $collection->getKey(),
                    'invoice' => (string) ($collection->collection_invoice_number ?: '#'.$collection->getKey()),
                    'due' => CollectionDueDate::of($collection)?->format('d/m/Y'),
                ];

                $item['blocker'] === null
                    ? $restore[] = $row + ['amount' => round((float) $collection->total_amount, 2)]
                    : $notRestored[] = $row + ['reason' => $item['blocker']];
            }

            if ($notRestored !== []) {
                $warnings[] = count($notRestored).' cuota(s) anulada(s) por la baja no vuelven solas porque Administración las ajustó después. Revíselas en «Cuotas de afiliaciones dadas de baja».';
            }
        }

        if (($pending = count($billingPlan['skipped'])) > 0) {
            $warnings[] = implode(' ', $billingPlan['skipped']);
        }

        return [
            'blockers' => array_values(array_unique($blockers)),
            'warnings' => $warnings,
            'owner_dropped' => $dropped,
            'activated_at' => $dropped ? self::activationDateToRestore($owner) : null,
            'affiliates' => $rows,
            'before' => ActivePopulationBilling::stored($owner),
            'after' => $after,
            'restore' => $restore,
            'not_restored' => $notRestored,
            'selection_hash' => self::selectionHash($owner, $ids),
        ];
    }

    /**
     * Reactiva. Debe llamarse solo después de validar la clave OTP.
     *
     * @param  list<int>  $affiliateIds
     * @return array{affiliates: int, owner_reactivated: bool, before: array<string, mixed>, after: array<string, mixed>, restored: int, collections: int}
     */
    public static function reactivate(Model $owner, array $affiliateIds, User $user, string $reason): array
    {
        self::assertSupported($owner);

        $reason = self::validReason($reason);
        $ids = self::normalizeIds($affiliateIds);
        $lock = Cache::lock(self::lockKey($owner), 120);

        if (! $lock->get()) {
            throw new RuntimeException('Hay otra operación en curso en esta afiliación (reactivación, recálculo o carga de población). Intente en unos minutos.');
        }

        try {
            $result = DB::transaction(static function () use ($owner, $ids, $user, $reason): array {
                /** @var Affiliation|AffiliationCorporate $locked */
                $locked = $owner->newQuery()->withTrashed()->lockForUpdate()->findOrFail($owner->getKey());
                self::affiliatesQuery($locked)->lockForUpdate()->get(['id']);

                $preview = self::preview($locked, $ids);
                if ($preview['blockers'] !== []) {
                    throw new RuntimeException(implode(' ', $preview['blockers']));
                }

                $before = ActivePopulationBilling::stored($locked);
                $reactivated = [];

                foreach (self::affiliatesQuery($locked)->whereKey($ids)->get() as $affiliate) {
                    $from = (string) $affiliate->status;
                    $affiliate->forceFill(['status' => self::ACTIVE_AFFILIATE_STATUS])->save();

                    $patients = TelemedicinePatientPlanBridge::linkedPatientsFor($affiliate)->all();
                    $synced = PopulationUpdateApplier::syncPatients($patients, self::ACTIVE_AFFILIATE_STATUS, null);

                    $affiliate instanceof AffiliateCorporate
                        ? TelemedicinePatientPlanBridge::syncFromAffiliateCorporate($affiliate)
                        : TelemedicinePatientPlanBridge::syncFromAffiliate($affiliate);

                    $reactivated[] = ['id' => (int) $affiliate->getKey(), 'name' => self::personName($affiliate), 'from' => $from, 'patients' => count($synced)];
                }

                $ownerReactivated = false;
                $restoredBefore = self::restoredCount($locked);

                if ($preview['owner_dropped']) {
                    $locked->forceFill(array_filter([
                        'status' => self::ACTIVE_AFFILIATION_STATUS,
                        'activated_at' => $preview['activated_at'],
                    ], static fn (mixed $value): bool => $value !== null))->save();
                    $ownerReactivated = true;
                }

                $applied = ActivePopulationBilling::sync($locked, $user, 'Reactivación: '.$reason);

                $planRows = null;
                if ($locked instanceof AffiliationCorporate && ActivePopulationTotals::preview($locked)['rows_updatable']) {
                    $planRows = CorporatePlanRowSync::sync($locked, [], (string) ($user->email ?? $user->getKey()), true);
                }

                /** Las columnas del historial son de 255: el detalle completo queda en la auditoría de seguridad. */
                $names = array_column($reactivated, 'name');
                $who = count($names) <= 3 ? implode(', ', $names) : implode(', ', array_slice($names, 0, 3)).' y '.(count($names) - 3).' más';
                $logAction = $ownerReactivated
                    ? 'REACTIVÓ AFILIACIÓN ('.count($reactivated).' afiliado(s))'
                    : 'REACTIVÓ AFILIADO(S): '.$who;
                $logData = [
                    'action' => mb_substr($logAction, 0, 255),
                    'observation' => mb_substr($reason, 0, 255),
                    'updated_by' => mb_substr((string) $user->name, 0, 255),
                ];

                $locked instanceof AffiliationCorporate
                    ? $locked->status_log_corporate_affiliations()->create($logData + ['affiliation_corporate_id' => $locked->getKey()])
                    : $locked->status_log_affiliations()->create($logData + ['affiliation_id' => $locked->getKey()]);

                return [
                    'affiliates' => $reactivated,
                    'owner_reactivated' => $ownerReactivated,
                    'activated_at' => $preview['activated_at'],
                    'before' => $before,
                    'after' => ActivePopulationBilling::stored($locked->refresh()),
                    'restored' => max(0, self::restoredCount($locked) - $restoredBefore),
                    'collections' => count($applied['collections']),
                    'plan_rows' => $planRows,
                ];
            });
        } finally {
            $lock->release();
        }

        SecurityAudit::log(self::isCorporate($owner) ? 'AUDIT_CORPORATE_AFFILIATION_REACTIVATED' : 'AUDIT_AFFILIATION_REACTIVATED', 'business.affiliations.reactivate', [
            'type' => self::isCorporate($owner) ? 'corporativa' : 'individual',
            'affiliation_id' => $owner->getKey(),
            'code' => $owner->getAttribute('code'),
            'owner_reactivated' => $result['owner_reactivated'],
            'activated_at' => $result['activated_at'],
            'affiliates' => $result['affiliates'],
            'before' => $result['before'],
            'after' => $result['after'],
            'collections_restored' => $result['restored'],
            'collections_aligned' => $result['collections'],
            'reason' => $reason,
        ], $user);

        return [
            'affiliates' => count($result['affiliates']),
            'owner_reactivated' => $result['owner_reactivated'],
            'before' => $result['before'],
            'after' => $result['after'],
            'restored' => $result['restored'],
            'collections' => $result['collections'],
        ];
    }

    /**
     * Huella de lo que se va a reactivar: la clave OTP solo sirve para esta afiliación y estos afiliados.
     *
     * @param  list<int>  $ids
     */
    public static function selectionHash(Model $owner, array $ids): string
    {
        $ids = self::normalizeIds($ids);

        return hash('sha256', (self::isCorporate($owner) ? 'corporativa' : 'individual').'|'.$owner->getKey().'|'.implode(',', $ids));
    }

    public static function validReason(string $reason): string
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < self::REASON_MIN_LENGTH) {
            throw new RuntimeException('Explique por qué reactiva (mínimo '.self::REASON_MIN_LENGTH.' caracteres).');
        }

        return mb_substr($reason, 0, 1000);
    }

    /**
     * Las corporativas comparten el candado de la carga de población y del recálculo de totales.
     */
    public static function lockKey(Model $owner): string
    {
        return $owner instanceof AffiliationCorporate
            ? PopulationUpdateApplier::lockKey((int) $owner->getKey())
            : 'affiliation-individual-reactivation:'.$owner->getKey();
    }

    /**
     * Fecha de activación a restituir: la que tenía antes de la exclusión (según la auditoría de
     * cambios); si no hay registro, la que conserva o la de vigencia.
     */
    public static function activationDateToRestore(Model $owner): ?string
    {
        $entity = self::isCorporate($owner) ? 'affiliation_corporate' : 'affiliation';

        try {
            $changes = DB::table('data_change_audits')
                ->where('entity', $entity)
                ->where('entity_id', $owner->getKey())
                ->where('changes', 'like', '%"activated_at"%')
                ->orderByDesc('id')
                ->limit(20)
                ->pluck('changes');

            foreach ($changes as $raw) {
                $old = json_decode((string) $raw, true)['activated_at']['old'] ?? null;

                if (is_string($old) && trim($old) !== '') {
                    return trim($old);
                }
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        $current = trim((string) $owner->getAttribute('activated_at'));

        return $current !== '' ? $current : (trim((string) $owner->getAttribute('effective_date')) ?: null);
    }

    /**
     * Si la afiliación cumplió su aniversario mientras estuvo excluida, ya no es el mismo año de
     * contrato: corresponde renovar, no reactivar.
     */
    public static function renewalBlocker(Model $owner, ?CarbonImmutable $today = null): ?string
    {
        $today ??= CarbonImmutable::today();
        $effective = CollectionDueDate::parse($owner->getAttribute('effective_date'));
        $droppedAt = self::droppedAt($owner);

        if ($effective === null || $droppedAt === null) {
            return null;
        }

        $years = max(0, (int) floor($effective->diffInYears($droppedAt)) + 1);
        $nextAnniversary = $effective->addYearsNoOverflow($years);

        while ($nextAnniversary->lessThanOrEqualTo($droppedAt)) {
            $nextAnniversary = $nextAnniversary->addYearNoOverflow();
        }

        if ($nextAnniversary->lessThanOrEqualTo($today)) {
            return 'La afiliación cumplió su aniversario el '.$nextAnniversary->format('d/m/Y').' mientras estaba excluida (desde el '.$droppedAt->format('d/m/Y').'). Ya no es el mismo año de contrato: debe renovarse, no reactivarse.';
        }

        return null;
    }

    /**
     * Cuándo se dio de baja: la última «baja» de la bitácora de movimientos; si no hay, la última
     * actualización de la afiliación.
     */
    public static function droppedAt(Model $owner): ?CarbonImmutable
    {
        $subject = self::isCorporate($owner) ? 'affiliation_corporate' : 'affiliation';

        $occurred = DB::table('affiliate_status_movements')
            ->where('subject_type', $subject)
            ->where('subject_id', $owner->getKey())
            ->where('event', AffiliateStatusMovement::EVENT_BAJA)
            ->max('occurred_at');

        $value = $occurred ?? $owner->getAttribute('updated_at');

        return $value !== null ? CarbonImmutable::parse($value)->startOfDay() : null;
    }

    private static function duplicateMessage(Model $affiliate): ?string
    {
        try {
            $subject = PersonIdentityGuard::completeSubject($affiliate);
            $conflicts = PersonIdentityGuard::conflictsFor(PersonIdentityRecord::fromModel($subject));
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        return $conflicts === []
            ? null
            : '«'.self::personName($affiliate).'»: '.(new DuplicatePersonIdentityException($conflicts))->getMessage();
    }

    private static function restoredCount(Model $owner): int
    {
        return (int) DB::table('collection_dropout_reviews')
            ->where('affiliation_code', (string) $owner->getAttribute('code'))
            ->whereNotNull('reverted_at')
            ->count();
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    private static function normalizeIds(array $ids): array
    {
        $clean = array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => (int) $id, $ids), static fn (int $id): bool => $id > 0)));
        sort($clean);

        return $clean;
    }
}
