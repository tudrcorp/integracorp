<?php

namespace App\Support\Filament;

/**
 * Spinner en la pestaña de una lista mientras Livewire carga sus registros.
 *
 * La pestaña pulsada recibe `data-tab-loading`; el estilo de la vista
 * `filament.hooks.tab-loading-indicator` cambia su ícono por un spinner y el
 * atributo se quita al terminar la petición (bien o con error).
 */
final class TabLoadingIndicator
{
    public const ATTRIBUTE = 'data-tab-loading';

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'x-data' => '{}',
            'x-on:click' => "\$el.setAttribute('".self::ATTRIBUTE."', ''); \$el.setAttribute('aria-busy', 'true')",
        ];
    }
}
