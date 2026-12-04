<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Affiliate;
use App\Models\Affiliation;
use App\Models\Renovation;
use App\Support\AffiliationAffiliateFeeCalculator;
use App\Support\Concerns\ReportsScheduledExecution;
use App\Support\Renovations\RenewalFeeProjection;
use App\Support\Renovations\StaleRenovations;
use App\Support\ScheduledTaskRunReport;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Prepara propuestas de renovación en la tabla `renovations` (solo lectura en `affiliations` y `affiliates`).
 * El analista valida y aplica cambios manualmente; este job no debe alterar el expediente vigente.
 */
class PrepareAffiliationRenovations implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, ReportsScheduledExecution, SerializesModels;

    /** Días antes del vencimiento (o después, si es negativo) en los que entra período de renovación. */
    public const RENEWAL_PERIOD_DAYS = 30;

    public const STATUS_VIGENTE = 'VIGENTE';

    public const STATUS_RENOVATION_PERIOD = 'PERIODO DE RENOVACION';

    public const SYSTEM_ACTOR = 'SISTEMA';

    public const AFFILIATION_STATUS_ACTIVE = 'ACTIVA';

    /** @var list<string> */
    public const AFFILIATE_STATUSES_FOR_RENEWAL = ['ACTIVO', 'PRE-APROBADA'];

    public function __construct(
        private readonly ?Carbon $runDate = null,
    ) {}

    public function handle(AffiliationAffiliateFeeCalculator $calculator): void
    {
        $feeProjection = new RenewalFeeProjection($calculator);

        $this->runWithScheduledReport(
            'Renovaciones individuales',
            function () use ($calculator, $feeProjection): void {
                $today = ($this->runDate ?? Carbon::today())->copy()->startOfDay();
                $processed = 0;
                $upserted = 0;
                $inRenewalPeriod = 0;
                $affiliatesPriced = 0;
                $skippedNoEffectiveDate = 0;
                $missingCoverageWarnings = 0;
                $missingFeeWarnings = 0;

                ScheduledTaskRunReport::addExecutionDetail('Alcance', 'Afiliaciones individuales con status ACTIVA');
                ScheduledTaskRunReport::addExecutionDetail('Período de renovación', '≤ '.self::RENEWAL_PERIOD_DAYS.' días antes del vencimiento');
                ScheduledTaskRunReport::addExecutionDetail('Fecha de cálculo', $today->format('d/m/Y'));
                ScheduledTaskRunReport::setFailureFootnote(
                    'Las fallas de cobertura o tarifa corresponden a afiliaciones/afiliados en período de renovación con datos incompletos. No se duplican por canal.'
                );

                Affiliation::query()
                    ->where('status', self::AFFILIATION_STATUS_ACTIVE)
                    ->with(['affiliates' => fn ($query) => $query->whereIn('status', self::AFFILIATE_STATUSES_FOR_RENEWAL)])
                    ->chunkById(100, function ($affiliations) use ($calculator, $feeProjection, $today, &$processed, &$upserted, &$inRenewalPeriod, &$affiliatesPriced, &$skippedNoEffectiveDate, &$missingCoverageWarnings, &$missingFeeWarnings): void {
                        foreach ($affiliations as $affiliation) {
                            $processed++;
                            $outcome = $this->upsertRenovation($affiliation, $calculator, $feeProjection, $today);

                            if ($outcome['skipped']) {
                                $skippedNoEffectiveDate++;

                                continue;
                            }

                            $upserted++;
                            $inRenewalPeriod += $outcome['in_renewal_period'] ? 1 : 0;
                            $affiliatesPriced += $outcome['affiliates_priced'];
                            $missingCoverageWarnings += $outcome['missing_coverage'] ? 1 : 0;
                            $missingFeeWarnings += $outcome['missing_fees'];
                        }
                    });

                $annulled = StaleRenovations::annul([StaleRenovations::INDIVIDUAL]);

                ScheduledTaskRunReport::addMetric('Afiliaciones procesadas', $processed);
                ScheduledTaskRunReport::addMetric('Propuestas anuladas (afiliación no activa o fecha cambiada)', $annulled[StaleRenovations::INDIVIDUAL]);
                ScheduledTaskRunReport::addMetric('Renovaciones upsert', $upserted);
                ScheduledTaskRunReport::addMetric('En período de renovación', $inRenewalPeriod);
                ScheduledTaskRunReport::addMetric('Afiliados tarificados', $affiliatesPriced);
                ScheduledTaskRunReport::addMetric('Omitidas sin fecha efectiva', $skippedNoEffectiveDate);
                ScheduledTaskRunReport::addMetric('Advertencias sin cobertura', $missingCoverageWarnings);
                ScheduledTaskRunReport::addMetric('Advertencias tarifa no encontrada', $missingFeeWarnings);

                Log::info('PrepareAffiliationRenovations: ejecución completada', [
                    'processed' => $processed,
                    'upserted' => $upserted,
                    'in_renewal_period' => $inRenewalPeriod,
                    'affiliates_priced_in_snapshot' => $affiliatesPriced,
                    'skipped_no_effective_date' => $skippedNoEffectiveDate,
                    'missing_coverage_warnings' => $missingCoverageWarnings,
                    'missing_fee_warnings' => $missingFeeWarnings,
                    'run_date' => $today->toDateString(),
                    'annulled' => $annulled[StaleRenovations::INDIVIDUAL],
                ]);
            },
            'Prepara o actualiza propuestas de renovación en la tabla renovations para afiliaciones activas, sin modificar el expediente vigente.',
            [
                '*Afiliaciones procesadas* = expedientes ACTIVA evaluados.',
                '*Renovaciones upsert* = filas creadas o actualizadas en renovations.',
                '*En período de renovación* = afiliaciones a ≤ '.self::RENEWAL_PERIOD_DAYS.' días del vencimiento.',
                '*Propuestas anuladas* = propuestas pendientes de afiliaciones que ya no están ACTIVA o cuya fecha de renovación cambió. No se borran.',
                'Las advertencias de cobertura/tarifa no impiden guardar el conteo de días, pero requieren revisión manual.',
            ],
        );
    }

    /**
     * Calcula y guarda la propuesta de renovación de una afiliación. Lo usa la corrida diaria y,
     * fuera de ella, `refreshForAffiliation()` cuando un proceso cambia el grupo familiar.
     *
     * @return array{skipped: bool, in_renewal_period: bool, affiliates_priced: int, missing_coverage: bool, missing_fees: int}
     */
    private function upsertRenovation(
        Affiliation $affiliation,
        AffiliationAffiliateFeeCalculator $calculator,
        RenewalFeeProjection $feeProjection,
        Carbon $today,
    ): array {
        $outcome = [
            'skipped' => true,
            'in_renewal_period' => false,
            'affiliates_priced' => 0,
            'missing_coverage' => false,
            'missing_fees' => 0,
        ];

        if (blank($affiliation->effective_date)) {
            return $outcome;
        }

        $daysUntilRenewal = $calculator->daysUntilRenewal($affiliation->effective_date, $today);

        if ($daysUntilRenewal === null) {
            return $outcome;
        }

        $renewalDate = $calculator->renewalDateFromEffectiveDate($affiliation->effective_date);

        if ($renewalDate === null) {
            return $outcome;
        }

        $isInRenewalPeriod = $daysUntilRenewal <= self::RENEWAL_PERIOD_DAYS;
        $status = $isInRenewalPeriod
            ? self::STATUS_RENOVATION_PERIOD
            : self::STATUS_VIGENTE;

        $outcome['in_renewal_period'] = $isInRenewalPeriod;

        $canRecalculateFees = $feeProjection->canRecalculateFees($affiliation);
        $feeReferenceDate = RenewalFeeProjection::referenceDate($isInRenewalPeriod, $today, $renewalDate);

        if ($isInRenewalPeriod && ! $canRecalculateFees) {
            $outcome['missing_coverage'] = true;
            ScheduledTaskRunReport::recordFailure('Sin cobertura en período de renovación');
            Log::warning('PrepareAffiliationRenovations: sin cobertura, solo persiste conteo de días en renovations', [
                'affiliation_id' => $affiliation->id,
                'code' => $affiliation->code,
            ]);
        }

        $planTransition = $calculator->evaluateIdealToSpecialPlanTransitionForRenewal(
            $affiliation,
            $affiliation->affiliates,
            $today,
        );
        $isNegotiationCandidate = $planTransition['requires_negotiation'];
        $negotiationNotes = $planTransition['message'];
        $previousPlanId = $isNegotiationCandidate ? (int) $affiliation->plan_id : null;

        $renewalPlanId = $isNegotiationCandidate
            ? AffiliationAffiliateFeeCalculator::SPECIAL_PLAN_ID
            : (int) $affiliation->plan_id;

        $affiliationForFees = $this->affiliationSnapshotForFeeCalculation($affiliation, $isNegotiationCandidate);

        $subtotalAnual = 0.0;
        /** Upgrades proyectados: van completos en la primera cuota, no en las demás. */
        $upgradesAnual = 0.0;
        $titularAnnualFee = null;
        $titularAgeRangeId = null;
        $affiliateCount = 0;
        $titularAffiliate = $this->resolveTitularAffiliate($affiliation);
        $titularBirthDate = $titularAffiliate !== null
            ? $calculator->parseBirthDate($titularAffiliate->birth_date)?->toDateString()
            : null;
        $titularAge = $titularAffiliate !== null
            ? $calculator->resolveAffiliateAgeForRenewal($titularAffiliate, $feeReferenceDate)
            : null;

        foreach ($affiliation->affiliates as $affiliate) {
            $projected = $feeProjection->forAffiliate($affiliationForFees, $affiliate, $feeReferenceDate);
            $subtotalAnual += $projected['annual_fee'];
            $upgradesAnual += (float) ($projected['upgrades'] ?? 0);

            if ($projected['priced']) {
                $outcome['affiliates_priced']++;
            } elseif ($canRecalculateFees && $isInRenewalPeriod) {
                $outcome['missing_fees']++;
                ScheduledTaskRunReport::recordFailure('Tarifa no encontrada para afiliado');
                Log::warning('PrepareAffiliationRenovations: tarifa no encontrada para afiliado (solo renovations)', [
                    'affiliation_id' => $affiliation->id,
                    'affiliate_id' => $affiliate->id,
                    'age' => $calculator->resolveAffiliateAgeForRenewal($affiliate, $feeReferenceDate),
                ]);
            }

            if ($affiliate->relationship === 'TITULAR') {
                $titularAnnualFee = $projected['annual_fee'];
                $titularAgeRangeId = $projected['age_range_id'];
                $titularAge = $calculator->resolveAffiliateAgeForRenewal($affiliate, $feeReferenceDate) ?? $titularAge;
                $titularBirthDate = $calculator->parseBirthDate($affiliate->birth_date)?->toDateString()
                    ?? $titularBirthDate;
            }

            $affiliateCount++;
        }

        if ($affiliateCount === 0) {
            $subtotalAnual = (float) ($affiliation->fee_anual ?? 0);
            $upgradesAnual = 0.0;
            $titularAnnualFee = $subtotalAnual;
        }

        $planAnual = max(0.0, $subtotalAnual - $upgradesAnual);

        $paymentFrequency = (string) ($affiliation->payment_frequency ?? 'ANUAL');

        Renovation::query()->updateOrCreate(
            [
                'affiliation_id' => $affiliation->id,
                'date_renewal' => $renewalDate->toDateString(),
            ],
            [
                'remaining_days' => $daysUntilRenewal,
                'status' => $status,
                'annulled_at' => null,
                'annulled_reason' => null,
                'updated_by' => self::SYSTEM_ACTOR,
                'code_affiliation' => (string) $affiliation->code,
                'agent_id' => (string) ($affiliation->agent_id ?? ''),
                'code_agency' => (string) ($affiliation->code_agency ?? ''),
                'owner_code' => $affiliation->owner_code,
                'owner_agent' => $affiliation->owner_agent,
                'plan_id' => $renewalPlanId,
                'coverage_id' => $calculator->isInitialPlanWithoutCoverage($affiliation)
                    ? null
                    : $affiliation->coverage_id,
                'is_negotiation_candidate' => $isNegotiationCandidate,
                'negotiation_notes' => $negotiationNotes,
                'previous_plan_id' => $previousPlanId,
                'age_range_id' => (int) ($titularAgeRangeId ?? $affiliation->affiliates->first()?->age_range_id ?? 1),
                'birth_date' => $titularBirthDate,
                'age' => $titularAge,
                'fee' => round($titularAnnualFee ?? $subtotalAnual, 2),
                'subtotal_anual' => round($subtotalAnual, 2),
                'subtotal_quarterly' => round($planAnual / 4, 2),
                'subtotal_biannual' => round($planAnual / 2, 2),
                'subtotal_monthly' => round($planAnual / 12, 2),
                'total_persons' => $affiliateCount,
                'payment_frequency' => $paymentFrequency,
                'created_by' => self::SYSTEM_ACTOR,
            ],
        );

        $outcome['skipped'] = false;

        return $outcome;
    }

    /**
     * Recalcula en el acto la propuesta de renovación de una afiliación ACTIVA, con la misma regla
     * de la corrida diaria. Sirve para que un cambio del grupo familiar no deje una propuesta
     * desactualizada hasta las 6:00. Devuelve false si la afiliación no aplica (no ACTIVA o sin fecha).
     */
    public static function refreshForAffiliation(Affiliation $affiliation, ?Carbon $runDate = null): bool
    {
        if (strtoupper((string) $affiliation->status) !== self::AFFILIATION_STATUS_ACTIVE) {
            return false;
        }

        $affiliation->load(['affiliates' => fn ($query) => $query->whereIn('status', self::AFFILIATE_STATUSES_FOR_RENEWAL)]);

        $calculator = app(AffiliationAffiliateFeeCalculator::class);
        $job = new self($runDate);
        $today = ($runDate ?? Carbon::today())->copy()->startOfDay();

        return ! $job->upsertRenovation($affiliation, $calculator, new RenewalFeeProjection($calculator), $today)['skipped'];
    }

    private function resolveTitularAffiliate(Affiliation $affiliation): ?Affiliate
    {
        $titular = $affiliation->affiliates->firstWhere('relationship', 'TITULAR');

        if ($titular !== null) {
            return $titular;
        }

        return $affiliation->affiliates->first();
    }

    /**
     * Copia en memoria para simular Plan Especial en la propuesta sin persistir en affiliations.
     */
    private function affiliationSnapshotForFeeCalculation(
        Affiliation $affiliation,
        bool $isNegotiationCandidate,
    ): Affiliation {
        if (! $isNegotiationCandidate) {
            return $affiliation;
        }

        $snapshot = $affiliation->replicate();
        $snapshot->plan_id = AffiliationAffiliateFeeCalculator::SPECIAL_PLAN_ID;

        return $snapshot;
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('PrepareAffiliationRenovations: falló la ejecución', [
            'message' => $exception?->getMessage(),
        ]);
    }
}
