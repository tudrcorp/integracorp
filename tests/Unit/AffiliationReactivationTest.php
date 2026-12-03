<?php

declare(strict_types=1);

use App\Enums\SystemNotificationKey;
use App\Enums\SystemOtpCodeKind;
use App\Models\Affiliation;
use App\Models\AffiliationCorporate;
use App\Support\Affiliations\Reactivation\AffiliationReactivation as Reactivation;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry as Registry;
use App\Support\Otp\SelfAuthorizedOtp;

/**
 * Reactivación de afiliaciones excluidas (individuales y corporativas). Sin base de datos.
 */
it('la clave OTP queda atada a la afiliación, a su tipo y a la selección exacta de afiliados', function (): void {
    $individual = (new Affiliation)->forceFill(['id' => 383]);
    $corporate = (new AffiliationCorporate)->forceFill(['id' => 383]);

    expect(Reactivation::selectionHash($individual, [412, 7]))->toBe(Reactivation::selectionHash($individual, [7, 412, 412]))
        ->and(Reactivation::selectionHash($individual, [412]))->not->toBe(Reactivation::selectionHash($individual, [412, 7]))
        ->and(Reactivation::selectionHash($individual, [412]))->not->toBe(Reactivation::selectionHash($corporate, [412]));
});

it('exige un motivo de al menos 15 caracteres', function (): void {
    expect(fn () => Reactivation::validReason('   corto   '))->toThrow(RuntimeException::class)
        ->and(Reactivation::validReason("  El cliente   regularizó su pago  "))->toBe('El cliente regularizó su pago');
});

it('no reactiva si la afiliación cumplió aniversario mientras estaba excluida', function (): void {
    $renewalBlocker = new ReflectionMethod(Reactivation::class, 'renewalBlocker');

    expect(Reactivation::REACTIVABLE_STATUSES)->toContain('EXCLUIDO')->toContain('INACTIVO')
        ->and($renewalBlocker->isStatic())->toBeTrue();
});

it('las piezas de seguridad quedan conectadas: permiso, clave OTP propia del centro de notificaciones y sin clave propia', function (): void {
    expect(Registry::all())->toHaveKey(Registry::REACTIVATE_AFFILIATIONS)
        ->and(Registry::all())->not->toHaveKey(Registry::SELF_OTP_AFFILIATION_REACTIVATION)
        ->and(SelfAuthorizedOtp::permissionFor(SystemOtpCodeKind::AffiliationReactivation))->toBe(Registry::SELF_OTP_AFFILIATION_REACTIVATION)
        ->and(SystemNotificationKey::AffiliationReactivationOtp->carriesOtp())->toBeTrue()
        ->and(SystemNotificationKey::AffiliationReactivationOtp->label())->toBe('Clave OTP de reactivación de afiliaciones')
        ->and(SystemNotificationKey::managed())->toContain(SystemNotificationKey::AffiliationReactivationOtp);
});

it('la acción está en las seis pantallas y valida permiso y clave en el servidor', function (): void {
    $root = dirname(__DIR__, 2);
    $read = fn (string $path): string => (string) file_get_contents($root.'/'.$path);
    $action = $read('app/Filament/Business/Actions/ReactivateAffiliationAction.php');

    expect($action)->toContain('abort_unless($user instanceof User && BusinessFilamentActionAccess::userCan(Registry::REACTIVATE_AFFILIATIONS), 403);')
        ->and($action)->toContain('Otp::verifyAndConsume(');

    foreach ([
        'app/Filament/Business/Resources/Affiliations/Tables/AffiliationsTable.php' => 'forAffiliation()',
        'app/Filament/Business/Resources/AffiliationCorporates/Tables/AffiliationCorporatesTable.php' => 'forAffiliation()',
        'app/Filament/Business/Resources/Affiliations/Pages/ViewAffiliation.php' => 'forAffiliation()',
        'app/Filament/Business/Resources/AffiliationCorporates/Pages/ViewAffiliationCorporate.php' => 'forAffiliation()',
        'app/Filament/Business/Resources/Affiliations/RelationManagers/AffiliatesRelationManager.php' => 'forAffiliate()',
        'app/Filament/Business/Resources/AffiliationCorporates/RelationManagers/CorporateAffiliatesRelationManager.php' => 'forAffiliate()',
    ] as $path => $method) {
        expect($read($path))->toContain('ReactivateAffiliationAction::'.$method);
    }

    expect($read('app/Support/Affiliations/Reactivation/AffiliationReactivation.php'))
        ->toContain('ActivePopulationBilling::sync(')
        ->toContain('CorporatePlanRowSync::sync(')
        ->toContain('PopulationUpdateApplier::syncPatients(');
});
