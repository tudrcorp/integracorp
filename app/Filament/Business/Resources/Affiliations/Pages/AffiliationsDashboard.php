<?php

declare(strict_types=1);

namespace App\Filament\Business\Resources\Affiliations\Pages;

use App\Filament\Business\Concerns\InteractsWithAffiliationsDashboard;
use App\Filament\Business\Resources\Affiliations\AffiliationResource;
use App\Support\Affiliations\Dashboard\AffiliationsDashboardData as Dashboard;
use App\Support\Affiliations\Dashboard\AffiliationsDashboardScope;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Dashboard interactivo de afiliaciones individuales. La lógica está en
 * {@see InteractsWithAffiliationsDashboard} y la vista es la misma que la de corporativas.
 */
class AffiliationsDashboard extends Page
{
    use InteractsWithAffiliationsDashboard;

    protected static string $resource = AffiliationResource::class;

    protected static ?string $title = 'Dashboard de afiliaciones individuales';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.business.affiliations-dashboard';

    protected Width|string|null $maxContentWidth = Width::Full;

    public static function canAccess(array $parameters = []): bool
    {
        return AffiliationResource::canAccess();
    }

    public function getTitle(): string|Htmlable
    {
        return 'Dashboard · Afiliaciones individuales';
    }

    public function dashboardScope(): AffiliationsDashboardScope
    {
        return AffiliationsDashboardScope::individual();
    }

    public function dashboardLabels(): array
    {
        return [
            'hero' => 'Afiliados individuales activos',
            'unit' => 'afiliados',
            'state_hint' => 'Estado del afiliado o, si no lo tiene, el del titular',
            'active_affiliations' => 'afiliaciones activas',
            'affiliations_noun' => 'afiliaciones',
        ];
    }

    /**
     * La tabla lista afiliaciones: el estatus de la persona se traduce al de la afiliación.
     */
    protected function buildTableUrl(array $filters): string
    {
        $table = [];

        if (($status = self::tableStatus($filters['status'])) !== null) {
            $table['status'] = ['value' => $status];
        }

        if ($filters['plan'] !== null) {
            $table['plan_id'] = ['values' => [(string) $filters['plan']]];
        }

        if ($filters['state'] !== null) {
            $table['person_state'] = ['value' => (string) $filters['state']];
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

        return ListAffiliations::getUrl($table === [] ? [] : ['filters' => $table]);
    }
}
