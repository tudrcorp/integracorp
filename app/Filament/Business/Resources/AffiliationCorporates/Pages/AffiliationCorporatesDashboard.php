<?php

declare(strict_types=1);

namespace App\Filament\Business\Resources\AffiliationCorporates\Pages;

use App\Filament\Business\Concerns\InteractsWithAffiliationsDashboard;
use App\Filament\Business\Resources\AffiliationCorporates\AffiliationCorporateResource;
use App\Support\Affiliations\Dashboard\AffiliationsDashboardData as Dashboard;
use App\Support\Affiliations\Dashboard\AffiliationsDashboardScope;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Dashboard interactivo de afiliaciones corporativas: misma lógica y diseño que el de
 * individuales, con ranking y filtro por empresa. El estado de cada afiliado es el de su empresa.
 */
class AffiliationCorporatesDashboard extends Page
{
    use InteractsWithAffiliationsDashboard;

    protected static string $resource = AffiliationCorporateResource::class;

    protected static ?string $title = 'Dashboard de afiliaciones corporativas';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.business.affiliations-dashboard';

    protected Width|string|null $maxContentWidth = Width::Full;

    public static function canAccess(array $parameters = []): bool
    {
        return AffiliationCorporateResource::canAccess();
    }

    public function getTitle(): string|Htmlable
    {
        return 'Dashboard · Afiliaciones corporativas';
    }

    public function getSubheading(): ?string
    {
        return 'Pulse cualquier barra, empresa, estado, agencia o agente para filtrar todo el tablero.';
    }

    public function dashboardScope(): AffiliationsDashboardScope
    {
        return AffiliationsDashboardScope::corporate();
    }

    public function dashboardLabels(): array
    {
        return [
            'hero' => 'Afiliados corporativos activos',
            'unit' => 'afiliados',
            'state_hint' => 'Estado de la empresa',
            'active_affiliations' => 'empresas activas',
            'affiliations_noun' => 'empresas',
        ];
    }

    /**
     * Con una empresa elegida, el enlace abre esa afiliación. Si no, la tabla con los filtros
     * equivalentes (el estatus de la persona se traduce al de la afiliación).
     */
    protected function buildTableUrl(array $filters): string
    {
        if ($filters['company'] !== null) {
            return ViewAffiliationCorporate::getUrl(['record' => $filters['company']]);
        }

        $table = [];

        if (($status = self::tableStatus($filters['status'])) !== null) {
            $table['status'] = ['value' => $status];
        }

        if ($filters['plan'] !== null) {
            $table['person_plan'] = ['value' => (string) $filters['plan']];
        }

        if ($filters['state'] !== null) {
            $table['company_state'] = ['value' => (string) $filters['state']];
        }

        if ($filters['agency'] !== null) {
            $table['code_agency'] = ['value' => $filters['agency']];
        }

        if ($filters['agent'] !== null) {
            $table['agent_id'] = ['value' => (string) $filters['agent']];
        }

        if ($filters['master'] !== null) {
            $table['structure_master'] = ['value' => $filters['master']];
        }

        [$from, $to] = Dashboard::range($filters);
        if ($from !== null || $to !== null) {
            $table['created_at'] = array_filter(['desde' => $from?->toDateString(), 'hasta' => $to?->toDateString()]);
        }

        return ListAffiliationCorporates::getUrl($table === [] ? [] : ['filters' => $table]);
    }
}
