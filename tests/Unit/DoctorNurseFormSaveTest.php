<?php

declare(strict_types=1);

use App\Filament\Operations\Resources\DoctorNurses\Pages\EditDoctorNurse;
use App\Filament\Operations\Resources\DoctorNurses\Schemas\DoctorNurseForm;
use App\Models\DoctorNurse;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(Tests\TestCase::class);

/*
 * «Guardar» en la edición de un proveedor natural no hacía nada (16/12/2026): los datos importados
 * no pasaban la validación (estatus antiguos, «correo;», teléfonos largos, RIF vacío) y el error
 * quedaba en una pestaña cerrada, sin aviso. Escribe en doctor_nurses: transacción revertida.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    Filament::setCurrentPanel('operations');

    $this->actingAs(User::factory()->make([
        'id' => 999_794,
        'name' => 'Analista Proveedores Pest',
        'email' => 'analista.proveedores.pest@tudrencasa.com',
        'status' => 'ACTIVO',
        'departament' => ['SUPERADMIN', 'OPERACIONES'],
    ]));
});

afterEach(function (): void {
    DB::rollBack();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function dnfProvider(array $attributes): DoctorNurse
{
    $base = DoctorNurse::query()->orderBy('id')->first();

    if (! $base instanceof DoctorNurse) {
        test()->markTestSkipped('No hay proveedores naturales para copiar.');
    }

    $provider = $base->replicate();
    $provider->forceFill(['name' => 'PROVEEDOR PEST '.strtoupper(substr(md5(uniqid('', true)), 0, 6)), ...$attributes])->save();

    return $provider;
}

it('los mensajes de validación salen en español en todo el sistema', function (): void {
    expect(__('validation.required', ['attribute' => 'RIF']))->toBe('El campo RIF es obligatorio.')
        ->and(__('validation.email', ['attribute' => 'correo']))->toBe('El campo correo debe ser un correo electrónico válido.')
        ->and(__('validation.max.string', ['attribute' => 'teléfono', 'max' => 30]))->toBe('El campo teléfono no debe tener más de 30 caracteres.');
});

it('conserva el estatus anterior, limpia el correo y acepta teléfonos largos', function (): void {
    $provider = dnfProvider([
        'rif' => 'V-12345678',
        'status_convenio' => 'General',
        'status_sistema' => null,
        'correo_principal' => ' proveedor.pest@gmail.com; ',
        'local_phone' => '2122761984 / 2122767340 / 2127085179 / 2127933472',
    ]);

    Livewire::test(EditDoctorNurse::class, ['record' => $provider->getKey()])
        ->assertSet('data.correo_principal', 'proveedor.pest@gmail.com')
        ->call('save')
        ->assertHasNoErrors()
        ->assertNotified('Proveedor natural actualizado');

    expect($provider->refresh()->only(['status_convenio', 'correo_principal', 'local_phone']))->toBe([
        'status_convenio' => 'General',
        'correo_principal' => 'proveedor.pest@gmail.com',
        'local_phone' => '2122761984 / 2122767340 / 2127085179 / 2127933472',
    ])
        ->and(DoctorNurseForm::statusOptions('General'))->toHaveKey('General')
        ->and(DoctorNurseForm::statusOptions('ACTIVO'))->toBe(DoctorNurseForm::STATUS_OPTIONS);
});

it('sin RIF o con varios correos no guarda y avisa qué falta y en qué pestaña', function (): void {
    $provider = dnfProvider(['rif' => null, 'status_convenio' => 'ACTIVO', 'correo_principal' => "uno@gmail.com;\ndos@gmail.com"]);

    Livewire::test(EditDoctorNurse::class, ['record' => $provider->getKey()])
        ->call('save')
        ->assertHasErrors(['data.rif', 'data.correo_principal'])
        ->assertNotified('No se guardó: revise los datos');

    expect($provider->refresh()->rif)->toBeNull()
        ->and(DoctorNurseForm::tabForField('data.rif'))->toBe('Datos principales')
        ->and(DoctorNurseForm::tabForField('data.status_convenio'))->toBe('Ubicación y operación')
        ->and(DoctorNurseForm::tabForField('data.correo_principal'))->toBe('Contacto y condiciones')
        ->and(DoctorNurseForm::tabForField('data.equip_diag_oximeter'))->toBe('Equipamiento')
        ->and(DoctorNurseForm::tabForField('data.local_beneficiary_name'))->toBe('Datos bancarios')
        ->and(DoctorNurseForm::cleanEmail(' ;a@b.com;, '))->toBe('a@b.com')
        ->and(DoctorNurseForm::cleanEmail(' ; '))->toBeNull();
});

it('el navegador no bloquea «Guardar»: el formulario va sin validación nativa y valida el servidor', function (): void {
    /*
     * 17/12/2026: seguía sin hacer nada. Con pestañas, el navegador encontraba el RIF vacío o los
     * varios correos en una pestaña cerrada y detenía el envío en silencio: nunca llegaba al servidor.
     */
    $provider = dnfProvider(['rif' => null, 'correo_principal' => "uno@gmail.com;\ndos@gmail.com"]);

    $html = Livewire::test(EditDoctorNurse::class, ['record' => $provider->getKey()])->html();

    expect($html)->toMatch('/<form(?=[^>]*\bid="form")(?=[^>]*\bnovalidate\b)[^>]*>/s');

    $createHtml = Livewire::test(App\Filament\Operations\Resources\DoctorNurses\Pages\CreateDoctorNurse::class)->html();

    expect($createHtml)->toMatch('/<form(?=[^>]*\bid="form")(?=[^>]*\bnovalidate\b)[^>]*>/s');
});
