<?php

declare(strict_types=1);

namespace App\Support\Renovations;

use App\Jobs\PrepareAffiliationCorporateRenovations;
use App\Jobs\PrepareAffiliationRenovations;
use App\Models\Affiliation;
use App\Models\AffiliationCorporate;
use App\Models\Renovation;
use App\Support\AffiliationAffiliateFeeCalculator;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Propuestas de renovación que dejaron de valer y deben salir de la cola.
 *
 * La corrida diaria solo prepara propuestas de afiliaciones ACTIVA, pero antes no tocaba las que
 * ya existían: una afiliación excluida o dada de baja seguía apareciendo en Renovaciones con la
 * propuesta congelada del último día en que estuvo activa. Aquí:
 *
 * - Se anula (estatus «ANULADA», con fecha y motivo; nunca se borra) la propuesta pendiente de una
 *   afiliación que ya no está ACTIVA, que ya no existe o cuya fecha de renovación cambió.
 * - Si la afiliación vuelve a estar ACTIVA, la propuesta de su fecha vigente se restituye; la
 *   corrida diaria (o `refreshForAffiliation`) la recalcula.
 *
 * Una propuesta aceptada no está aquí: al aceptarse se borra y pasa al historial de renovaciones.
 */
final class StaleRenovations
{
    public const INDIVIDUAL = 'individual';

    public const CORPORATE = 'corporativa';

    /**
     * @var array<string, array{table: string, fk: string, affiliations: string}>
     */
    private const SOURCES = [
        self::INDIVIDUAL => ['table' => 'renovations', 'fk' => 'affiliation_id', 'affiliations' => 'affiliations'],
        self::CORPORATE => ['table' => 'renovation_corporates', 'fk' => 'affiliation_corporate_id', 'affiliations' => 'affiliation_corporates'],
    ];

    /**
     * Propuestas pendientes que ya no valen, sin cambiar nada.
     *
     * @param  list<string>|null  $types
     * @return list<array{type: string, id: int, code: string, date_renewal: string, status: string, affiliation_status: string, reason: string}>
     */
    public static function find(?array $types = null, ?int $affiliationId = null): array
    {
        $calculator = app(AffiliationAffiliateFeeCalculator::class);
        $found = [];

        foreach ($types ?? array_keys(self::SOURCES) as $type) {
            $source = self::SOURCES[$type];

            DB::table($source['table'].' as r')
                ->leftJoin($source['affiliations'].' as a', 'a.id', '=', 'r.'.$source['fk'])
                ->where(fn ($query) => $query->whereNull('r.status')->orWhere('r.status', '!=', Renovation::STATUS_ANNULLED))
                ->when($affiliationId !== null, fn ($query) => $query->where('r.'.$source['fk'], $affiliationId))
                ->select(['r.id', 'r.code_affiliation', 'r.date_renewal', 'r.status', 'a.id as affiliation_id', 'a.status as affiliation_status', 'a.effective_date'])
                ->orderBy('r.id')
                ->chunk(500, function ($rows) use ($type, $calculator, &$found): void {
                    foreach ($rows as $row) {
                        $reason = self::reason($row, $calculator);

                        if ($reason === null) {
                            continue;
                        }

                        $found[] = [
                            'type' => $type,
                            'id' => (int) $row->id,
                            'code' => (string) $row->code_affiliation,
                            'date_renewal' => substr((string) $row->date_renewal, 0, 10),
                            'status' => (string) $row->status,
                            'affiliation_status' => $row->affiliation_id === null ? 'NO EXISTE' : (string) $row->affiliation_status,
                            'reason' => $reason,
                        ];
                    }
                });
        }

        return $found;
    }

    /**
     * Anula las propuestas que ya no valen. Devuelve cuántas anuló de cada tipo.
     *
     * @param  list<string>|null  $types
     * @return array{individual: int, corporativa: int, rows: list<array<string, mixed>>}
     */
    public static function annul(?array $types = null, string $actor = PrepareAffiliationRenovations::SYSTEM_ACTOR, ?int $affiliationId = null): array
    {
        $rows = self::find($types, $affiliationId);
        $counts = [self::INDIVIDUAL => 0, self::CORPORATE => 0];

        if ($rows === []) {
            return [...$counts, 'rows' => []];
        }

        DB::transaction(function () use ($rows, $actor, &$counts): void {
            $now = Carbon::now();

            foreach ($rows as $row) {
                $counts[$row['type']] += DB::table(self::SOURCES[$row['type']]['table'])
                    ->where('id', $row['id'])
                    ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', Renovation::STATUS_ANNULLED))
                    ->update([
                        'status' => Renovation::STATUS_ANNULLED,
                        'annulled_at' => $now,
                        'annulled_reason' => mb_substr($row['reason'], 0, 255),
                        'updated_by' => mb_substr($actor, 0, 255),
                        'updated_at' => $now,
                    ]);
            }
        });

        return [...$counts, 'rows' => $rows];
    }

    /**
     * Ajusta las propuestas de una afiliación tras cambiar su estatus o su vigencia: anula las que
     * ya no valen y, si volvió a estar ACTIVA, restituye la de su fecha de renovación vigente.
     */
    public static function syncAffiliation(Model $affiliation, string $actor = PrepareAffiliationRenovations::SYSTEM_ACTOR): void
    {
        $type = $affiliation instanceof AffiliationCorporate ? self::CORPORATE : self::INDIVIDUAL;

        self::annul([$type], $actor, (int) $affiliation->getKey());

        if (strtoupper((string) $affiliation->getAttribute('status')) !== PrepareAffiliationRenovations::AFFILIATION_STATUS_ACTIVE) {
            return;
        }

        self::restore($affiliation, $type, $actor);

        if ($affiliation instanceof Affiliation) {
            PrepareAffiliationRenovations::refreshForAffiliation($affiliation);
        }
    }

    /**
     * La afiliación volvió a ACTIVA: su propuesta anulada de la fecha vigente vuelve a la cola con
     * el estatus que le toca por días. Las de otras fechas siguen anuladas.
     */
    private static function restore(Model $affiliation, string $type, string $actor): void
    {
        $calculator = app(AffiliationAffiliateFeeCalculator::class);
        $effective = (string) $affiliation->getAttribute('effective_date');
        $renewal = $calculator->renewalDateFromEffectiveDate($effective);
        $days = $calculator->daysUntilRenewal($effective);

        if ($renewal === null || $days === null) {
            return;
        }

        $periodDays = $type === self::CORPORATE ? PrepareAffiliationCorporateRenovations::RENEWAL_PERIOD_DAYS : PrepareAffiliationRenovations::RENEWAL_PERIOD_DAYS;
        $source = self::SOURCES[$type];

        DB::table($source['table'])
            ->where($source['fk'], $affiliation->getKey())
            ->where('status', Renovation::STATUS_ANNULLED)
            ->whereDate('date_renewal', $renewal->toDateString())
            ->update([
                'status' => $days <= $periodDays ? PrepareAffiliationRenovations::STATUS_RENOVATION_PERIOD : PrepareAffiliationRenovations::STATUS_VIGENTE,
                'remaining_days' => $days,
                'annulled_at' => null,
                'annulled_reason' => null,
                'updated_by' => mb_substr($actor, 0, 255),
                'updated_at' => Carbon::now(),
            ]);
    }

    private static function reason(object $row, AffiliationAffiliateFeeCalculator $calculator): ?string
    {
        if ($row->affiliation_id === null) {
            return 'La afiliación ya no existe.';
        }

        $status = strtoupper(trim((string) $row->affiliation_status));

        if ($status !== PrepareAffiliationRenovations::AFFILIATION_STATUS_ACTIVE) {
            return 'La afiliación pasó a '.($status !== '' ? $status : 'sin estatus').': no se renueva.';
        }

        $expected = $calculator->renewalDateFromEffectiveDate((string) $row->effective_date);

        if ($expected === null) {
            return null;
        }

        $current = substr((string) $row->date_renewal, 0, 10);

        return $current !== $expected->toDateString()
            ? 'La fecha de renovación cambió: ahora es '.$expected->format('d/m/Y').'.'
            : null;
    }
}
