<x-filament-panels::page>
    {{-- Estilos propios: el panel usa el tema compilado de admin y estas clases no existirían sin recompilar. --}}
    <style>
        .fi-mg-layout { display: grid; gap: 1.25rem; grid-template-columns: minmax(0, 1fr); align-items: start; }
        @media (min-width: 1280px) { .fi-mg-layout { grid-template-columns: minmax(0, 1fr) 22rem; } }
        .fi-mg-cart { position: sticky; top: 5rem; border-radius: 1rem; background: #fff; box-shadow: 0 0 0 1px rgb(3 7 18 / .06), 0 8px 24px -12px rgb(3 7 18 / .18); overflow: hidden; }
        .dark .fi-mg-cart { background: rgb(17 24 39); box-shadow: 0 0 0 1px rgb(255 255 255 / .1); }
        .fi-mg-cart-head { display: flex; align-items: center; justify-content: space-between; gap: .5rem; padding: .875rem 1rem; border-bottom: 1px solid rgb(3 7 18 / .06); }
        .dark .fi-mg-cart-head { border-color: rgb(255 255 255 / .08); }
        .fi-mg-cart-title { font-weight: 600; font-size: .95rem; color: rgb(3 7 18); }
        .dark .fi-mg-cart-title { color: #fff; }
        .fi-mg-cart-sub { font-size: .75rem; color: rgb(107 114 128); }
        .fi-mg-link { font-size: .75rem; color: rgb(220 38 38); background: none; border: 0; cursor: pointer; }
        .fi-mg-cart-list { max-height: 50vh; overflow-y: auto; }
        .fi-mg-cart-line { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: .25rem .75rem; padding: .625rem 1rem; border-bottom: 1px solid rgb(3 7 18 / .05); }
        .dark .fi-mg-cart-line { border-color: rgb(255 255 255 / .06); }
        .fi-mg-cart-line.is-warn { background: rgb(255 251 235); }
        .dark .fi-mg-cart-line.is-warn { background: rgb(245 158 11 / .08); }
        .fi-mg-cart-name { font-size: .825rem; font-weight: 600; color: rgb(3 7 18); line-height: 1.25; }
        .dark .fi-mg-cart-name { color: #fff; }
        .fi-mg-cart-meta { font-size: .7rem; color: rgb(107 114 128); }
        .fi-mg-cart-meta .warn { color: rgb(180 83 9); font-weight: 600; }
        .dark .fi-mg-cart-meta .warn { color: rgb(252 211 77); }
        .fi-mg-cart-empty { padding: 2rem 1rem; text-align: center; font-size: .85rem; color: rgb(107 114 128); }
        .fi-mg-cart-foot { padding: .875rem 1rem; display: flex; flex-direction: column; gap: .625rem; background: rgb(249 250 251); }
        .dark .fi-mg-cart-foot { background: rgb(255 255 255 / .03); }
        .fi-mg-cart-totals { display: flex; justify-content: space-between; font-size: .8rem; color: rgb(75 85 99); }
        .dark .fi-mg-cart-totals { color: rgb(209 213 219); }
        .fi-mg-cart-totals strong { color: rgb(3 7 18); font-variant-numeric: tabular-nums; }
        .dark .fi-mg-cart-totals strong { color: #fff; }
        .fi-mg-stepper-cell { display: flex; flex: 1 1 auto; width: 100%; justify-content: center; padding: .5rem .75rem; }
        .fi-mg-stepper { display: inline-flex; align-items: center; border-radius: .625rem; box-shadow: 0 0 0 1px rgb(245 158 11 / .55); overflow: hidden; background: #fff; }
        .dark .fi-mg-stepper { background: rgb(17 24 39); }
        .fi-mg-stepper-btn { width: 2rem; height: 2.25rem; font-size: 1.1rem; font-weight: 600; color: rgb(180 83 9); background: rgb(255 251 235); border: 0; cursor: pointer; }
        .dark .fi-mg-stepper-btn { color: rgb(252 211 77); background: rgb(245 158 11 / .12); }
        .fi-mg-stepper-btn:hover { background: rgb(254 243 199); }
        .fi-mg-stepper-input { width: 3.5rem; height: 2.25rem; border: 0; text-align: center; font-weight: 600; font-variant-numeric: tabular-nums; background: transparent; color: inherit; -moz-appearance: textfield; }
        .fi-mg-stepper-input::-webkit-outer-spin-button, .fi-mg-stepper-input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
        .fi-mg-stepper-input:focus { outline: 2px solid rgb(245 158 11); outline-offset: -2px; }
        .fi-mg-add-btn { display: inline-flex; align-items: center; gap: .375rem; height: 2.25rem; padding: 0 .875rem; border-radius: .625rem; font-size: .8rem; font-weight: 600; color: rgb(180 83 9); background: rgb(255 251 235); box-shadow: 0 0 0 1px rgb(245 158 11 / .45); border: 0; cursor: pointer; }
        .dark .fi-mg-add-btn { color: rgb(252 211 77); background: rgb(245 158 11 / .1); }
        .fi-mg-add-btn:hover { background: rgb(254 243 199); }
        .fi-mg-row-in-cart > td { background-color: rgb(255 251 235); }
        .fi-mg-row-in-cart > td:first-child { box-shadow: inset 3px 0 0 rgb(245 158 11); }
        .dark .fi-mg-row-in-cart > td { background-color: rgb(245 158 11 / .08); }
        .fi-mg-alert { border-radius: .75rem; padding: .75rem 1rem; font-size: .875rem; background: rgb(255 251 235); color: rgb(146 64 14); box-shadow: 0 0 0 1px rgb(253 230 138); }
        .dark .fi-mg-alert { background: rgb(245 158 11 / .1); color: rgb(253 230 138); box-shadow: 0 0 0 1px rgb(245 158 11 / .3); }
        .fi-mg-review { display: flex; flex-direction: column; gap: .875rem; }
        .fi-mg-review-stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .5rem; }
        .fi-mg-review-stats > div { border-radius: .75rem; padding: .625rem .75rem; background: rgb(249 250 251); box-shadow: 0 0 0 1px rgb(3 7 18 / .05); }
        .dark .fi-mg-review-stats > div { background: rgb(255 255 255 / .04); }
        .fi-mg-review-stats span { display: block; font-size: .7rem; color: rgb(107 114 128); }
        .fi-mg-review-stats strong { font-size: 1.25rem; font-variant-numeric: tabular-nums; }
        .fi-mg-review-stats .is-warn strong { color: rgb(180 83 9); }
        .fi-mg-review-warn { margin: 0; font-size: .825rem; border-radius: .75rem; padding: .625rem .75rem; background: rgb(255 251 235); color: rgb(146 64 14); }
        .dark .fi-mg-review-warn { background: rgb(245 158 11 / .1); color: rgb(253 230 138); }
        .fi-mg-review-table { max-height: 45vh; overflow: auto; border-radius: .75rem; box-shadow: 0 0 0 1px rgb(3 7 18 / .08); }
        .fi-mg-review-table table { width: 100%; border-collapse: collapse; font-size: .825rem; }
        .fi-mg-review-table th { position: sticky; top: 0; text-align: left; padding: .5rem .75rem; font-size: .7rem; text-transform: uppercase; letter-spacing: .03em; color: rgb(107 114 128); background: rgb(249 250 251); }
        .dark .fi-mg-review-table th { background: rgb(31 41 55); }
        .fi-mg-review-table td { padding: .5rem .75rem; border-top: 1px solid rgb(3 7 18 / .05); }
        .fi-mg-review-table .num { text-align: right; font-variant-numeric: tabular-nums; }
        .fi-mg-review-table .strong { font-weight: 700; }
        .fi-mg-review-table .name { font-weight: 600; }
        .fi-mg-review-table .code { font-size: .7rem; color: rgb(107 114 128); font-family: ui-monospace, monospace; }
        .fi-mg-review-table tr.is-warn td { background: rgb(255 251 235); }
        .fi-mg-cart-manual-bar { padding: .625rem 1rem; border-bottom: 1px solid rgb(3 7 18 / .06); display: flex; flex-direction: column; gap: .375rem; }
        .dark .fi-mg-cart-manual-bar { border-color: rgb(255 255 255 / .08); }
        .fi-mg-cart-manual-hint { font-size: .7rem; color: rgb(107 114 128); }
        .fi-mg-badge-manual { display: inline-block; margin-right: .25rem; padding: 0 .375rem; border-radius: 999px; font-size: .65rem; font-weight: 700; letter-spacing: .02em; color: rgb(67 56 202); background: rgb(224 231 255); }
        .dark .fi-mg-badge-manual { color: rgb(199 210 254); background: rgb(99 102 241 / .2); }
        .fi-mg-cart-line.is-manual { background: rgb(238 242 255 / .6); }
        .dark .fi-mg-cart-line.is-manual { background: rgb(99 102 241 / .07); }
        .fi-mg-review-table tr.is-manual td { background: rgb(238 242 255 / .6); }
        .dark .fi-mg-review-table tr.is-manual td { background: rgb(99 102 241 / .07); }
        .dark .fi-mg-review-table tr.is-warn td { background: rgb(245 158 11 / .08); }
    </style>

    @include('filament.operations.pages.partials.farmadoc-branch-picker', [
        'label' => 'Sucursal destino',
        'hint' => 'Cada sucursal guarda su propio pedido mientras lo arma.',
    ])

    @if (($loadedShortages = $this->getLoadedShortagesCount()) > 0)
        <div class="fi-mg-alert" role="status">
            {{ $loadedShortages === 1 ? '1 falla de inventario está' : $loadedShortages.' fallas de inventario están' }} en este pedido. Al enviarlo quedan ligadas a él; si quita su línea, la falla vuelve a quedar libre.
        </div>
    @endif

    @if ($notice = $this->getCatalogNotice())
        <div class="fi-mg-alert" role="status">{{ $notice }}</div>
    @endif

    <div class="fi-mg-layout">
        <div class="min-w-0">
            {{ $this->table }}
        </div>

        @php($lines = $this->getCartLines())
        @php($summary = $this->getCartSummary())
        <aside class="fi-mg-cart" aria-label="Pedido en curso">
            <div class="fi-mg-cart-head">
                <div>
                    <div class="fi-mg-cart-title">{{ $this->getBranchName() !== null ? 'Pedido para '.$this->getBranchName() : 'Pedido' }}</div>
                    <div class="fi-mg-cart-sub">Se guarda solo mientras lo arma</div>
                </div>
                @if ($lines !== [])
                    <button type="button" class="fi-mg-link" wire:click="clearCart" wire:confirm="¿Vaciar el pedido?">Vaciar</button>
                @endif
            </div>

            @if ($this->currentBranch() !== null)
                <div class="fi-mg-cart-manual-bar">
                    {{ $this->addManualAction }}
                    <span class="fi-mg-cart-manual-hint">¿No está en el catálogo? Escríbalo a mano: va en el pedido, pero no en el traslado.</span>
                </div>
            @endif

            @if ($this->currentBranch() === null)
                <div class="fi-mg-cart-empty">
                    Elija la <strong>sucursal destino</strong> para empezar el pedido.
                </div>
            @elseif ($lines === [] && $this->manualItems === [])
                <div class="fi-mg-cart-empty">
                    Busque un producto y pulse <strong>Agregar</strong>.<br>Puede ajustar la cantidad aquí o en la tabla.
                </div>
            @else
                <div class="fi-mg-cart-list">
                    @foreach ($lines as $line)
                        <div class="fi-mg-cart-line {{ $line['without_stock'] ? 'is-warn' : '' }}" wire:key="cart-{{ $line['product_id'] }}">
                            <div class="min-w-0">
                                <div class="fi-mg-cart-name">{{ $line['name'] }}</div>
                                <div class="fi-mg-cart-meta">
                                    @if ($line['missing'])
                                        <span class="warn">Ya no está en el catálogo: quítelo</span>
                                    @elseif ($line['origin_available'] <= 0)
                                        <span class="warn">Sin existencia en Las Delicias</span>
                                    @elseif ($line['without_stock'])
                                        <span class="warn">Solo hay {{ $this->formatQuantity($line['origin_available']) }} en Las Delicias</span>
                                    @else
                                        Disponible: {{ $this->formatQuantity($line['origin_available']) }}
                                    @endif
                                    · En sucursal: {{ $this->formatQuantity($line['destination_quantity']) }}
                                </div>
                            </div>
                            <div class="flex items-center gap-1">
                                <div class="fi-mg-stepper" role="group" aria-label="Cantidad de {{ $line['name'] }}">
                                    <button type="button" class="fi-mg-stepper-btn" wire:click="decrement({{ $line['product_id'] }})" wire:loading.attr="disabled" aria-label="Restar uno">−</button>
                                    <input type="number" min="0" max="{{ \App\Support\Farmadoc\FarmadocMeneGrandeCatalog::MAX_QUANTITY }}" step="1" inputmode="numeric"
                                        class="fi-mg-stepper-input" value="{{ $line['quantity'] }}"
                                        wire:change="setQuantity({{ $line['product_id'] }}, $event.target.value)"
                                        x-on:keydown.enter.prevent="$event.target.blur()" aria-label="Cantidad">
                                    <button type="button" class="fi-mg-stepper-btn" wire:click="addToCart({{ $line['product_id'] }})" wire:loading.attr="disabled" aria-label="Sumar uno">+</button>
                                </div>
                                <button type="button" class="fi-mg-link" wire:click="removeFromCart({{ $line['product_id'] }})" aria-label="Quitar {{ $line['name'] }}">
                                    <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4" />
                                </button>
                            </div>
                        </div>
                    @endforeach

                    @foreach ($this->manualItems as $manual)
                        <div class="fi-mg-cart-line is-manual" wire:key="manual-{{ $manual['key'] }}">
                            <div class="min-w-0">
                                <div class="fi-mg-cart-name"><span class="fi-mg-badge-manual">MANUAL</span>{{ $this->manualTitle($manual) }}</div>
                                <div class="fi-mg-cart-meta">{{ $this->manualLabel($manual) }} · No catalogado: no va en el traslado</div>
                            </div>
                            <div class="flex items-center gap-1">
                                <div class="fi-mg-stepper" role="group" aria-label="Cantidad de {{ $this->manualTitle($manual) }}">
                                    <input type="number" min="0" max="{{ \App\Support\Farmadoc\FarmadocMeneGrandeCatalog::MAX_QUANTITY }}" step="1" inputmode="numeric"
                                        class="fi-mg-stepper-input" value="{{ $manual['quantity'] }}"
                                        wire:change="setManualQuantity('{{ $manual['key'] }}', $event.target.value)"
                                        x-on:keydown.enter.prevent="$event.target.blur()" aria-label="Cantidad">
                                </div>
                                <button type="button" class="fi-mg-link" wire:click="removeManual('{{ $manual['key'] }}')" aria-label="Quitar {{ $this->manualTitle($manual) }}">
                                    <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4" />
                                </button>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="fi-mg-cart-foot">
                <div class="fi-mg-cart-totals"><span>Productos</span><strong>{{ $summary['lines'] }}</strong></div>
                <div class="fi-mg-cart-totals"><span>Unidades</span><strong>{{ number_format($summary['units'], 0, ',', '.') }}</strong></div>
                @if ($summary['without_stock'] > 0)
                    <div class="fi-mg-cart-totals"><span>Sin existencia suficiente</span><strong style="color: rgb(180 83 9)">{{ $summary['without_stock'] }}</strong></div>
                @endif
                @if ($summary['manual'] > 0)
                    <div class="fi-mg-cart-totals"><span>No catalogados (manuales)</span><strong>{{ $summary['manual'] }}</strong></div>
                @endif
                @if ($lines === [] && $this->manualItems !== [])
                    <div class="fi-mg-cart-manual-hint">Solo no catalogados: Farmadoc no arma traslado, los gestiona aparte y marca el pedido como atendido.</div>
                @endif
                {{ $this->sendAction }}
            </div>
        </aside>
    </div>
</x-filament-panels::page>
