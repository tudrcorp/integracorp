<?php

declare(strict_types=1);

/*
 * Selector de emojis de la bandeja (23/12/2026): mismo catálogo y vista que la Bandeja WhatsApp de Farmadoc.
 * Solo lee el código: no arranca la aplicación ni toca la base.
 */
it('la bandeja tiene el botón de emojis con su atajo E y el catálogo se carga una sola vez por página', function (): void {
    $root = dirname(__DIR__, 2);
    $page = (string) file_get_contents($root.'/resources/views/filament/crm/pages/atencion-whatsapp.blade.php');
    $picker = (string) file_get_contents($root.'/resources/views/filament/crm/partials/emoji-picker.blade.php');

    expect($page)->toContain("@include('filament.crm.partials.emoji-picker'")
        ->and($page)->toContain("key === 'e'")
        ->and($page)->toContain('E emojis')
        ->and($picker)->toContain('@assets')
        ->and($picker)->toContain('js/tdg-emojis.js')
        ->and($picker)->toContain('setRangeText')
        ->and($picker)->toContain("new Event('input'");
});

it('el catálogo trae las categorías en español y sin emojis repetidos por categoría', function (): void {
    $catalog = (string) file_get_contents(dirname(__DIR__, 2).'/public/js/tdg-emojis.js');

    foreach (['atencion', 'caras', 'manos', 'salud', 'entrega', 'simbolos'] as $key) {
        expect($catalog)->toContain("key: '".$key."'");
    }

    preg_match_all("/\\{ key: '([a-z]+)'.*?\\] \\},/s", $catalog, $groups);

    foreach ($groups[0] as $group) {
        preg_match_all("/\\['([^']+)', '/u", $group, $emojis);
        expect(count($emojis[1]))->toBe(count(array_unique($emojis[1])));
    }

    expect(count($groups[0]))->toBe(6);
});
