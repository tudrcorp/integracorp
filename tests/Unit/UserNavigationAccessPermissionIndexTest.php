<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\User;
use App\Support\Filament\UserNavigationAccess;
use Illuminate\Database\Eloquent\Collection;

/**
 * Los permisos del usuario se indexan una vez por instancia (las tablas preguntan cientos de
 * veces por petición). El resultado debe ser el mismo de recorrer la lista, y el índice se rehace
 * si la relación de permisos cambia.
 */
function permissionIndexUser(array $permissions): User
{
    $user = new User(['departament' => ['OPERACIONES']]);
    $user->setRelation('permissions', new Collection(array_map(
        fn (array $data): Permission => new Permission($data),
        $permissions,
    )));

    return $user;
}

it('responde igual que recorrer la lista de permisos', function (): void {
    $user = permissionIndexUser([['module' => 'operaciones', 'slug' => 'registrar-numero-factura-medicamentos']]);

    expect(UserNavigationAccess::userHasAnyPermissionSlug($user, 'OPERACIONES', ['registrar-numero-factura-medicamentos']))->toBeTrue()
        ->and(UserNavigationAccess::userHasAnyPermissionSlug($user, 'NEGOCIOS', ['registrar-numero-factura-medicamentos']))->toBeFalse()
        ->and(UserNavigationAccess::userHasAnyPermissionSlug($user, 'OPERACIONES', ['anular-factura-medicamentos']))->toBeFalse();
});

it('rehace el índice cuando cambian los permisos del usuario', function (): void {
    $user = permissionIndexUser([]);

    expect(UserNavigationAccess::userHasAnyPermissionSlug($user, 'OPERACIONES', ['anular-factura-medicamentos']))->toBeFalse();

    $user->setRelation('permissions', new Collection([new Permission(['module' => 'OPERACIONES', 'slug' => 'anular-factura-medicamentos'])]));

    expect(UserNavigationAccess::userHasAnyPermissionSlug($user, 'OPERACIONES', ['anular-factura-medicamentos']))->toBeTrue();
});
