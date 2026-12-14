<?php

use App\Support\Affiliations\Certificates\CarnetContacts;

it('usa los contactos de siempre cuando la afiliación no tiene propios', function () {
    expect(CarnetContacts::resolve(null))->toBe(CarnetContacts::DEFAULTS)
        ->and(CarnetContacts::resolve(''))->toBe(CarnetContacts::DEFAULTS)
        ->and(CarnetContacts::resolve(['medichat' => '   ']))->toBe(CarnetContacts::DEFAULTS);
});

it('pone los contactos guardados encima de los de siempre, también desde JSON', function () {
    $stored = json_encode(['medichat' => ' +58 412-555  11 22 ', 'email' => 'carnet@tudrencasa.com']);

    expect(CarnetContacts::resolve($stored))->toBe([
        'medichat' => '+58 412-555 11 22',
        'coordination' => CarnetContacts::DEFAULTS['coordination'],
        'email' => 'carnet@tudrencasa.com',
    ]);
});

it('guarda null en la afiliación si coinciden con los de siempre', function () {
    expect(CarnetContacts::forStorage(CarnetContacts::DEFAULTS))->toBeNull()
        ->and(CarnetContacts::forStorage(['coordination' => '+58 416 777 8899']))->toBe([
            'medichat' => CarnetContacts::DEFAULTS['medichat'],
            'coordination' => '+58 416 777 8899',
            'email' => CarnetContacts::DEFAULTS['email'],
        ]);
});

it('rechaza teléfonos y correos inválidos con mensajes en español', function () {
    expect(CarnetContacts::errors(CarnetContacts::DEFAULTS))->toBe([])
        ->and(CarnetContacts::errors(['medichat' => '(0212) 555-1122']))->toBe([])
        ->and(CarnetContacts::errors(['medichat' => 'abc']))->toHaveCount(1)
        ->and(CarnetContacts::errors(['coordination' => '+58 <b>424</b>']))->toHaveCount(1)
        ->and(CarnetContacts::errors(['email' => 'no-es-correo']))->toBe(['El correo del carnet no es válido.'])
        ->and(CarnetContacts::errors(['medichat' => '1', 'coordination' => 'x', 'email' => 'y']))->toHaveCount(3);
});

it('el carnet y su guía imprimen los contactos de la emisión, no números fijos', function () {
    $back = file_get_contents(__DIR__.'/../../resources/views/documents/affiliation-certificate/partials/carnet-back.blade.php');
    $guide = file_get_contents(__DIR__.'/../../resources/views/documents/affiliation-certificate/partials/carnet-guide.blade.php');

    expect($back)->toContain("\$data['carnetContacts']")
        ->toContain("\$contacts['medichat']")
        ->toContain("\$contacts['coordination']")
        ->toContain("{{ \$contacts['email'] }}")
        ->not->toContain('+58 414-200 92 29')
        ->not->toContain('24h@tudrencasa.com')
        ->and($guide)->toContain("e((\$data['carnetContacts']")
        ->not->toContain('+58 414-200 92 29');
});

it('los dos generadores muestran la sección y envían los contactos al emitir', function (string $page, string $method) {
    $source = file_get_contents(__DIR__.'/../../app/Filament/Business/Resources/'.$page);

    expect($source)->toContain('CarnetContacts::formSection(')
        ->toContain("'carnet_contacts' => CarnetContacts::forAffiliation(")
        ->toContain("\$set('carnet_contacts', CarnetContacts::forAffiliation(")
        ->toContain($method)
        ->toContain("(array) (\$data['carnet_contacts'] ?? [])");
})->with([
    'individual' => ['Affiliations/Pages/CertificateGenerator.php', '->issueIndividual('],
    'corporativo' => ['AffiliationCorporates/Pages/CorporateCertificateGenerator.php', '->issueCorporate('],
]);

it('la emisión guarda la foto de los contactos y la recuerda en la afiliación', function () {
    $service = file_get_contents(__DIR__.'/../../app/Services/AffiliationCertificateGeneratorService.php');
    $data = file_get_contents(__DIR__.'/../../app/Support/Affiliations/Certificates/CertificateDocumentData.php');

    expect(substr_count($service, '...CarnetContacts::issueColumn($contacts)'))->toBe(2)
        ->and(substr_count($service, 'CarnetContacts::rememberOn($affiliation, $contacts)'))->toBe(2)
        ->and($data)->toContain("'carnetContacts' => CarnetContacts::resolve(\$issue->getAttribute('carnet_contacts'))");
});
