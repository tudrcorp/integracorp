@php
    $record = $getRecord();
    $productId = (int) ($record['product_id'] ?? 0);
    $quantity = (int) ($record['cart_quantity'] ?? 0);
@endphp

<div class="fi-mg-stepper-cell" wire:key="mg-stepper-{{ $productId }}-{{ $quantity }}">
    @if ($quantity > 0)
        <div class="fi-mg-stepper" role="group" aria-label="Cantidad pedida">
            <button type="button" class="fi-mg-stepper-btn" wire:click="decrement({{ $productId }})" wire:loading.attr="disabled" aria-label="Restar uno">−</button>
            <input
                type="number"
                min="0"
                max="{{ \App\Support\Farmadoc\FarmadocMeneGrandeCatalog::MAX_QUANTITY }}"
                step="1"
                inputmode="numeric"
                class="fi-mg-stepper-input"
                value="{{ $quantity }}"
                wire:change="setQuantity({{ $productId }}, $event.target.value)"
                x-on:keydown.enter.prevent="$event.target.blur()"
                aria-label="Cantidad"
            >
            <button type="button" class="fi-mg-stepper-btn" wire:click="addToCart({{ $productId }})" wire:loading.attr="disabled" aria-label="Sumar uno">+</button>
        </div>
    @else
        <button type="button" class="fi-mg-add-btn" wire:click="addToCart({{ $productId }})" wire:loading.attr="disabled">
            <x-filament::icon icon="heroicon-m-plus" class="h-4 w-4" />
            Agregar
        </button>
    @endif
</div>
