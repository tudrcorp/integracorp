<?php

declare(strict_types=1);

namespace App\Support\Telemedicine;

use App\Jobs\AssignedCase;
use App\Models\Affiliate;
use App\Models\AffiliateCorporate;
use App\Models\AnotherAddress;
use App\Models\TelemedicineCase;
use App\Models\TelemedicineDoctor;
use App\Models\TelemedicineOperationsLog;
use App\Models\TelemedicinePatient;
use App\Models\TelemedicineRepresentative;
use App\Models\User;
use App\Services\AssociateAffiliateCorporateWithTelemedicinePatientService;
use App\Services\AssociateAffiliateWithTelemedicinePatientService;
use App\Support\Filament\Operations\OperationsSupplierScope;
use App\Support\SecurityAudit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «Crear/Asignar Paciente» del panel de Telemedicina: un médico busca al paciente por cédula, lo
 * registra si no existe (vinculado a su afiliación si es afiliado activo) y le abre un caso asignado
 * a sí mismo o a otro médico de su equipo.
 *
 * Reglas:
 * - Solo médicos activos (usuario con doctor_id). Asigna solo dentro de su equipo: médicos TDG entre
 *   TDG, médicos de un proveedor entre los de ese proveedor, y un médico sin equipo solo a sí mismo
 *   (la misma regla con la que ven los casos, {@see TelemedicineCaseFilamentListQuery}).
 * - Búsqueda solo por cédula exacta: no expone pacientes por nombre.
 * - Un paciente con caso abierto (ASIGNADO o EN SEGUIMIENTO) no recibe otro: se muestra el existente.
 * - Paciente, dirección y caso se guardan juntos o nada; un candado por cédula evita duplicados y el
 *   doble clic. Todo queda en la bitácora del caso, en la del paciente y en la auditoría de seguridad.
 */
final class DoctorCaseIntake
{
    public const OPEN_CASE_STATUSES = ['ASIGNADO', 'EN SEGUIMIENTO'];

    public const OPERATION_PATIENT = 'REGISTRO DE PACIENTE';

    public const OPERATION_CASE = 'CREACIÓN Y ASIGNACIÓN DE CASO';

    public const ORIGIN = 'Telemedicina · Crear/Asignar Paciente';

    /**
     * Médico activo del usuario, o null si no es médico.
     */
    public static function doctorFor(?User $user): ?TelemedicineDoctor
    {
        if (! $user instanceof User || $user->doctor_id === null) {
            return null;
        }

        $doctorId = (int) $user->doctor_id;

        // Se consulta en cada página (óvalo y ventana): una vez por petición.
        return once(function () use ($doctorId): ?TelemedicineDoctor {
            $doctor = TelemedicineDoctor::query()->find($doctorId);

            return $doctor instanceof TelemedicineDoctor && strtoupper(trim((string) $doctor->status)) !== 'INACTIVO' ? $doctor : null;
        });
    }

    /**
     * Médicos a los que puede asignar: su equipo, él primero.
     *
     * @return array<int, string>
     */
    public static function assignableDoctors(TelemedicineDoctor $actor): array
    {
        $query = TelemedicineDoctor::query()
            ->where(fn ($active) => $active->whereNull('status')->orWhere('status', '!=', 'INACTIVO'))
            ->orderBy('full_name');

        if (self::isTdg($actor)) {
            $query->where('managed_by', 'TDG');
        } elseif ($actor->supplier_id !== null) {
            $query->where('supplier_id', $actor->supplier_id);
        } else {
            $query->whereKey($actor->getKey());
        }

        $options = $query->limit(500)->pluck('full_name', 'id')->map(fn (mixed $name): string => (string) $name)->all();
        $self = [(int) $actor->getKey() => trim((string) $actor->full_name).' (yo)'];
        unset($options[(int) $actor->getKey()]);

        return $self + $options;
    }

    public static function canAssignTo(TelemedicineDoctor $actor, mixed $doctorId): bool
    {
        return is_numeric($doctorId) && array_key_exists((int) $doctorId, self::assignableDoctors($actor));
    }

    /**
     * Variantes con que puede estar guardada una cédula (12345678, V12345678, V-12345678…).
     *
     * @return list<string>
     */
    public static function documentVariants(?string $document): array
    {
        $normalized = TelemedicinePatientIdentity::normalizeDocument($document);

        if ($normalized === '' || mb_strlen($normalized) > 20) {
            return [];
        }

        $digits = preg_replace('/\D+/', '', $normalized) ?? '';
        $values = [$normalized, str_replace('-', '', $normalized)];

        if ($digits !== '' && strlen($digits) >= 5) {
            array_push($values, $digits, 'V'.$digits, 'V-'.$digits, 'E'.$digits, 'E-'.$digits, 'P'.$digits, 'P-'.$digits);
        }

        return array_values(array_unique(array_filter($values)));
    }

    /**
     * Qué hay con esa cédula: paciente (con su caso abierto, si tiene), afiliado activo sin ficha de
     * paciente, o nada.
     *
     * @return array{status: 'invalid'|'patient'|'affiliate'|'new', document: string, patient?: TelemedicinePatient, open_case?: TelemedicineCase|null, affiliate?: array{type: 'individual'|'corporate', id: int, name: string, plan: string|null, sex: string|null, needs_sex: bool}}
     */
    public static function lookup(?string $document): array
    {
        $variants = self::documentVariants($document);
        $normalized = TelemedicinePatientIdentity::normalizeDocument($document);

        if ($variants === [] || preg_match('/\d{5,}/', $normalized) !== 1) {
            return ['status' => 'invalid', 'document' => $normalized];
        }

        $patient = TelemedicinePatient::query()->whereIn('nro_identificacion', $variants)->orderBy('id')->first();

        if ($patient instanceof TelemedicinePatient) {
            return ['status' => 'patient', 'document' => $normalized, 'patient' => $patient, 'open_case' => self::openCase($patient)];
        }

        $affiliate = Affiliate::query()
            ->with('affiliation.plan:id,description')
            ->whereIn('nro_identificacion', $variants)
            ->where('status', 'ACTIVO')
            ->orderByDesc('id')
            ->first();

        if ($affiliate instanceof Affiliate) {
            $sex = TelemedicinePatientIdentity::normalizeSex($affiliate->sex);

            return ['status' => 'affiliate', 'document' => $normalized, 'affiliate' => [
                'type' => 'individual',
                'id' => (int) $affiliate->id,
                'name' => TelemedicinePatientDisplayName::fromAffiliate($affiliate),
                'plan' => $affiliate->affiliation?->plan?->description,
                'sex' => $sex,
                'needs_sex' => ! TelemedicinePatientIdentity::isCanonicalSex($sex),
            ]];
        }

        $member = AffiliateCorporate::query()
            ->with('plan:id,description')
            ->whereIn('nro_identificacion', $variants)
            ->where('status', 'ACTIVO')
            ->orderByDesc('id')
            ->first();

        if ($member instanceof AffiliateCorporate) {
            $sex = TelemedicinePatientIdentity::normalizeSex($member->sex);

            return ['status' => 'affiliate', 'document' => $normalized, 'affiliate' => [
                'type' => 'corporate',
                'id' => (int) $member->id,
                'name' => trim($member->first_name.' '.$member->last_name),
                'plan' => $member->plan?->description,
                'sex' => $sex,
                'needs_sex' => ! TelemedicinePatientIdentity::isCanonicalSex($sex),
            ]];
        }

        return ['status' => 'new', 'document' => $normalized];
    }

    public static function openCase(TelemedicinePatient $patient): ?TelemedicineCase
    {
        return TelemedicineCase::query()
            ->where('telemedicine_patient_id', $patient->getKey())
            ->whereIn('status', self::OPEN_CASE_STATUSES)
            ->latest('id')
            ->first(['id', 'code', 'status', 'telemedicine_doctor_id', 'created_at']);
    }

    /**
     * Registra (si hace falta) al paciente y le crea el caso.
     *
     * @param  array<string, mixed>  $data  document, reason, doctor_id, address_mode (patient|other),
     *                                      y según el caso: datos del paciente nuevo, sex (afiliado sin sexo), dirección de atención
     * @return array{case: TelemedicineCase, patient: TelemedicinePatient, patient_created: bool, linked_affiliation: bool}
     *
     * @throws ValidationException si algo no es válido (mensajes para el médico)
     */
    public static function register(User $user, array $data): array
    {
        $actor = self::doctorFor($user) ?? throw ValidationException::withMessages(['doctor_id' => 'Solo los médicos pueden crear y asignar pacientes.']);
        $doctorId = (int) ($data['doctor_id'] ?? 0);

        if (! self::canAssignTo($actor, $doctorId)) {
            throw ValidationException::withMessages(['doctor_id' => 'Solo puede asignar el caso a usted o a un médico de su equipo.']);
        }

        $reason = trim((string) ($data['reason'] ?? ''));

        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => 'Escriba el motivo de la consulta (mínimo 5 caracteres).']);
        }

        $variants = self::documentVariants((string) ($data['document'] ?? ''));

        if ($variants === []) {
            throw ValidationException::withMessages(['document' => 'Escriba una cédula válida.']);
        }

        $assignee = TelemedicineDoctor::query()->findOrFail($doctorId);
        $digits = preg_replace('/\D+/', '', $variants[0]) ?? '';
        $lock = Cache::lock('doctor-case-intake:'.($digits !== '' ? $digits : $variants[0]), 20);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['document' => 'Ya se está registrando un caso para esta cédula. Espere unos segundos.']);
        }

        try {
            $result = DB::transaction(function () use ($user, $actor, $assignee, $data, $reason): array {
                // Siempre se vuelve a consultar dentro del candado: lo que vio el médico pudo cambiar.
                $lookup = self::lookup((string) $data['document']);
                $patientCreated = false;
                $linked = false;

                if ($lookup['status'] === 'patient') {
                    $patient = $lookup['patient'];

                    if (($open = self::openCase($patient)) !== null) {
                        throw ValidationException::withMessages(['document' => 'El paciente ya tiene el caso abierto '.$open->code.' ('.$open->status.'). Gestione ese caso.']);
                    }
                } elseif ($lookup['status'] === 'affiliate') {
                    $patient = self::patientFromAffiliate($lookup['affiliate'], $data, $user);
                    $patientCreated = true;
                    $linked = true;
                } elseif ($lookup['status'] === 'new') {
                    $patient = self::createPatient($lookup['document'], $data, $user);
                    $patientCreated = true;
                } else {
                    throw ValidationException::withMessages(['document' => 'Escriba una cédula válida.']);
                }

                $attention = self::attentionAddress($patient, $data);

                $case = TelemedicineCaseFactory::createForPatient($patient, [
                    ...$attention['case'],
                    'telemedicine_doctor_id' => $assignee->id,
                    'assigned_to_medical_team' => false,
                    'medical_team_supplier_id' => null,
                    'managed_by' => $assignee->managed_by,
                    'belongs_to' => null,
                    'reason' => mb_substr($reason, 0, 2000),
                    'ambulanceParking' => (bool) ($data['ambulanceParking'] ?? false),
                    'assigned_by' => mb_substr((string) $user->name, 0, 255),
                    'supplier_id' => OperationsSupplierScope::resolveFromPatientAndDoctor(
                        filled($patient->supplier_id) ? (int) $patient->supplier_id : null,
                        $assignee->supplier_id !== null ? (int) $assignee->supplier_id : null,
                    ),
                ]);

                $responsable = mb_substr(trim((string) ($actor->full_name ?: $user->name)), 0, 255);
                $toSelf = (int) $assignee->id === (int) $actor->id;

                if ($patientCreated) {
                    self::log($patient, $case, self::OPERATION_PATIENT, $linked
                        ? 'Paciente registrado y vinculado a su afiliación '.($patient->code_affiliation ?: '').' ('.($patient->type_affiliation ?: '').') desde '.self::ORIGIN.'.'
                        : 'Paciente registrado como particular (sin afiliación) desde '.self::ORIGIN.'.', $responsable, self::patientObservations($patient, $data));
                }

                self::log($patient, $case, self::OPERATION_CASE,
                    'Caso '.$case->code.' creado por '.$responsable.' y asignado a '.($toSelf ? 'sí mismo' : trim((string) $assignee->full_name)).'. Motivo: '.$reason,
                    $responsable,
                    $attention['label']);

                return ['case' => $case, 'patient' => $patient, 'patient_created' => $patientCreated, 'linked_affiliation' => $linked, 'to_self' => $toSelf, 'address' => $attention['address_text']];
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['document' => 'Otro usuario acaba de registrar esta cédula. Búsquela de nuevo.']);
        } finally {
            $lock->release();
        }

        /** @var TelemedicineCase $case */
        $case = $result['case'];

        SecurityAudit::log('AUDIT_TELEMEDICINE_DOCTOR_CASE_INTAKE', 'telemedicina.doctor-case-intake', [
            'telemedicine_case_id' => $case->id,
            'telemedicine_case_code' => $case->code,
            'telemedicine_patient_id' => $result['patient']->id,
            'patient_created' => $result['patient_created'],
            'linked_affiliation' => $result['linked_affiliation'],
            'actor_doctor_id' => $actor->id,
            'assigned_doctor_id' => $assignee->id,
        ]);

        if (! $result['to_self']) {
            try {
                AssignedCase::dispatch($assignee->phone, $assignee->full_name, $case->code, $case->reason, $case->patient_name, $assignee->email, $result['address']);
            } catch (Throwable $exception) {
                // El caso ya existe: un fallo del aviso no lo deshace.
                Log::warning('Crear/Asignar Paciente: no se pudo encolar el aviso al médico asignado', ['case' => $case->code, 'error' => $exception->getMessage()]);
            }
        }

        return [
            'case' => $case,
            'patient' => $result['patient'],
            'patient_created' => $result['patient_created'],
            'linked_affiliation' => $result['linked_affiliation'],
        ];
    }

    private static function isTdg(TelemedicineDoctor $doctor): bool
    {
        return strtoupper(trim((string) $doctor->managed_by)) === 'TDG';
    }

    /**
     * @param  array{type: string, id: int, needs_sex: bool}  $affiliate
     * @param  array<string, mixed>  $data
     */
    private static function patientFromAffiliate(array $affiliate, array $data, User $user): TelemedicinePatient
    {
        $sex = TelemedicinePatientIdentity::normalizeSex($data['sex'] ?? null);

        if ($affiliate['needs_sex'] && ! TelemedicinePatientIdentity::isCanonicalSex($sex)) {
            throw ValidationException::withMessages(['sex' => 'Indique el sexo del paciente.']);
        }

        $result = $affiliate['type'] === 'individual'
            ? AssociateAffiliateWithTelemedicinePatientService::run(Affiliate::query()->findOrFail($affiliate['id']), $user->name, $affiliate['needs_sex'] ? $sex : null)
            : AssociateAffiliateCorporateWithTelemedicinePatientService::run(AffiliateCorporate::query()->findOrFail($affiliate['id']), $user->name, $affiliate['needs_sex'] ? $sex : null);

        $patient = $result['patient'];
        self::ensureCode($patient);

        return $patient;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function createPatient(string $document, array $data, User $user): TelemedicinePatient
    {
        $required = [
            'full_name' => 'Escriba el nombre y apellido del paciente.',
            'birth_date' => 'Indique la fecha de nacimiento.',
            'sex' => 'Indique el sexo.',
            'phone' => 'Escriba el teléfono del paciente.',
            'address' => 'Escriba la dirección del paciente.',
            'country_id' => 'Elija el país.',
            'state_id' => 'Elija el estado.',
            'city_id' => 'Elija la ciudad.',
        ];

        $errors = [];

        foreach ($required as $field => $message) {
            if (blank($data[$field] ?? null)) {
                $errors[$field] = $message;
            }
        }

        $birthDate = TelemedicinePatientBirthDate::parse($data['birth_date'] ?? null);

        if ($birthDate === null && ! isset($errors['birth_date'])) {
            $errors['birth_date'] = 'La fecha de nacimiento no es válida.';
        } elseif ($birthDate !== null && ($birthDate->isFuture() || $birthDate->age > 120)) {
            $errors['birth_date'] = 'La fecha de nacimiento no es válida.';
        }

        $sex = TelemedicinePatientIdentity::normalizeSex($data['sex'] ?? null);

        if (! isset($errors['sex']) && ! TelemedicinePatientIdentity::isCanonicalSex($sex)) {
            $errors['sex'] = 'Indique el sexo.';
        }

        $minor = $birthDate !== null && $birthDate->age < 18;

        if ($minor) {
            foreach (['re_full_name' => 'Escriba el nombre del representante.', 're_nro_identificacion' => 'Escriba la cédula del representante.', 're_phone' => 'Escriba el teléfono del representante.', 're_relationship' => 'Indique el parentesco del representante.'] as $field => $message) {
                if (blank($data[$field] ?? null)) {
                    $errors[$field] = $message;
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $patient = TelemedicinePatient::query()->create([
            'full_name' => mb_strtoupper(mb_substr(trim((string) $data['full_name']), 0, 255)),
            'nro_identificacion' => $document,
            'birth_date' => $birthDate->format('d/m/Y'),
            'age' => $birthDate->age,
            'sex' => $sex,
            'phone' => mb_substr(trim((string) $data['phone']), 0, 255),
            'email' => filled($data['email'] ?? null) ? mb_strtolower(mb_substr(trim((string) $data['email']), 0, 255)) : null,
            'phone_contact' => $minor ? mb_substr(trim((string) $data['re_phone']), 0, 255) : null,
            'address' => mb_substr(trim((string) $data['address']), 0, 2000),
            'country_id' => (int) $data['country_id'],
            'state_id' => (int) $data['state_id'],
            'city_id' => (int) $data['city_id'],
            'created_by' => mb_substr((string) $user->name, 0, 255),
            'supplier_id' => $user->supplier_id,
        ]);

        self::ensureCode($patient);

        if ($minor && Schema::hasTable((new TelemedicineRepresentative)->getTable())) {
            TelemedicineRepresentative::query()->create([
                'telemedicine_patient_id' => $patient->id,
                'full_name' => mb_substr(trim((string) $data['re_full_name']), 0, 255),
                'nro_identificacion' => mb_substr(trim((string) $data['re_nro_identificacion']), 0, 30),
                'phone' => mb_substr(trim((string) $data['re_phone']), 0, 255),
                'email' => filled($data['re_email'] ?? null) ? mb_substr(trim((string) $data['re_email']), 0, 255) : null,
                'relationship' => mb_substr(trim((string) $data['re_relationship']), 0, 60),
            ]);
        }

        return $patient;
    }

    /**
     * Dirección de atención: la del paciente o una nueva que se guarda en sus direcciones.
     *
     * @param  array<string, mixed>  $data
     * @return array{case: array<string, mixed>, label: string, address_text: string}
     */
    private static function attentionAddress(TelemedicinePatient $patient, array $data): array
    {
        if (($data['address_mode'] ?? 'patient') !== 'other') {
            if (blank($patient->address) || blank($patient->city_id)) {
                throw ValidationException::withMessages(['address_mode' => 'El paciente no tiene dirección registrada: elija «Otra dirección» y escríbala.']);
            }

            return ['case' => [], 'label' => 'Atención en la dirección registrada del paciente.', 'address_text' => (string) $patient->address];
        }

        $errors = [];

        foreach (['attention_address' => 'Escriba la dirección de atención.', 'attention_phone' => 'Escriba el teléfono de contacto en esa dirección.', 'attention_country_id' => 'Elija el país.', 'attention_state_id' => 'Elija el estado.', 'attention_city_id' => 'Elija la ciudad.'] as $field => $message) {
            if (blank($data[$field] ?? null)) {
                $errors[$field] = $message;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $address = AnotherAddress::query()->create([
            'telemedicine_patient_id' => $patient->id,
            'address' => mb_substr(trim((string) $data['attention_address']), 0, 2000),
            'phone_1' => mb_substr(trim((string) $data['attention_phone']), 0, 255),
            'country_id' => (int) $data['attention_country_id'],
            'state_id' => (int) $data['attention_state_id'],
            'city_id' => (int) $data['attention_city_id'],
            'ambulanceParking' => (bool) ($data['ambulanceParking'] ?? false),
        ]);

        return [
            'case' => [
                'patient_phone' => $address->phone_1,
                'patient_address' => $address->address,
                'patient_country_id' => $address->country_id,
                'patient_state_id' => $address->state_id,
                'patient_city_id' => $address->city_id,
            ],
            'label' => 'Atención en otra dirección: '.$address->address,
            'address_text' => (string) $address->address,
        ];
    }

    private static function ensureCode(TelemedicinePatient $patient): void
    {
        if (blank($patient->code)) {
            $patient->forceFill(['code' => 'TEL-PAC-000'.$patient->id])->saveQuietly();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function patientObservations(TelemedicinePatient $patient, array $data): string
    {
        $parts = ['Cédula '.$patient->nro_identificacion, 'Edad '.$patient->age];

        if (filled($data['re_full_name'] ?? null) && (int) $patient->age < 18) {
            $parts[] = 'Representante: '.trim((string) $data['re_full_name']).' ('.trim((string) ($data['re_relationship'] ?? '')).', C.I. '.trim((string) ($data['re_nro_identificacion'] ?? '')).', tel. '.trim((string) ($data['re_phone'] ?? '')).')';
        }

        return implode(' · ', $parts);
    }

    private static function log(TelemedicinePatient $patient, TelemedicineCase $case, string $operation, string $description, string $responsable, string $observations): void
    {
        TelemedicineOperationsLog::query()->create([
            'telemedicine_patient_id' => (int) $patient->id,
            'telemedicine_case_id' => (int) $case->id,
            'telemedicine_consultation_patient_id' => 0,
            'code_reference' => (string) $case->code,
            'operation' => $operation,
            'description' => mb_substr($description, 0, 255),
            'status' => (string) ($case->status ?: 'ASIGNADO'),
            'observations' => mb_substr($observations !== '' ? $observations : '—', 0, 255),
            'responsable' => $responsable !== '' ? $responsable : 'Médico',
        ]);
    }

    /**
     * Bitácora del paciente para su ficha: lo más reciente primero.
     *
     * @return list<array{date: string, operation: string, case: string, description: string, observations: string, responsable: string}>
     */
    public static function patientLogbook(mixed $patient, int $limit = 50): array
    {
        if (! $patient instanceof TelemedicinePatient) {
            return [];
        }

        return TelemedicineOperationsLog::query()
            ->where('telemedicine_patient_id', $patient->getKey())
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (TelemedicineOperationsLog $log): array => [
                'date' => $log->created_at?->timezone(config('app.timezone'))->format('d/m/Y h:i A') ?? '—',
                'operation' => (string) $log->operation,
                'case' => (string) $log->code_reference,
                'description' => (string) $log->description,
                'observations' => (string) $log->observations,
                'responsable' => (string) $log->responsable,
            ])
            ->all();
    }
}
