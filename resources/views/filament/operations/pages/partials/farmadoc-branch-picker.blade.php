{{-- Selector de sucursal de Farmadoc. Espera: $label (texto del campo) y $hint (ayuda bajo el campo). --}}
<style>
    .fi-fb-bar { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1rem; border-radius: .875rem; padding: .75rem 1rem; background: #fff; box-shadow: 0 0 0 1px rgb(3 7 18 / .06); }
    .dark .fi-fb-bar { background: rgb(17 24 39); box-shadow: 0 0 0 1px rgb(255 255 255 / .1); }
    .fi-fb-bar.is-empty { box-shadow: 0 0 0 2px rgb(245 158 11 / .6); }
    .fi-fb-icon { display: inline-flex; align-items: center; justify-content: center; width: 2.25rem; height: 2.25rem; border-radius: .625rem; background: rgb(255 251 235); color: rgb(180 83 9); flex: none; }
    .dark .fi-fb-icon { background: rgb(245 158 11 / .12); color: rgb(252 211 77); }
    .fi-fb-text { min-width: 12rem; flex: 1 1 14rem; }
    .fi-fb-label { display: block; font-size: .8rem; font-weight: 600; color: rgb(3 7 18); }
    .dark .fi-fb-label { color: #fff; }
    .fi-fb-hint { font-size: .75rem; color: rgb(107 114 128); }
    .fi-fb-select { flex: 1 1 18rem; max-width: 28rem; }
    .fi-fb-problem { border-radius: .75rem; padding: .75rem 1rem; font-size: .875rem; background: rgb(255 241 242); color: rgb(159 18 57); box-shadow: 0 0 0 1px rgb(254 205 211); display: flex; flex-wrap: wrap; gap: .5rem 1rem; align-items: center; justify-content: space-between; }
    .dark .fi-fb-problem { background: rgb(244 63 94 / .1); color: rgb(254 205 211); box-shadow: 0 0 0 1px rgb(244 63 94 / .3); }
    .fi-fb-retry { font-size: .8rem; font-weight: 600; text-decoration: underline; background: none; border: 0; color: inherit; cursor: pointer; }
</style>

@if ($problem = $this->getBranchesProblem())
    <div class="fi-fb-problem" role="alert">
        <span>{{ $problem }}</span>
        <button type="button" class="fi-fb-retry" wire:click="refreshBranches" wire:loading.attr="disabled" wire:target="refreshBranches">Volver a consultar</button>
    </div>
@else
    @php($options = $this->getBranchOptions())
    <div @class(['fi-fb-bar', 'is-empty' => $this->currentBranch() === null])>
        <span class="fi-fb-icon" aria-hidden="true">
            <x-filament::icon icon="heroicon-o-building-storefront" class="h-5 w-5" />
        </span>
        <div class="fi-fb-text">
            <label for="farmadoc-branch" class="fi-fb-label">{{ $label }}</label>
            <span class="fi-fb-hint">{{ $this->currentBranch() === null ? 'Elija una sucursal para continuar.' : $hint }}</span>
        </div>
        <div class="fi-fb-select">
            <x-filament::input.wrapper>
                <x-filament::input.select id="farmadoc-branch" wire:model.live="branch" wire:loading.attr="disabled" wire:target="branch">
                    @if ($this->currentBranch() === null)
                        <option value="">Elija una sucursal…</option>
                    @endif
                    @foreach ($options as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>
        <x-filament::loading-indicator class="h-5 w-5 text-gray-400" wire:loading wire:target="branch" />
    </div>
@endif
