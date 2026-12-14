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

    /** Filtro inicial por tipo de evento ('' = todos); después se filtra en el navegador, sin ir al servidor. */
    #[Url(as: 'tipo', except: '')]
    public string $kind = '';

    /**
     * false mientras la bitácora no está armada: la página se muestra al instante con un esqueleto y
     * la arma en una segunda petición (wire:init). Si ya estaba guardada, abre completa de una vez.
     */
    public bool $ready = false;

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

        $inventoryId = FarmadocVisibleBranches::positiveInt($this->inventory);
        $branchId = FarmadocVisibleBranches::positiveInt($this->branch);

        // Completa de una vez si ya estaba armada, o si llega por navegación del panel (la precarga de
        // «Ver» al pasar el mouse, o el clic): ahí el botón ya muestra el spinner y armarla aquí ahorra
        // una segunda petición. Al abrir el enlace directo (recargar, pestaña nueva), esqueleto al instante.
        $this->ready = $inventoryId === null || $branchId === null
            || request()->hasHeader('X-Livewire-Navigate')
            || FarmadocInventoryLogbookLoader::cached($branchId, $inventoryId) !== null;
    }

    /**
     * Segunda petición de la carga diferida: arma la bitácora y la muestra.
     */
    public function loadLogbook(): void
    {
        $this->ready = true;
        $this->loaded = false;
    }

    public function getTitle(): string|Htmlable
    {
        return $this->logbook()['product']['name'] ?? 'Bitácora del medicamento';
    }

    public function getSubheading(): string|Htmlable|null
    {
        if (! $this->ready) {
            return 'Cargando la historia del medicamento…';
        }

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
        if (! $this->ready) {
            return null;
        }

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

    public function refreshLogbook(): void
    {
        $key = 'tdg-inventory-logbook-refresh:'.auth()->id();

        if (RateLimiter::tooManyAttempts($key, 6)) {
            Notification::make()->title('Espere un momento')->body('Ya actualizó varias veces seguidas. Intente en '.RateLimiter::availableIn($key).' s.')->warning()->send();

            return;
        }

        RateLimiter::hit($key, 60);
        $this->ready = true;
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
            // Los filtros viven en el navegador: el botón le pide a la vista la URL del PDF con los de ese momento.
            Action::make('pdf')
                ->label('Exportar PDF')
                ->icon(Heroicon::OutlinedDocumentArrowDown)
                ->color('primary')
                ->visible(fn (): bool => $this->logbook() !== null)
                ->alpineClickHandler("\$dispatch('tdg-logbook-pdf')"),
        ];
    }

    /**
     * URL del PDF sin filtros; la vista le suma los que el analista tenga aplicados.
     */
    public function pdfUrl(): string
    {
        return route('operations.tdg-inventory.logbook.pdf', array_filter([
            'sucursal' => FarmadocVisibleBranches::positiveInt($this->branch),
            'inventario' => FarmadocVisibleBranches::positiveInt($this->inventory),
        ]));
    }
}
