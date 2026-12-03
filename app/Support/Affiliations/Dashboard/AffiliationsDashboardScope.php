<?php

declare(strict_types=1);

namespace App\Support\Affiliations\Dashboard;

/**
 * De dónde salen las cifras de un dashboard de afiliaciones: tabla de personas, tabla de
 * afiliaciones y cómo se resuelve el estado y el plan de cada persona.
 */
final class AffiliationsDashboardScope
{
    public const INDIVIDUAL = 'individual';

    public const CORPORATE = 'corporate';

    private function __construct(
        public readonly string $key,
        public readonly string $personTable,
        public readonly string $affiliationTable,
        public readonly string $foreignKey,
        /** Expresión SQL del estado de la persona (alias p = persona, a = afiliación). */
        public readonly string $personState,
        /** Expresión SQL del plan de la persona. */
        public readonly string $personPlan,
        /** Las corporativas tienen ranking y filtro por empresa. */
        public readonly bool $hasCompanies,
    ) {}

    /**
     * Individuales: estado y plan de la persona y, si no los tiene, los del titular / la afiliación.
     */
    public static function individual(): self
    {
        return new self(self::INDIVIDUAL, 'affiliates', 'affiliations', 'affiliation_id', 'COALESCE(p.state_id, a.state_id_ti)', 'COALESCE(p.plan_id, a.plan_id)', false);
    }

    /**
     * Corporativas: el estado es el de la empresa; el plan, el de cada afiliado.
     */
    public static function corporate(): self
    {
        return new self(self::CORPORATE, 'affiliate_corporates', 'affiliation_corporates', 'affiliation_corporate_id', 'a.state_id', 'p.plan_id', true);
    }
}
