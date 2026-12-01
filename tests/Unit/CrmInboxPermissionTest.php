<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\User;
use App\Support\CrmInbox\CrmInboxColleagues;
use App\Support\CrmInbox\CrmIncomingAlerts;
use App\Support\Filament\DepartmentNavigationPermissionRegistry;
use App\Support\Filament\UserNavigationAccess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

uses(Tests\TestCase::class);

/**
 * «Atención WhatsApp» solo la abre quien tiene el permiso que asigna el SUPERADMIN.
 * Escribe dentro de una transacción que siempre se revierte.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    CrmIncomingAlerts::forgetMemo();

    $this->user = function (array $departments, int $id, array $permissions = []): User {
        $user = (new User)->forceFill(['name' => 'Analista Prueba', 'email' => 'qa@tudrencasa.com', 'status' => 'ACTIVO', 'departament' => $departments]);
        $user->id = $id;
        $user->syncOriginal();
        $user->setRelation('permissions', new Collection(array_map(
            fn (array $pair): Permission => (new Permission)->forceFill(['module' => $pair[0], 'slug' => $pair[1]]),
            $permissions,
        )));

        return $user;
    };
});

afterEach(function (): void {
    CrmIncomingAlerts::forgetMemo();
    DB::rollBack();
});

it('las tres bandejas exigen el permiso atencion-whatsapp de su módulo', function (): void {
    foreach ([
        App\Filament\Business\Pages\AtencionWhatsapp::class => 'NEGOCIOS',
        App\Filament\Operations\Pages\AtencionWhatsapp::class => 'OPERACIONES',
        App\Filament\Administration\Pages\AtencionWhatsapp::class => 'ADMINISTRACION',
    ] as $page => $module) {
        expect(DepartmentNavigationPermissionRegistry::slugsFor($page))->toBe(['atencion-whatsapp'])
            ->and(DepartmentNavigationPermissionRegistry::moduleFor($page))->toBe($module)
            ->and(DepartmentNavigationPermissionRegistry::isManagedOutsideNavigationPermissions($page))->toBeFalse();
    }

    expect(UserNavigationAccess::defaultPermissionSlugsForModule('NEGOCIOS'))->not->toContain('atencion-whatsapp');
});

it('el departamento ya no basta: sin el permiso no ve la bandeja ni recibe avisos', function (): void {
    $plain = ($this->user)(['NEGOCIOS'], 930000001, [['NEGOCIOS', 'agentes']]);

    expect(UserNavigationAccess::canAccessMenuItem($plain, 'NEGOCIOS', ['atencion-whatsapp']))->toBeFalse()
        ->and(CrmIncomingAlerts::panelsFor($plain))->toBe([]);
});

it('con el permiso de un módulo ve solo la bandeja de ese panel', function (): void {
    $user = ($this->user)(['NEGOCIOS', 'OPERACIONES'], 930000002, [['OPERACIONES', 'atencion-whatsapp']]);

    expect(CrmIncomingAlerts::panelsFor($user))->toBe(['operations'])
        ->and(UserNavigationAccess::canAccessMenuItem($user, 'NEGOCIOS', ['atencion-whatsapp']))->toBeFalse();
});

it('el formulario de usuario ofrece «Atención WhatsApp» en cada módulo para que el SUPERADMIN lo asigne', function (): void {
    foreach (['NEGOCIOS', 'OPERACIONES', 'ADMINISTRACION'] as $module) {
        $slugs = App\Support\Filament\UserFormPermissionOptions::filterAssignable(
            Permission::query()->where('module', $module)->where('slug', 'like', '%atencion%whatsapp%')->get()
        )->pluck('slug')->all();

        expect($slugs)->toContain('atencion-whatsapp');
    }
});

it('el SUPERADMIN entra a las tres sin asignarse nada', function (): void {
    $admin = ($this->user)(['SUPERADMIN', 'NEGOCIOS', 'OPERACIONES', 'ADMINISTRACION'], 930000004);

    expect(CrmIncomingAlerts::panelsFor($admin))->toBe(['business', 'operations', 'administration']);
});

it('solo se puede pasar o asignar un caso, y avisar, a compañeros con el permiso', function (): void {
    $permission = (int) Permission::query()->where('module', 'NEGOCIOS')->where('slug', 'atencion-whatsapp')->value('id');

    if ($permission === 0) {
        $permission = (int) Permission::query()->insertGetId(['slug' => 'atencion-whatsapp', 'module' => 'NEGOCIOS', 'name' => 'Atención WhatsApp', 'created_by' => 'test', 'updated_by' => 'test', 'created_at' => now(), 'updated_at' => now()]);
    }

    $row = fn (string $name, string $email, array $departments): int => (int) DB::table('users')->insertGetId([
        'name' => $name,
        'email' => $email,
        'password' => bcrypt('x'),
        'status' => 'ACTIVO',
        'departament' => json_encode($departments),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $with = $row('AAAA Prueba Con Permiso', 'aaaa.con.permiso@tudrencasa.com', ['NEGOCIOS']);
    $without = $row('AAAA Prueba Sin Permiso', 'aaaa.sin.permiso@tudrencasa.com', ['NEGOCIOS']);
    $admin = $row('AAAA Prueba Superadmin', 'aaaa.superadmin@tudrencasa.com', ['NEGOCIOS', 'SUPERADMIN']);
    DB::table('user_permissions')->insert(['user_id' => $with, 'permission_id' => $permission, 'created_at' => now(), 'updated_at' => now()]);

    $ids = array_column(CrmInboxColleagues::forArea('comercial'), 'id');

    expect($ids)->toContain($with, $admin)
        ->and($ids)->not->toContain($without)
        ->and(CrmInboxColleagues::nameInArea('comercial', $without))->toBeNull()
        ->and(CrmInboxColleagues::nameInArea('comercial', $with))->toBe('AAAA Prueba Con Permiso');

    $envelope = (new App\Models\CrmHandoffEnvelope)->forceFill(['area' => 'comercial']);

    expect(App\Support\CrmInbox\CrmInboxAlerts::recipients($envelope, $without, 'relay')->all())->toBe([])
        ->and(App\Support\CrmInbox\CrmInboxAlerts::recipients($envelope, $with, 'relay')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all())->toBe([$with])
        ->and(App\Support\CrmInbox\CrmInboxAlerts::recipients($envelope, $admin, 'relay')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all())->toBe([$admin]);
});
