<?php

declare(strict_types=1);

use App\Jobs\AssignedCase;
use App\Livewire\Telemedicina\DoctorCaseIntake as IntakeComponent;
use App\Models\Affiliate;
use App\Models\AnotherAddress;
use App\Models\City;
use App\Models\TelemedicineCase;
use App\Models\TelemedicineDoctor;
use App\Models\TelemedicineOperationsLog;
use App\Models\TelemedicinePatient;
use App\Models\User;
use App\Support\Filament\InternalPanelsQuickNavigation;
use App\Support\Operations\TelemedicineCaseBitacora;
use App\Support\Telemedicine\DoctorCaseIntake;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    DB::beginTransaction();
    Bus::fake([AssignedCase::class]);
    Filament::setCurrentPanel('telemedicina');

    $doctor = fn (string $name, string $managedBy, ?int $supplierId, string $status = 'ACTIVO'): TelemedicineDoctor => TelemedicineDoctor::query()->create([
        'full_name' => $name, 'managed_by' => $managedBy, 'supplier_id' => $supplierId, 'status' => $status,
        'email' => mb_strtolower(str_replace(' ', '.', $name)).'.'.uniqid().'@example.test', 'phone' => '+584140000000', 'nro_identificacion' => (string) random_int(10000000, 99999999),
    ]);

    $supplierId = (int) \App\Models\Supplier::query()->value('id');
    $this->makeDoctor = $doctor;
    $this->tdgA = $doctor('QA TDG UNO', 'TDG', null);
    $this->tdgB = $doctor('QA TDG DOS', 'TDG', null);
    $this->tdgOff = $doctor('QA TDG INACTIVO', 'TDG', null, 'INACTIVO');
    $this->supplierDoc = $doctor('QA PROVEEDOR', 'PROVEEDOR QA', $supplierId);
    $this->supplierMate = $doctor('QA PROVEEDOR DOS', 'PROVEEDOR QA', $supplierId);

    $this->user = User::factory()->create([
        'email' => 'qa.intake.'.uniqid().'@tudrencasa.com', 'name' => 'QA Doctor', 'status' => 'ACTIVO',
        'departament' => ['TELEMEDICINA'], 'doctor_id' => $this->tdgA->id, 'is_doctor' => true,
    ]);
    $this->actingAs($this->user);

    $city = City::query()->where('country_id', 189)->firstOrFail();
    $this->place = ['country_id' => 189, 'state_id' => $city->state_id, 'city_id' => $city->id];
    $this->document = (string) random_int(900000000, 999999999);
    $this->newPatient = fn (array $extra = []): array => [
        'document' => $this->document, 'reason' => 'Fiebre alta desde ayer', 'doctor_id' => $this->tdgA->id, 'address_mode' => 'patient',
        'full_name' => 'Paciente Prueba QA', 'birth_date' => '1990-04-12', 'sex' => 'FEMENINO', 'phone' => '+584141112233',
        'address' => 'Av. Principal, casa 3', ...$this->place, ...$extra,
    ];
});

afterEach(fn () => DB::rollBack());

it('limita a quién puede asignar: equipo TDG, su proveedor o solo él', function (): void {
    $tdg = DoctorCaseIntake::assignableDoctors($this->tdgA);

    expect(array_key_first($tdg))->toBe($this->tdgA->id)
        ->and($tdg[$this->tdgA->id])->toEndWith('(yo)')
        ->and($tdg)->toHaveKey($this->tdgB->id)
        ->and(array_key_exists($this->tdgOff->id, $tdg))->toBeFalse()
        ->and(array_key_exists($this->supplierDoc->id, $tdg))->toBeFalse();

    $supplier = DoctorCaseIntake::assignableDoctors($this->supplierDoc);

    expect(array_slice(array_keys($supplier), 0, 1))->toBe([$this->supplierDoc->id])
        ->and($supplier)->toHaveKey($this->supplierMate->id)
        ->and(collect(array_keys($supplier))->every(fn (int $id): bool => (int) TelemedicineDoctor::query()->whereKey($id)->value('supplier_id') === (int) $this->supplierDoc->supplier_id))->toBeTrue()
        ->and(DoctorCaseIntake::canAssignTo($this->supplierDoc, $this->tdgA->id))->toBeFalse();

    $alone = ($this->makeDoctor)('QA SOLO', 'OTRO', null);

    expect(array_keys(DoctorCaseIntake::assignableDoctors($alone)))->toBe([$alone->id]);
});

it('busca solo por cédula exacta y reconoce sus variantes', function (): void {
    expect(DoctorCaseIntake::lookup('')['status'])->toBe('invalid')
        ->and(DoctorCaseIntake::lookup('abc')['status'])->toBe('invalid')
        ->and(DoctorCaseIntake::lookup('Juan Pérez')['status'])->toBe('invalid')
        ->and(DoctorCaseIntake::lookup($this->document)['status'])->toBe('new');

    $patient = TelemedicinePatient::query()->create(['full_name' => 'QA VARIANTE', 'nro_identificacion' => $this->document, 'sex' => 'MASCULINO']);

    expect(DoctorCaseIntake::lookup('V-'.$this->document)['status'])->toBe('patient')
        ->and(DoctorCaseIntake::lookup(' v '.$this->document)['patient']->id)->toBe($patient->id)
        ->and(DoctorCaseIntake::lookup($this->document)['open_case'])->toBeNull();
});

it('registra al paciente nuevo, crea el caso asignado a sí mismo y deja todo en las bitácoras', function (): void {
    $result = DoctorCaseIntake::register($this->user, ($this->newPatient)());
    $case = $result['case']->fresh();
    $patient = $result['patient']->fresh();

    expect($result['patient_created'])->toBeTrue()
        ->and($result['linked_affiliation'])->toBeFalse()
        ->and($patient->nro_identificacion)->toBe($this->document)
        ->and($patient->full_name)->toBe('PACIENTE PRUEBA QA')
        ->and($patient->birth_date)->toBe('12/04/1990')
        ->and((int) $patient->age)->toBeGreaterThan(30)
        ->and($patient->code)->toBe('TEL-PAC-000'.$patient->id)
        ->and($patient->created_by)->toBe('QA Doctor')
        ->and($case->status)->toBe('ASIGNADO')
        ->and((int) $case->telemedicine_doctor_id)->toBe($this->tdgA->id)
        ->and($case->managed_by)->toBe('TDG')
        ->and($case->patient_address)->toBe('Av. Principal, casa 3')
        ->and($case->reason)->toBe('Fiebre alta desde ayer');

    $logs = TelemedicineOperationsLog::query()->where('telemedicine_case_id', $case->id)->orderBy('id')->get();

    expect($logs->pluck('operation')->all())->toBe([DoctorCaseIntake::OPERATION_PATIENT, DoctorCaseIntake::OPERATION_CASE])
        ->and($logs[1]->description)->toContain('asignado a sí mismo')
        ->and($logs[1]->responsable)->toBe('QA TDG UNO')
        ->and(collect(TelemedicineCaseBitacora::dossier($case)['operation_logs'])->pluck('Operación')->all())->toContain(DoctorCaseIntake::OPERATION_CASE)
        ->and(array_column(DoctorCaseIntake::patientLogbook($patient), 'operation'))->toBe([DoctorCaseIntake::OPERATION_CASE, DoctorCaseIntake::OPERATION_PATIENT]);

    Bus::assertNotDispatched(AssignedCase::class);

    // Con el caso abierto no se crea otro.
    expect(fn () => DoctorCaseIntake::register($this->user, ($this->newPatient)()))->toThrow(ValidationException::class, 'ya tiene el caso abierto '.$case->code);
});

it('a un paciente registrado le crea el caso para otro médico del equipo, en otra dirección, y avisa al médico', function (): void {
    $patient = TelemedicinePatient::query()->create(['full_name' => 'QA EXISTENTE', 'nro_identificacion' => $this->document, 'sex' => 'MASCULINO', 'address' => 'Casa', 'city_id' => $this->place['city_id']]);
    TelemedicineCase::query()->create(['telemedicine_patient_id' => $patient->id, 'code' => 'QA-ALTA-'.uniqid(), 'status' => 'ALTA MEDICA']);

    $result = DoctorCaseIntake::register($this->user, [
        'document' => $this->document, 'reason' => 'Control de tensión', 'doctor_id' => $this->tdgB->id, 'address_mode' => 'other',
        'attention_address' => 'Oficina centro', 'attention_phone' => '+584149998877',
        'attention_country_id' => 189, 'attention_state_id' => $this->place['state_id'], 'attention_city_id' => $this->place['city_id'],
    ]);

    $case = $result['case']->fresh();

    expect($result['patient_created'])->toBeFalse()
        ->and((int) $case->telemedicine_doctor_id)->toBe($this->tdgB->id)
        ->and($case->patient_address)->toBe('Oficina centro')
        ->and(AnotherAddress::query()->where('telemedicine_patient_id', $patient->id)->where('address', 'Oficina centro')->exists())->toBeTrue()
        ->and(TelemedicineOperationsLog::query()->where('telemedicine_case_id', $case->id)->pluck('operation')->all())->toBe([DoctorCaseIntake::OPERATION_CASE])
        ->and(TelemedicineOperationsLog::query()->where('telemedicine_case_id', $case->id)->value('description'))->toContain('asignado a QA TDG DOS');

    Bus::assertDispatched(AssignedCase::class, 1);
});

it('rechaza médicos fuera del equipo, usuarios que no son médicos y datos incompletos sin guardar nada', function (): void {
    $before = TelemedicinePatient::query()->count();

    expect(fn () => DoctorCaseIntake::register($this->user, ($this->newPatient)(['doctor_id' => $this->supplierDoc->id])))->toThrow(ValidationException::class, 'médico de su equipo');

    $analyst = User::factory()->create(['email' => 'qa.analyst.'.uniqid().'@tudrencasa.com', 'status' => 'ACTIVO', 'departament' => ['TELEMEDICINA'], 'doctor_id' => null]);

    expect(fn () => DoctorCaseIntake::register($analyst, ($this->newPatient)()))->toThrow(ValidationException::class, 'Solo los médicos');

    try {
        DoctorCaseIntake::register($this->user, ($this->newPatient)(['full_name' => '', 'birth_date' => '2999-01-01', 'sex' => 'X']));
        $this->fail('debía rechazar');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toContain('full_name', 'birth_date', 'sex');
    }

    try {
        DoctorCaseIntake::register($this->user, ($this->newPatient)(['birth_date' => now()->subYears(8)->format('Y-m-d')]));
        $this->fail('debía pedir el representante');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toContain('re_full_name', 're_relationship');
    }

    expect(TelemedicinePatient::query()->count())->toBe($before);

    $minor = DoctorCaseIntake::register($this->user, ($this->newPatient)([
        'birth_date' => now()->subYears(8)->format('Y-m-d'), 're_full_name' => 'Madre QA', 're_nro_identificacion' => '11222333', 're_phone' => '+584140001122', 're_relationship' => 'MADRE',
    ]));

    expect($minor['patient']->fresh()->phone_contact)->toBe('+584140001122')
        ->and(TelemedicineOperationsLog::query()->where('telemedicine_patient_id', $minor['patient']->id)->where('operation', DoctorCaseIntake::OPERATION_PATIENT)->value('observations'))->toContain('Representante: Madre QA');
});

it('registra al afiliado activo con su afiliación', function (): void {
    $affiliate = Affiliate::query()->where('status', 'ACTIVO')->whereHas('affiliation')->whereNotNull('nro_identificacion')
        ->whereNotIn('nro_identificacion', TelemedicinePatient::query()->select('nro_identificacion'))->first();

    if (! $affiliate instanceof Affiliate) {
        $this->markTestSkipped('No hay afiliados activos sin ficha de paciente.');
    }

    $lookup = DoctorCaseIntake::lookup($affiliate->nro_identificacion);

    expect($lookup['status'])->toBe('affiliate')
        ->and($lookup['affiliate']['type'])->toBe('individual');

    $result = DoctorCaseIntake::register($this->user, ['document' => $affiliate->nro_identificacion, 'reason' => 'Dolor de cabeza', 'doctor_id' => $this->tdgA->id, 'address_mode' => 'other',
        'attention_address' => 'Casa', 'attention_phone' => '+584140000001', 'attention_country_id' => 189, 'attention_state_id' => $this->place['state_id'], 'attention_city_id' => $this->place['city_id'], 'sex' => 'FEMENINO']);

    expect($result['linked_affiliation'])->toBeTrue()
        ->and($result['patient']->fresh()->type_affiliation)->toBe('INDIVIDUAL')
        ->and((int) $result['patient']->afilliation_id)->toBe((int) $affiliate->affiliation_id);
});

it('el óvalo y la ventana solo existen para médicos', function (): void {
    $kinds = fn (): array => array_column(InternalPanelsQuickNavigation::navigationItems('telemedicina'), 'kind');

    expect($kinds())->toContain('doctor-case-intake');

    Livewire::test(IntakeComponent::class)
        ->call('open')
        ->assertActionMounted('intake')
        ->set('mountedActions.0.data.document', $this->document)
        ->assertMountedActionModalSee('No hay paciente ni afiliado con la cédula');

    $analyst = User::factory()->create(['email' => 'qa.analyst2.'.uniqid().'@tudrencasa.com', 'status' => 'ACTIVO', 'departament' => ['TELEMEDICINA'], 'doctor_id' => null]);
    $this->actingAs($analyst);

    expect($kinds())->not->toContain('doctor-case-intake');

    Livewire::test(IntakeComponent::class)->call('open')->assertActionNotMounted('intake');
});

it('la ventana crea el caso y lleva al médico a su caso', function (): void {
    $page = Livewire::test(IntakeComponent::class)->call('open');

    foreach (($this->newPatient)() as $field => $value) {
        $page->set('mountedActions.0.data.'.$field, $value);
    }

    $page->callMountedAction()->assertHasNoFormErrors();

    $case = TelemedicineCase::query()->whereHas('telemedicinePatient', fn ($q) => $q->where('nro_identificacion', $this->document))->firstOrFail();

    $page->assertNotified('Caso '.$case->code.' creado')->assertRedirect();
});
