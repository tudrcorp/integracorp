<?php

declare(strict_types=1);

namespace App\Filament\Operations\Pages;

use App\Support\Farmadoc\FarmadocInventoryLogbook;
use App\Support\Farmadoc\FarmadocInventoryLogbookLoader;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use App\Support\Filament\OperationsPanelNavigationGroups;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Url;
use Throwable;
use UnitEnum;

/**
 * Bitácora de un medicamento de Inventario TDG: toda su historia en una sucursal, para validar su
 * gestión de punta a punta (recetas, entregas con paciente, orden y comprobante, traslados, pedidos,
 * ajustes, faltas y el kardex de Farmadoc con su saldo). Se abre con «Ver» desde Inventario TDG.
 *
 * La arma {@see FarmadocInventoryLogbookLoader}, la misma que usa el PDF.
 */
class BitacoraInventarioTdg extends Page
{
    protected static ?string $title = 'Bitácora del medicamento';

    protected static ?string $slug = 'inventario-tdg/bitacora';

    protected static string|UnitEnum|null $navigationGroup = OperationsPanelNavigationGroups::TDG_INVENTORY;

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.operations.pages.bitacora-inventario-tdg';

    #[Url(as: 'sucursal', except: '')]
    public string $branch = '';

    #[Url(as: 'inventario', except: '')]
    public string $inventory = '';

    /** Filtro por tipo de evento ('' = todos). */
    #[Url(as: 'tipo', except: '')]
    public string $kind = '';

    public string $from = '';

    public string $until = '';

    /** @var array<string, mixed>|null por petición: no viaja en el estado de Livewire */
    private ?array $logbook = null;

    private bool $loaded = false;

    private bool $refreshNext = false;

    public static function canAccess(array $parameters = []): bool
    {
        return FarmadocInventoryLogbookLoader::canAccess();
    }

    public static function urlFor(int $branchId, int $inventoryId): string
    {
        return static::getUrl(['sucursal' => $branchId, 'inventario' => $inventoryId]);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        if (! array_key_exists($this->kind, FarmadocInventoryLogbook::kindOptions())) {
            $this->kind = '';
        }
    }

    public function getTitle(): string|Htmlable
    {
        return $this->logbook()['product']['name'] ?? 'Bitácora del medicamento';
    }

    public function getSubheading(): string|Htmlable|null
    {
        $logbook = $this->logbook();

        if ($logbook === null) {
            return null;
        }

        return 'Bitácora en '.($logbook['product']['branch_name'] ?? 'la sucursal').'. Todo lo que pasó con este medicamento, del más reciente al más antiguo.';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function logbook(): ?array
    {
        if ($this->loaded) {
            return $this->logbook;
        }

        $this->loaded = true;
        $inventoryId = FarmadocVisibleBranches::positiveInt($this->inventory);
        $branch = FarmadocInventoryLogbookLoader::branch($this->branch);

        if ($inventoryId === null || $branch === null) {
            return $this->logbook = null;
        }

        try {
            return $this->logbook = FarmadocInventoryLogbookLoader::load($branch, $inventoryId, $this->refreshNext);
        } catch (Throwable $exception) {
            report($exception);

            return $this->logbook = null;
        }
    }

    public function problem(): ?string
    {
        if ($this->logbook() !== null) {
            return null;
        }

        if (FarmadocVisibleBranches::positiveInt($this->inventory) === null) {
            return 'Abra la bitácora con el botón «Ver» de un producto en Inventario TDG.';
        }

        if (FarmadocInventoryLogbookLoader::branch($this->branch) === null) {
            return 'Esa sucursal no está habilitada para IntegraCorp en Farmadoc, o ya no existe.';
        }

        return 'Ese producto no está en el inventario de la sucursal, o Farmadoc no respondió. Vuelva a Inventario TDG e intente de nuevo.';
    }

    /**
     * Eventos con los filtros de la pantalla.
     *
     * @return list<array<string, mixed>>
     */
    public function events(): array
    {
        $events = $this->logbook()['events'] ?? [];
        $from = $this->dateFilter($this->from);
        $until = $this->dateFilter($this->until)?->endOfDay();

        return array_values(array_filter($events, function (array $event) use ($from, $until): bool {
            if ($this->kind !== '' && $event['kind'] !== $this->kind) {
                return false;
            }

            if (($from !== null || $until !== null) && $event['at'] === null) {
                return false;
            }

            $at = $event['at'] !== null ? Carbon::parse($event['at']) : null;

            return ($from === null || $at->gte($from)) && ($until === null || $at->lte($until));
        }));
    }

    /**
     * Cuántos eventos hay de cada tipo (para las pestañas del filtro).
     *
     * @return array<string, int>
     */
    public function kindCounts(): array
    {
        $counts = [];

        foreach ($this->logbook()['events'] ?? [] as $event) {
            $counts[$event['kind']] = ($counts[$event['kind']] ?? 0) + 1;
        }

        return $counts;
    }

    public function setKind(string $kind): void
    {
        $this->kind = array_key_exists($kind, FarmadocInventoryLogbook::kindOptions()) ? $kind : '';
    }

    public function clearFilters(): void
    {
        $this->kind = '';
        $this->from = '';
        $this->until = '';
    }

    public function refreshLogbook(): void
    {
        $key = 'tdg-inventory-logbook-refresh:'.auth()->id();

        if (RateLimiter::tooManyAttempts($key, 6)) {
            Notification::make()->title('Espere un momento')->body('Ya actualizó varias veces seguidas. Intente en '.RateLimiter::availableIn($key).' s.')->warning()->send();

            return;
        }

        RateLimiter::hit($key, 60);
        $this->refreshNext = true;
        $this->loaded = false;
        $this->logbook();

        Notification::make()->title('Bitácora actualizada con Farmadoc')->success()->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Volver a Inventario TDG')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(fn (): string => InventarioMeneGrande::getUrl(array_filter(['sucursal' => FarmadocVisibleBranches::positiveInt($this->branch)]))),
            Action::make('refresh')
                ->label('Actualizar')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->visible(fn (): bool => $this->logbook() !== null)
                ->action(fn () => $this->refreshLogbook()),
            Action::make('pdf')
                ->label('Exportar PDF')
                ->icon(Heroicon::OutlinedDocumentArrowDown)
                ->color('primary')
                ->visible(fn (): bool => $this->logbook() !== null)
                ->url(fn (): string => route('operations.tdg-inventory.logbook.pdf', array_filter([
                    'sucursal' => FarmadocVisibleBranches::positiveInt($this->branch),
                    'inventario' => FarmadocVisibleBranches::positiveInt($this->inventory),
                    'tipo' => $this->kind !== '' ? $this->kind : null,
                    'desde' => $this->dateFilter($this->from)?->toDateString(),
                    'hasta' => $this->dateFilter($this->until)?->toDateString(),
                ])))
                ->openUrlInNewTab(),
        ];
    }

    private function dateFilter(string $value): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }
}
