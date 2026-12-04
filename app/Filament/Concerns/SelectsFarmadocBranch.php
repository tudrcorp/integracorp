<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use Filament\Notifications\Notification;
use Livewire\Attributes\Url;

/**
 * Sucursal de Farmadoc elegida en la página (Inventario TDG o Pedido de Medicamentos).
 *
 * - Solo se ofrecen las sucursales que Farmadoc deja ver a la clave de IntegraCorp para ese uso.
 * - El valor llega del navegador (`?sucursal=`): nunca se usa sin validarlo contra esa lista
 *   ({@see currentBranch()}), y Farmadoc lo vuelve a validar en cada consulta.
 * - Se recuerda en la sesión; si hay una sola sucursal posible se elige sola.
 */
trait SelectsFarmadocBranch
{
    #[Url(as: 'sucursal', except: '')]
    public string $branch = '';

    /** @var array{origin_name: string|null, branches: list<array<string, mixed>>, fetched_at: string|null, stale: bool, error: string|null}|null */
    private ?array $farmadocBranchList = null;

    /** @var array{id: int, name: string, code: string|null, city: string|null, state: string|null, inventory: bool, orders: bool}|false|null */
    private array|false|null $farmadocCurrentBranch = null;

    /**
     * FarmadocVisibleBranches::PURPOSE_INVENTORY o PURPOSE_ORDERS.
     */
    abstract protected function farmadocBranchPurpose(): string;

    /**
     * Se llama después de cambiar de sucursal (limpiar cachés de la página, recargar carrito, etc.).
     */
    abstract protected function farmadocBranchChanged(): void;

    /**
     * @return array{id: int, name: string, code: string|null, city: string|null, state: string|null, inventory: bool, orders: bool}|null
     */
    public function currentBranch(): ?array
    {
        if ($this->farmadocCurrentBranch === null) {
            $this->farmadocCurrentBranch = FarmadocVisibleBranches::find($this->farmadocBranchList()['branches'], $this->branch, $this->farmadocBranchPurpose()) ?? false;
        }

        return $this->farmadocCurrentBranch === false ? null : $this->farmadocCurrentBranch;
    }

    public function currentBranchId(): ?int
    {
        return $this->currentBranch()['id'] ?? null;
    }

    /**
     * @return array<int, string>
     */
    public function getBranchOptions(): array
    {
        return FarmadocVisibleBranches::options($this->farmadocBranchList()['branches'], $this->farmadocBranchPurpose());
    }

    /**
     * Por qué no hay sucursales para elegir (o null si las hay).
     */
    public function getBranchesProblem(): ?string
    {
        if ($this->getBranchOptions() !== []) {
            return null;
        }

        $error = $this->farmadocBranchList()['error'];

        if ($error !== null) {
            return 'No se pudo consultar las sucursales en Farmadoc: '.$error;
        }

        return $this->farmadocBranchPurpose() === FarmadocVisibleBranches::PURPOSE_ORDERS
            ? 'Farmadoc no tiene sucursales habilitadas para recibir pedidos de IntegraCorp. Pida al administrador de Farmadoc que las marque en la clave del API.'
            : 'Farmadoc no tiene sucursales visibles para IntegraCorp. Pida al administrador de Farmadoc que las marque en la clave del API.';
    }

    public function updatedBranch(): void
    {
        $this->farmadocCurrentBranch = null;

        if ($this->branch !== '' && $this->currentBranch() === null) {
            $this->branch = '';
            $this->farmadocCurrentBranch = null;

            Notification::make()
                ->title('Esa sucursal no está disponible')
                ->body('Farmadoc no la tiene habilitada para IntegraCorp. Elija otra de la lista.')
                ->warning()
                ->send();
        }

        session([$this->farmadocBranchSessionKey() => $this->branch]);
        $this->farmadocBranchChanged();
    }

    public function refreshBranches(): void
    {
        $this->farmadocBranchList = app(FarmadocBranchesClient::class)->list(refresh: true);
        $this->updatedBranch();
    }

    /**
     * Sucursal inicial: la de la URL, la recordada o la única posible; siempre una válida o ninguna.
     */
    protected function resolveInitialFarmadocBranch(): void
    {
        $options = $this->getBranchOptions();
        $candidate = $this->branch !== '' ? $this->branch : (string) session($this->farmadocBranchSessionKey(), '');
        $candidateId = FarmadocVisibleBranches::positiveInt($candidate);

        if ($candidateId === null || ! isset($options[$candidateId])) {
            $candidateId = count($options) === 1 ? (int) array_key_first($options) : null;
        }

        $this->branch = $candidateId !== null ? (string) $candidateId : '';
        $this->farmadocCurrentBranch = null;

        if ($this->branch !== '') {
            session([$this->farmadocBranchSessionKey() => $this->branch]);
        }
    }

    /**
     * @return array{origin_name: string|null, branches: list<array<string, mixed>>, fetched_at: string|null, stale: bool, error: string|null}
     */
    protected function farmadocBranchList(): array
    {
        return $this->farmadocBranchList ??= app(FarmadocBranchesClient::class)->list();
    }

    private function farmadocBranchSessionKey(): string
    {
        return 'farmadoc.branch.'.$this->farmadocBranchPurpose();
    }
}
