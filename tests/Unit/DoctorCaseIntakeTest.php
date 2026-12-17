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

it('la cédula se reconoce con sus variantes', function (): void {
    expect(DoctorCaseIntake::lookup('')['status'])->toBe('invalid')
        ->and(DoctorCaseIntake::lookup('abc')['status'])->toBe('invalid')
        ->and(DoctorCaseIntake::lookup('Juan Pérez')['status'])->toBe('invalid')
        ->and(DoctorCaseIntake::lookup($this->document)['status'])->toBe('new');

    $patient = TelemedicinePatient::query()->create(['full_name' => 'QA VARIANTE', 'nro_identificacion' => $this->document, 'sex' => 'MASCULINO']);

    expect(DoctorCaseIntake::lookup('V-'.$this->document)['status'])->toBe('patient')
        ->and(DoctorCaseIntake::lookup(' v '.$this->document)['patient']->id)->toBe($patient->id)
        ->and(DoctorCaseIntake::lookup($this->document)['open_cases'])->toBeEmpty();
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

    // Con el caso abierto se puede crear otro (16/12/2026): queda constancia en la bitácora.
    $second = DoctorCaseIntake::register($this->user, [...($this->newPatient)(), 'selection' => 'patient:'.$patient->id, 'reason' => 'Dolor abdominal nuevo']);

    expect($second['patient_created'])->toBeFalse()
        ->and($second['patient']->id)->toBe($patient->id)
        ->and($second['case']->id)->not->toBe($case->id)
        ->and($second['other_open_cases'])->toBe([$case->code])
        ->and(TelemedicineOperationsLog::query()->where('telemedicine_case_id', $second['case']->id)->value('description'))->toContain('ya tenía 1 caso abierto: '.$case->code)
        ->and(TelemedicineCase::query()->where('telemedicine_patient_id', $patient->id)->whereIn('status', DoctorCaseIntake::OPEN_CASE_STATUSES)->count())->toBe(2)
        ->and(DoctorCaseIntake::resolve('patient:'.$patient->id)['open_cases'])->toHaveCount(2);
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
        ->set('mountedActions.0.data.selection', 'new:'.$this->document)
        ->assertMountedActionModalSee('No hay paciente ni afiliado con la cédula');

    $analyst = User::factory()->create(['email' => 'qa.analyst2.'.uniqid().'@tudrencasa.com', 'status' => 'ACTIVO', 'departament' => ['TELEMEDICINA'], 'doctor_id' => null]);
    $this->actingAs($analyst);

    expect($kinds())->not->toContain('doctor-case-intake');

    Livewire::test(IntakeComponent::class)->call('open')->assertActionNotMounted('intake');
});

it('la ventana crea el caso y lleva al médico a su caso', function (): void {
    $page = Livewire::test(IntakeComponent::class)->call('open');

    foreach ([...($this->newPatient)(), 'selection' => 'new:'.$this->document] as $field => $value) {
        $page->set('mountedActions.0.data.'.$field, $value);
    }

    $page->callMountedAction()->assertHasNoFormErrors();

    $case = TelemedicineCase::query()->whereHas('telemedicinePatient', fn ($q) => $q->where('nro_identificacion', $this->document))->firstOrFail();

    $page->assertNotified('Caso '.$case->code.' creado')->assertRedirect();
});

it('busca por nombre en cualquier orden, sin acentos, y por cédula parcial', function (): void {
    $token = 'QX'.strtoupper(substr(md5(uniqid('', true)), 0, 5));
    $patient = TelemedicinePatient::query()->create(['full_name' => 'PÉREZ GONZÁLEZ MARÍA '.$token, 'nro_identificacion' => 'V-'.$this->document, 'sex' => 'FEMENINO']);

    $byName = DoctorCaseIntake::search('maria perez '.mb_strtolower($token));

    expect($byName)->toHaveCount(1)
        ->and($byName[0]['key'])->toBe('patient:'.$patient->id)
        ->and($byName[0]['source'])->toBe('patient');

    $byDocument = DoctorCaseIntake::search($this->document);

    expect($byDocument[0]['key'])->toBe('patient:'.$patient->id)
        ->and(collect($byDocument)->pluck('source'))->not->toContain('new')
        ->and(collect(DoctorCaseIntake::search(substr($this->document, 0, 7)))->pluck('key'))->toContain('patient:'.$patient->id)
        ->and(DoctorCaseIntake::search('ma'))->toBe([])
        ->and(DoctorCaseIntake::search('% _'))->toBe([])
        ->and(DoctorCaseIntake::searchOptions('maria perez '.mb_strtolower($token)))->toHaveKey('patient:'.$patient->id);
});

it('con una cédula que no existe ofrece registrarla como nueva', function (): void {
    $results = DoctorCaseIntake::search($this->document);

    expect(collect($results)->last()['key'])->toBe('new:'.$this->document)
        ->and(DoctorCaseIntake::resolve('new:'.$this->document)['status'])->toBe('new')
        ->and(DoctorCaseIntake::selectionLabel('new:'.$this->document))->toBe('Paciente nuevo · C.I. '.$this->document)
        ->and(DoctorCaseIntake::resolve('patient:0')['status'])->toBe('invalid')
        ->and(DoctorCaseIntake::resolve('otra:1')['status'])->toBe('invalid')
        ->and(DoctorCaseIntake::selectionLabel('individual:abc'))->toBeNull();
});

it('una persona sale una sola vez: si ya es paciente, gana su ficha de paciente', function (): void {
    $affiliate = Affiliate::query()->where('status', 'ACTIVO')->whereNotNull('nro_identificacion')->where('nro_identificacion', '!=', '')
        ->whereNotIn('nro_identificacion', TelemedicinePatient::query()->whereNotNull('nro_identificacion')->select('nro_identificacion'))->first();

    if (! $affiliate instanceof Affiliate) {
        $this->markTestSkipped('No hay afiliados activos sin ficha de paciente.');
    }

    expect(collect(DoctorCaseIntake::search($affiliate->nro_identificacion))->pluck('key'))->toContain('individual:'.$affiliate->id);

    $patient = TelemedicinePatient::query()->create(['full_name' => (string) $affiliate->full_name, 'nro_identificacion' => $affiliate->nro_identificacion, 'sex' => 'MASCULINO']);
    $keys = collect(DoctorCaseIntake::search($affiliate->nro_identificacion))->pluck('key');

    expect($keys)->toContain('patient:'.$patient->id)
        ->and($keys)->not->toContain('individual:'.$affiliate->id)
        // Elegirlo como afiliado (pantalla vieja) también lleva a su ficha: nunca se duplica.
        ->and(DoctorCaseIntake::resolve('individual:'.$affiliate->id)['status'])->toBe('patient');
});

it('encuentra y registra asociados de Nuevos Negocios con su empresa', function (): void {
    $associate = \App\Models\CompanyAssociate::query()->whereIn('status', DoctorCaseIntake::ACTIVE_ASSOCIATE_STATUSES)
        ->whereNotNull('identity_card')->where('identity_card', '!=', '')->whereNotNull('company_id')->whereNotNull('state_id')->whereNotNull('city_id')
        ->whereNotIn('identity_card', TelemedicinePatient::query()->whereNotNull('nro_identificacion')->select('nro_identificacion'))->first();

    if (! $associate instanceof \App\Models\CompanyAssociate) {
        $this->markTestSkipped('No hay asociados activos de Nuevos Negocios sin ficha de paciente.');
    }

    expect(collect(DoctorCaseIntake::search($associate->identity_card))->pluck('key'))->toContain('associate:'.$associate->id)
        ->and(DoctorCaseIntake::lookup($associate->identity_card)['affiliate']['type'] ?? null)->toBe('associate');

    $result = DoctorCaseIntake::register($this->user, ['selection' => 'associate:'.$associate->id, 'reason' => 'Malestar general', 'doctor_id' => $this->tdgA->id, 'address_mode' => 'other',
        'attention_address' => 'Oficina', 'attention_phone' => '+584140000002', 'attention_country_id' => 189, 'attention_state_id' => $this->place['state_id'], 'attention_city_id' => $this->place['city_id'], 'sex' => 'MASCULINO']);

    expect($result['linked_affiliation'])->toBeTrue()
        ->and($result['patient']->fresh()->type_affiliation)->toBe('NUEVOS NEGOCIOS');
});

it('una afiliación no vigente se muestra marcada y se registra como particular', function (): void {
    $affiliate = Affiliate::query()->whereNotIn('status', ['ACTIVO'])->whereNotNull('nro_identificacion')->where('nro_identificacion', 'regexp', '[0-9]{5,}')
        ->whereNotIn('nro_identificacion', TelemedicinePatient::query()->whereNotNull('nro_identificacion')->select('nro_identificacion'))->first();

    if (! $affiliate instanceof Affiliate) {
        $this->markTestSkipped('No hay afiliados no vigentes sin ficha de paciente.');
    }

    $resolved = DoctorCaseIntake::resolve('individual:'.$affiliate->id);

    expect($resolved['status'])->toBe('inactive')
        ->and($resolved['prefill']['full_name'])->not->toBe('')
        ->and(DoctorCaseIntake::searchOptions($affiliate->nro_identificacion)['individual:'.$affiliate->id] ?? '')->toContain('no vigente');

    $result = DoctorCaseIntake::register($this->user, [...($this->newPatient)(), 'selection' => 'individual:'.$affiliate->id, 'full_name' => $resolved['prefill']['full_name']]);
    $patient = $result['patient']->fresh();

    expect($result['linked_affiliation'])->toBeFalse()
        ->and($patient->type_affiliation)->toBeNull()
        ->and(TelemedicineOperationsLog::query()->where('telemedicine_patient_id', $patient->id)->where('operation', DoctorCaseIntake::OPERATION_PATIENT)->value('description'))->toContain('no está vigente');
});

it('la ventana avisa los casos abiertos sin bloquear', function (): void {
    $patient = TelemedicinePatient::query()->create(['full_name' => 'QA CON CASOS', 'nro_identificacion' => $this->document, 'sex' => 'MASCULINO', 'address' => 'Casa', 'city_id' => $this->place['city_id']]);
    $open = TelemedicineCase::query()->create(['telemedicine_patient_id' => $patient->id, 'code' => 'QA-ABIERTO-'.uniqid(), 'status' => 'EN SEGUIMIENTO', 'telemedicine_doctor_id' => $this->tdgB->id]);

    $page = Livewire::test(IntakeComponent::class)->call('open')
        ->set('mountedActions.0.data.selection', 'patient:'.$patient->id)
        ->assertMountedActionModalSee('Tiene 1 caso abierto')
        ->assertMountedActionModalSee($open->code)
        ->assertMountedActionModalSee('Motivo de la consulta');

    $page->set('mountedActions.0.data.reason', 'Nuevo control')
        ->set('mountedActions.0.data.doctor_id', $this->tdgA->id)
        ->set('mountedActions.0.data.address_mode', 'patient')
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(TelemedicineCase::query()->where('telemedicine_patient_id', $patient->id)->count())->toBe(2);
});

it('al crear el caso aplica solo las correcciones del médico y las deja con antes y después', function (): void {
    $patient = TelemedicinePatient::query()->create(['full_name' => 'QA CORREGIR', 'nro_identificacion' => $this->document, 'sex' => 'MASCULINO', 'birth_date' => '01/02/1980', 'age' => 46,
        'phone' => '04140000000', 'email' => 'viejo@example.test', 'address' => 'Casa vieja', ...$this->place]);
    $prefill = \App\Support\Telemedicine\TelemedicinePatientDataEditor::prefillForPatient($patient);

    $result = DoctorCaseIntake::register($this->user, [...$prefill, 'selection' => 'patient:'.$patient->id, 'reason' => 'Control', 'doctor_id' => $this->tdgA->id, 'address_mode' => 'patient',
        'pd_phone' => '04245556677', 'pd_address' => 'Casa nueva, calle 2', 'pd_birth_date' => '1985-03-04']);

    $patient->refresh();
    $case = $result['case'];
    $changes = \App\Models\TelemedicinePatientDataChange::query()->where('telemedicine_patient_id', $patient->id)->get();

    expect($patient->phone)->toBe('04245556677')
        ->and($patient->address)->toBe('Casa nueva, calle 2')
        ->and($patient->birth_date)->toBe('04/03/1985')
        ->and((int) $patient->age)->toBe(\Illuminate\Support\Carbon::parse('1985-03-04')->age)
        ->and($patient->email)->toBe('viejo@example.test')
        ->and($patient->full_name)->toBe('QA CORREGIR')
        ->and($case->fresh()->patient_address)->toBe('Casa nueva, calle 2')
        ->and($changes->pluck('field')->sort()->values()->all())->toBe(['address', 'birth_date', 'phone'])
        ->and($changes->firstWhere('field', 'phone')->old_value)->toBe('04140000000')
        ->and($changes->firstWhere('field', 'phone')->new_value)->toBe('04245556677')
        ->and($changes->pluck('telemedicine_case_id')->unique()->all())->toBe([$case->id])
        ->and($changes->pluck('batch')->unique())->toHaveCount(1)
        ->and(collect($result['data_changes'])->pluck('label')->all())->toContain('Teléfono', 'Dirección');

    $log = TelemedicineOperationsLog::query()->where('telemedicine_case_id', $case->id)->where('operation', \App\Support\Telemedicine\TelemedicinePatientDataAudit::OPERATION)->firstOrFail();

    expect($log->observations)->toContain('Teléfono: 04140000000 → 04245556677')
        ->and($log->responsable)->toBe('QA TDG UNO')
        ->and(collect(\App\Support\Telemedicine\TelemedicinePatientDataAudit::history($patient))->pluck('case')->unique()->all())->toBe([$case->code]);

    expect(fn () => $changes->first()->update(['new_value' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => $changes->first()->delete())->toThrow(LogicException::class);
});

it('una corrección inválida no guarda nada: ni datos ni caso', function (): void {
    $other = TelemedicinePatient::query()->create(['full_name' => 'QA OTRO', 'nro_identificacion' => '8'.$this->document, 'sex' => 'FEMENINO']);
    $patient = TelemedicinePatient::query()->create(['full_name' => 'QA DUPLICADO', 'nro_identificacion' => $this->document, 'sex' => 'MASCULINO', 'phone' => '0414', 'address' => 'Casa', ...$this->place]);
    $prefill = \App\Support\Telemedicine\TelemedicinePatientDataEditor::prefillForPatient($patient);
    $cases = TelemedicineCase::query()->count();

    try {
        DoctorCaseIntake::register($this->user, [...$prefill, 'selection' => 'patient:'.$patient->id, 'reason' => 'Control', 'doctor_id' => $this->tdgA->id, 'address_mode' => 'patient',
            'pd_nro_identificacion' => '8'.$this->document, 'pd_email' => 'no-es-correo', 'pd_full_name' => '', 'pd_birth_date' => '2999-01-01', 'pd_phone' => 'nuevo']);
        $this->fail('debía rechazar');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toContain('pd_nro_identificacion', 'pd_email', 'pd_full_name', 'pd_birth_date')
            ->and($exception->errors()['pd_nro_identificacion'][0])->toContain('ya es de otro paciente (QA OTRO');
    }

    expect($patient->fresh()->phone)->toBe('0414')
        ->and(TelemedicineCase::query()->count())->toBe($cases)
        ->and(\App\Models\TelemedicinePatientDataChange::query()->where('telemedicine_patient_id', $patient->id)->exists())->toBeFalse()
        ->and($other->fresh()->full_name)->toBe('QA OTRO');

    // Ubicación incoherente.
    $foreignCity = City::query()->where('state_id', '!=', $this->place['state_id'])->value('id');

    expect(fn () => DoctorCaseIntake::savePatientData($this->user, [...$prefill, 'selection' => 'patient:'.$patient->id, 'pd_city_id' => $foreignCity]))
        ->toThrow(ValidationException::class, 'no corresponde');
});

it('«Guardar datos del paciente» corrige sin crear caso; sin cambios no escribe nada', function (): void {
    $patient = TelemedicinePatient::query()->create(['full_name' => 'QA SOLO DATOS', 'nro_identificacion' => $this->document, 'sex' => 'MASCULINO', 'phone' => '0414', 'address' => 'Casa', ...$this->place]);
    $prefill = \App\Support\Telemedicine\TelemedicinePatientDataEditor::prefillForPatient($patient);
    $cases = TelemedicineCase::query()->count();

    $none = DoctorCaseIntake::savePatientData($this->user, [...$prefill, 'selection' => 'patient:'.$patient->id]);

    expect($none['changes'])->toBe([])
        ->and(TelemedicineOperationsLog::query()->where('telemedicine_patient_id', $patient->id)->exists())->toBeFalse();

    $saved = DoctorCaseIntake::savePatientData($this->user, [...$prefill, 'selection' => 'patient:'.$patient->id, 'pd_email_contact' => 'Familia@Example.test',
        'pd_birth_date' => now()->subYears(10)->format('Y-m-d'), 'pd_re_full_name' => 'Madre QA', 'pd_re_nro_identificacion' => '11222333', 'pd_re_phone' => '0414111', 'pd_re_relationship' => 'MADRE']);
    $representatives = \App\Support\Telemedicine\TelemedicinePatientDataEditor::representativesEnabled();

    expect(TelemedicineCase::query()->count())->toBe($cases)
        ->and($patient->fresh()->email_contact)->toBe('familia@example.test')
        ->and(collect($saved['changes'])->pluck('field')->all())->toContain('email_contact', 'birth_date')
        ->and(TelemedicineOperationsLog::query()->where('telemedicine_patient_id', $patient->id)->where('operation', \App\Support\Telemedicine\TelemedicinePatientDataAudit::OPERATION)->value('telemedicine_case_id'))->toBe(0)
        ->and(\App\Models\TelemedicinePatientDataChange::query()->where('telemedicine_patient_id', $patient->id)->whereNull('telemedicine_case_id')->count())->toBe(count($saved['changes']));

    if (! $representatives) {
        return; // Sin la tabla de representantes (algunos ambientes) esos campos no se muestran ni se guardan.
    }

    expect(\App\Models\TelemedicineRepresentative::query()->where('telemedicine_patient_id', $patient->id)->value('full_name'))->toBe('Madre QA')
        ->and(collect($saved['changes'])->pluck('field')->all())->toContain('representative.full_name', 'representative.relationship');

    // Un representante incompleto no se guarda.
    expect(fn () => DoctorCaseIntake::savePatientData($this->user, [...\App\Support\Telemedicine\TelemedicinePatientDataEditor::prefillForPatient($patient->fresh()), 'selection' => 'patient:'.$patient->id, 'pd_re_phone' => '']))
        ->toThrow(ValidationException::class, 'teléfono del representante');
});

it('un afiliado se vuelve paciente al guardar sus datos corregidos, sin tocar la afiliación', function (): void {
    $affiliate = Affiliate::query()->where('status', 'ACTIVO')->whereHas('affiliation')->whereNotNull('nro_identificacion')->where('nro_identificacion', '!=', '')
        ->whereNotNull('sex')->where('sex', '!=', '')
        ->whereNotIn('nro_identificacion', TelemedicinePatient::query()->whereNotNull('nro_identificacion')->select('nro_identificacion'))->first();

    if (! $affiliate instanceof Affiliate) {
        $this->markTestSkipped('No hay afiliados activos sin ficha de paciente.');
    }

    $resolved = DoctorCaseIntake::resolve('individual:'.$affiliate->id);

    if (($resolved['affiliate']['needs_sex'] ?? true) === true) {
        $this->markTestSkipped('El afiliado no tiene sexo válido.');
    }

    $prefill = \App\Support\Telemedicine\TelemedicinePatientDataEditor::prefillForAffiliate($resolved['affiliate']);
    $phoneBefore = $affiliate->phone;

    $saved = DoctorCaseIntake::savePatientData($this->user, [...$prefill, 'selection' => 'individual:'.$affiliate->id, 'pd_phone' => '04269998877']);
    $patient = $saved['patient']->fresh();

    expect($saved['patient_created'])->toBeTrue()
        ->and($patient->phone)->toBe('04269998877')
        ->and((int) $patient->afilliation_id)->toBe((int) $affiliate->affiliation_id)
        ->and($affiliate->fresh()->phone)->toBe($phoneBefore)
        ->and(collect($saved['changes'])->pluck('field')->all())->toBe(['phone'])
        ->and(DoctorCaseIntake::resolve('individual:'.$affiliate->id)['status'])->toBe('patient')
        ->and(TelemedicineOperationsLog::query()->where('telemedicine_patient_id', $patient->id)->pluck('operation')->all())
        ->toContain(DoctorCaseIntake::OPERATION_PATIENT, \App\Support\Telemedicine\TelemedicinePatientDataAudit::OPERATION);
});

it('la ventana trae los datos del paciente elegido y los guarda con el botón', function (): void {
    $patient = TelemedicinePatient::query()->create(['full_name' => 'QA VENTANA DATOS', 'nro_identificacion' => $this->document, 'sex' => 'FEMENINO', 'phone' => '0414', 'address' => 'Casa', ...$this->place]);

    $page = Livewire::test(IntakeComponent::class)->call('open')
        ->set('mountedActions.0.data.selection', 'patient:'.$patient->id)
        ->assertSet('mountedActions.0.data.pd_full_name', 'QA VENTANA DATOS')
        ->assertSet('mountedActions.0.data.pd_phone', '0414')
        ->assertSet('mountedActions.0.data.pd_state_id', $this->place['state_id'])
        ->assertMountedActionModalSee('Guardar datos del paciente')
        ->set('mountedActions.0.data.pd_phone', '04121234567');

    $page->callAction(\Filament\Actions\Testing\TestAction::make('savePatientData')->schemaComponent('patientDataActions', schema: 'mountedActionSchema0'))
        ->assertNotified('Datos del paciente guardados');

    expect($patient->fresh()->phone)->toBe('04121234567')
        ->and(TelemedicineCase::query()->where('telemedicine_patient_id', $patient->id)->exists())->toBeFalse();
});

it('editar el paciente desde el panel de telemedicina también queda en la bitácora', function (): void {
    $patient = TelemedicinePatient::query()->create(['full_name' => 'QA PANEL', 'nro_identificacion' => $this->document, 'sex' => 'FEMENINO', 'phone' => '0414', 'address' => 'Casa', ...$this->place]);
    $before = \App\Support\Telemedicine\TelemedicinePatientDataAudit::snapshot($patient);

    $patient->forceFill(['phone' => '0416', 'full_name' => 'QA PANEL CORREGIDO'])->save();
    $changes = \App\Support\Telemedicine\TelemedicinePatientDataAudit::record($patient->refresh(), $before, $this->user, 'Telemedicina · Editar paciente');

    expect(collect($changes)->pluck('field')->all())->toBe(['full_name', 'phone'])
        ->and(\App\Support\Telemedicine\TelemedicinePatientDataAudit::record($patient, \App\Support\Telemedicine\TelemedicinePatientDataAudit::snapshot($patient), $this->user, 'x'))->toBe([])
        ->and(file_get_contents(base_path('app/Filament/Telemedicina/Resources/TelemedicinePatients/Pages/EditTelemedicinePatient.php')))->toContain('TelemedicinePatientDataAudit::record(')
        ->and(file_get_contents(base_path('app/Filament/Operations/Resources/TelemedicinePatients/Pages/EditTelemedicinePatient.php')))->toContain('TelemedicinePatientDataAudit::record(');
});

it('la página «Editar paciente» de telemedicina registra lo que se corrigió', function (): void {
    $patient = TelemedicinePatient::query()->create(['full_name' => 'QA PAGINA', 'nro_identificacion' => $this->document, 'sex' => 'FEMENINO', 'birth_date' => '01/02/1990', 'age' => 36,
        'phone' => '0414', 'address' => 'Casa', 'region' => 'CAPITAL', ...$this->place]);

    Livewire::test(\App\Filament\Telemedicina\Resources\TelemedicinePatients\Pages\EditTelemedicinePatient::class, ['record' => $patient->getKey()])
        ->set('data.phone', '04161112233')
        ->call('save')
        ->assertHasNoFormErrors();

    $change = \App\Models\TelemedicinePatientDataChange::query()->where('telemedicine_patient_id', $patient->id)->sole();

    expect($change->field)->toBe('phone')
        ->and($change->old_value)->toBe('0414')
        ->and($change->new_value)->toBe('04161112233')
        ->and($change->origin)->toBe('Telemedicina · Editar paciente');
});
