<?php

declare(strict_types=1);

namespace App\Support\Telemedicine;

use App\Jobs\AssignedCase;
use App\Models\Affiliate;
use App\Models\AffiliateCorporate;
use App\Models\AnotherAddress;
use App\Models\CompanyAssociate;
use App\Models\TelemedicineCase;
use App\Models\TelemedicineDoctor;
use App\Models\TelemedicineOperationsLog;
use App\Models\TelemedicinePatient;
use App\Models\TelemedicineRepresentative;
use App\Models\User;
use App\Services\AssociateAffiliateCorporateWithTelemedicinePatientService;
use App\Services\AssociateAffiliateWithTelemedicinePatientService;
use App\Services\AssociateCompanyAssociateWithTelemedicinePatientService;
use App\Support\Filament\Operations\OperationsSupplierScope;
use App\Support\SecurityAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «Crear/Asignar Paciente» del panel de Telemedicina: un médico busca al paciente por cédula o por
 * nombre (pacientes, afiliados individuales, corporativos y Nuevos Negocios), lo registra si no existe
 * (vinculado a su afiliación si está vigente; como particular si no) y le abre un caso asignado a sí
 * mismo o a otro médico de su equipo.
 *
 * Reglas:
 * - Solo médicos activos (usuario con doctor_id). Asigna solo dentro de su equipo: médicos TDG entre
 *   TDG, médicos de un proveedor entre los de ese proveedor, y un médico sin equipo solo a sí mismo
 *   (la misma regla con la que ven los casos, {@see TelemedicineCaseFilamentListQuery}).
 * - Búsqueda por cédula (con sus variantes) o por nombre en cualquier orden; cada persona aparece una
 *   vez, con prioridad a su ficha de paciente. Solo la ven médicos activos.
 * - Un paciente puede tener varios casos abiertos (16/12/2026): se le muestran al médico, sin bloquear.
 * - El médico puede corregir los datos del paciente (no los de la afiliación) al crear el caso o solo
 *   con «Guardar datos del paciente»; cada corrección queda con antes y después
 *   ({@see TelemedicinePatientDataAudit}).
 * - Paciente, dirección y caso se guardan juntos o nada; un candado por cédula evita duplicados y el
 *   doble clic. Todo queda en la bitácora del caso, en la del paciente y en la auditoría de seguridad.
 */
final class DoctorCaseIntake
{
    public const OPEN_CASE_STATUSES = ['ASIGNADO', 'EN SEGUIMIENTO'];

    public const OPERATION_PATIENT = 'REGISTRO DE PACIENTE';

    public const OPERATION_CASE = 'CREACIÓN Y ASIGNACIÓN DE CASO';

    public const ORIGIN = 'Telemedicina · Crear/Asignar Paciente';

    public const ACTIVE_ASSOCIATE_STATUSES = ['ACTIVO', 'ACTIVO-SIN-VAUCHER-ILS'];

    public const SEARCH_LIMIT = 20;

    private const SOURCE_LABELS = [
        'patient' => 'Paciente',
        'individual' => 'Individual',
        'corporate' => 'Corporativo',
        'associate' => 'Nuevos Negocios',
        'new' => 'Nuevo',
    ];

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
     * Qué hay con esa cédula: paciente (con sus casos abiertos), afiliado vigente sin ficha de
     * paciente (individual, corporativo o Nuevos Negocios), o nada.
     *
     * @return array{status: 'invalid'|'patient'|'affiliate'|'new', document: string, patient?: TelemedicinePatient, open_cases?: Collection<int, TelemedicineCase>, affiliate?: array{type: 'individual'|'corporate'|'associate', id: int, name: string, plan: string|null, sex: string|null, needs_sex: bool}}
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
            return ['status' => 'patient', 'document' => $normalized, 'patient' => $patient, 'open_cases' => self::openCases($patient)];
        }

        $affiliate = Affiliate::query()
            ->with('affiliation.plan:id,description')
            ->whereIn('nro_identificacion', $variants)
            ->where('status', 'ACTIVO')
            ->orderByDesc('id')
            ->first();

        if ($affiliate instanceof Affiliate) {
            return ['status' => 'affiliate', 'document' => $normalized, 'affiliate' => self::affiliatePayload('individual', $affiliate)];
        }

        $member = AffiliateCorporate::query()
            ->with('plan:id,description')
            ->whereIn('nro_identificacion', $variants)
            ->where('status', 'ACTIVO')
            ->orderByDesc('id')
            ->first();

        if ($member instanceof AffiliateCorporate) {
            return ['status' => 'affiliate', 'document' => $normalized, 'affiliate' => self::affiliatePayload('corporate', $member)];
        }

        $associate = CompanyAssociate::query()
            ->with('company:id,name')
            ->whereIn('identity_card', $variants)
            ->whereIn('status', self::ACTIVE_ASSOCIATE_STATUSES)
            ->orderByDesc('id')
            ->first();

        if ($associate instanceof CompanyAssociate) {
            return ['status' => 'affiliate', 'document' => $normalized, 'affiliate' => self::affiliatePayload('associate', $associate)];
        }

        return ['status' => 'new', 'document' => $normalized];
    }

    /**
     * Casos abiertos del paciente (ASIGNADO o EN SEGUIMIENTO), el más reciente primero.
     *
     * @return Collection<int, TelemedicineCase>
     */
    public static function openCases(TelemedicinePatient $patient): Collection
    {
        return TelemedicineCase::query()
            ->with('telemedicineDoctor:id,full_name')
            ->where('telemedicine_patient_id', $patient->getKey())
            ->whereIn('status', self::OPEN_CASE_STATUSES)
            ->latest('id')
            ->limit(50)
            ->get(['id', 'code', 'status', 'telemedicine_doctor_id', 'created_at']);
    }

    /**
     * ¿El texto es una cédula (12345678, V-12.345.678…) y no un nombre?
     */
    public static function isDocumentTerm(?string $term): bool
    {
        $normalized = TelemedicinePatientIdentity::normalizeDocument($term);

        return preg_match('/^[VEPJ]?-?\d{5,15}$/u', $normalized) === 1;
    }

    /**
     * Busca por cédula o por nombre en pacientes, afiliados individuales, corporativos y Nuevos
     * Negocios. Cada persona sale una vez: primero su ficha de paciente, luego su afiliación vigente.
     * Con una cédula que no está en ninguna parte ofrece registrarla como paciente nuevo.
     *
     * @return list<array{key: string, source: string, id: int|null, name: string, document: string, detail: string|null, active: bool, status: string|null, open_cases: int}>
     */
    public static function search(?string $term): array
    {
        $term = trim(preg_replace('/\s+/u', ' ', (string) $term) ?? '');

        if (mb_strlen($term) < 3 || mb_strlen($term) > 100) {
            return [];
        }

        $byDocument = self::isDocumentTerm($term);
        $digits = $byDocument ? (preg_replace('/\D+/', '', $term) ?? '') : '';
        $variants = $byDocument ? self::documentVariants($term) : [];
        $words = $byDocument ? [] : array_slice(array_values(array_filter(
            explode(' ', mb_strtolower($term)),
            fn (string $word): bool => mb_strlen($word) >= 2,
        )), 0, 5);

        if (! $byDocument && $words === []) {
            return [];
        }

        $match = function (Builder $query, string $documentColumn, string $nameExpression) use ($byDocument, $digits, $variants, $words): Builder {
            if ($byDocument) {
                return $query->where(fn (Builder $document) => $document
                    ->whereIn($documentColumn, $variants)
                    ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE({$documentColumn}, '.', ''), '-', ''), ' ', ''), ',', '') LIKE ?", ['%'.$digits.'%']));
            }

            foreach ($words as $word) {
                $query->whereRaw("{$nameExpression} LIKE ?", ['%'.addcslashes($word, '%_\\').'%']);
            }

            return $query;
        };

        $candidates = [];

        $patients = $match(TelemedicinePatient::query(), 'nro_identificacion', 'full_name')
            ->orderBy('id')->limit(self::SEARCH_LIMIT)
            ->get(['id', 'full_name', 'nro_identificacion', 'type_affiliation', 'name_corporate', 'age']);

        $openCounts = $patients->isEmpty() ? collect() : TelemedicineCase::query()
            ->whereIn('telemedicine_patient_id', $patients->modelKeys())
            ->whereIn('status', self::OPEN_CASE_STATUSES)
            ->selectRaw('telemedicine_patient_id, COUNT(*) AS total')
            ->groupBy('telemedicine_patient_id')
            ->pluck('total', 'telemedicine_patient_id');

        foreach ($patients as $patient) {
            $candidates[] = self::candidate('patient', (int) $patient->id, (string) $patient->full_name, $patient->nro_identificacion,
                collect([filled($patient->type_affiliation) ? (string) $patient->type_affiliation : 'Particular', $patient->name_corporate, filled($patient->age) ? $patient->age.' años' : null])->filter(fn (mixed $part): bool => filled($part))->implode(' · '),
                true, null, (int) ($openCounts[$patient->id] ?? 0));
        }

        $individuals = $match(Affiliate::query()->with('affiliation.plan:id,description'), 'nro_identificacion', 'full_name')
            ->orderByDesc('id')->limit(self::SEARCH_LIMIT)->get();

        foreach ($individuals as $affiliate) {
            $candidates[] = self::candidate('individual', (int) $affiliate->id, TelemedicinePatientDisplayName::fromAffiliate($affiliate), $affiliate->nro_identificacion,
                filled($plan = $affiliate->affiliation?->plan?->description) ? 'Plan '.$plan : null,
                strtoupper(trim((string) $affiliate->status)) === 'ACTIVO', (string) $affiliate->status);
        }

        $members = $match(AffiliateCorporate::query()->with(['plan:id,description', 'affiliationCorporate:id,name_corporate']), 'nro_identificacion', "CONCAT_WS(' ', first_name, last_name)")
            ->orderByDesc('id')->limit(self::SEARCH_LIMIT)->get();

        foreach ($members as $member) {
            $candidates[] = self::candidate('corporate', (int) $member->id, TelemedicinePatientDisplayName::fromAffiliateCorporate($member), $member->nro_identificacion,
                collect([$member->affiliationCorporate?->name_corporate, filled($member->plan?->description) ? 'Plan '.$member->plan->description : null])->filter(fn (mixed $part): bool => filled($part))->implode(' · ') ?: null,
                strtoupper(trim((string) $member->status)) === 'ACTIVO', (string) $member->status);
        }

        $associates = $match(CompanyAssociate::query()->with('company:id,name'), 'identity_card', 'full_name')
            ->orderByDesc('id')->limit(self::SEARCH_LIMIT)->get();

        foreach ($associates as $associate) {
            $candidates[] = self::candidate('associate', (int) $associate->id, trim((string) $associate->full_name), $associate->identity_card,
                $associate->company?->name,
                in_array(self::statusValue($associate->status), self::ACTIVE_ASSOCIATE_STATUSES, true), self::statusValue($associate->status));
        }

        $results = self::uniquePeople($candidates);

        $exact = false;

        if ($byDocument) {
            $exact = collect($results)->contains(fn (array $candidate): bool => self::documentDigits($candidate['document']) === $digits);
            usort($results, fn (array $a, array $b): int => [self::documentDigits($a['document']) === $digits ? 0 : 1, $a['rank'], $a['name']] <=> [self::documentDigits($b['document']) === $digits ? 0 : 1, $b['rank'], $b['name']]);

        } else {
            usort($results, fn (array $a, array $b): int => [$a['rank'], $a['name']] <=> [$b['rank'], $b['name']]);
        }

        $results = array_slice($results, 0, self::SEARCH_LIMIT);

        if ($byDocument && ! $exact) {
            $document = TelemedicinePatientIdentity::normalizeDocument($term);
            $results[] = self::candidate('new', null, 'Registrar paciente nuevo', $document, 'Cédula '.$document.' · Particular', true, null, 0);
        }

        return array_map(function (array $candidate): array {
            unset($candidate['rank']);

            return $candidate;
        }, $results);
    }

    /**
     * Opciones del buscador de la ventana: clave => etiqueta (HTML escapado).
     *
     * @return array<string, string>
     */
    public static function searchOptions(?string $term): array
    {
        $options = [];

        foreach (self::search($term) as $candidate) {
            $badge = $candidate['source'] === 'new'
                ? 'Nuevo'
                : (self::SOURCE_LABELS[$candidate['source']].(! $candidate['active'] ? ' · no vigente ('.($candidate['status'] ?: 'sin estatus').')' : ''));
            $extra = $candidate['open_cases'] > 0 ? ' · <strong>'.$candidate['open_cases'].' caso'.($candidate['open_cases'] === 1 ? '' : 's').' abierto'.($candidate['open_cases'] === 1 ? '' : 's').'</strong>' : '';
            $document = $candidate['source'] === 'new' ? '' : ' · C.I. '.e($candidate['document'] !== '' ? $candidate['document'] : 'sin cédula');

            $options[$candidate['key']] = '<span style="font-weight:600">'.e($candidate['name']).'</span>'.$document
                .'<br><span style="font-size:12px;opacity:.75">'.e($badge).(filled($candidate['detail']) ? ' · '.e((string) $candidate['detail']) : '').$extra.'</span>';
        }

        return $options;
    }

    /**
     * Etiqueta corta de lo elegido (texto plano), o null si ya no existe.
     */
    public static function selectionLabel(mixed $key): ?string
    {
        $resolved = self::resolve(is_string($key) ? $key : null);

        return match ($resolved['status']) {
            'patient' => trim((string) $resolved['patient']->full_name).' · C.I. '.($resolved['patient']->nro_identificacion ?: 'sin cédula').' · Paciente',
            'affiliate' => $resolved['affiliate']['name'].' · C.I. '.($resolved['document'] ?: 'sin cédula').' · '.self::SOURCE_LABELS[$resolved['affiliate']['type']],
            'inactive' => $resolved['prefill']['full_name'].' · C.I. '.$resolved['document'].' · '.self::SOURCE_LABELS[$resolved['source']].' no vigente',
            'new' => 'Paciente nuevo · C.I. '.$resolved['document'],
            default => null,
        };
    }

    /**
     * Qué eligió el médico en el buscador. Siempre se vuelve a consultar: si la persona ya tiene
     * ficha de paciente se usa esa (nunca se duplica), y una afiliación no vigente se registra como
     * particular con sus datos de partida.
     *
     * @return array{status: 'invalid'|'patient'|'affiliate'|'inactive'|'new', document: string, patient?: TelemedicinePatient, open_cases?: Collection<int, TelemedicineCase>, affiliate?: array<string, mixed>, source?: string, affiliation_status?: string, prefill?: array{full_name: string, birth_date: string|null, sex: string|null, phone: string|null, email: string|null}}
     */
    public static function resolve(?string $key): array
    {
        [$source, $reference] = array_pad(explode(':', trim((string) $key), 2), 2, '');

        if ($source === 'new') {
            return self::lookup($reference);
        }

        if ($source === 'patient' && ctype_digit($reference)) {
            $patient = TelemedicinePatient::query()->find((int) $reference);

            return $patient instanceof TelemedicinePatient
                ? ['status' => 'patient', 'document' => (string) $patient->nro_identificacion, 'patient' => $patient, 'open_cases' => self::openCases($patient)]
                : ['status' => 'invalid', 'document' => ''];
        }

        $record = ctype_digit($reference) ? match ($source) {
            'individual' => Affiliate::query()->with('affiliation.plan:id,description')->find((int) $reference),
            'corporate' => AffiliateCorporate::query()->with('plan:id,description')->find((int) $reference),
            'associate' => CompanyAssociate::query()->with('company:id,name')->find((int) $reference),
            default => null,
        } : null;

        if ($record === null) {
            return ['status' => 'invalid', 'document' => ''];
        }

        $rawDocument = (string) ($source === 'associate' ? $record->identity_card : $record->nro_identificacion);
        $document = TelemedicinePatientIdentity::normalizeDocument($rawDocument);
        $variants = self::documentVariants($rawDocument);

        if ($variants !== []) {
            $patient = TelemedicinePatient::query()->whereIn('nro_identificacion', $variants)->orderBy('id')->first();

            if ($patient instanceof TelemedicinePatient) {
                return ['status' => 'patient', 'document' => $document, 'patient' => $patient, 'open_cases' => self::openCases($patient)];
            }
        }

        $status = self::statusValue($record->status);
        $active = $source === 'associate' ? in_array($status, self::ACTIVE_ASSOCIATE_STATUSES, true) : $status === 'ACTIVO';

        if ($active) {
            return ['status' => 'affiliate', 'document' => $document, 'affiliate' => self::affiliatePayload($source, $record)];
        }

        if ($variants === [] || preg_match('/\d{5,}/', $document) !== 1) {
            return ['status' => 'invalid', 'document' => $document];
        }

        $payload = self::affiliatePayload($source, $record);

        return ['status' => 'inactive', 'document' => $document, 'source' => $source, 'affiliation_status' => $status !== '' ? $status : 'SIN ESTATUS', 'prefill' => [
            'full_name' => $payload['name'],
            'birth_date' => self::isoDate($record->birth_date),
            'sex' => $payload['sex'],
            'phone' => filled($record->phone) ? mb_substr(trim((string) $record->phone), 0, 30) : null,
            'email' => filled($record->email) && filter_var(trim((string) $record->email), FILTER_VALIDATE_EMAIL) ? trim((string) $record->email) : null,
        ]];
    }

    /**
     * @return array{type: string, id: int, name: string, plan: string|null, sex: string|null, needs_sex: bool}
     */
    private static function affiliatePayload(string $type, Affiliate|AffiliateCorporate|CompanyAssociate $record): array
    {
        $sex = TelemedicinePatientIdentity::normalizeSex($record->sex);

        return [
            'type' => $type,
            'id' => (int) $record->id,
            'name' => match (true) {
                $record instanceof Affiliate => TelemedicinePatientDisplayName::fromAffiliate($record),
                $record instanceof AffiliateCorporate => TelemedicinePatientDisplayName::fromAffiliateCorporate($record),
                default => trim((string) $record->full_name),
            },
            'plan' => match (true) {
                $record instanceof Affiliate => $record->affiliation?->plan?->description,
                $record instanceof AffiliateCorporate => $record->plan?->description,
                default => $record->company?->name,
            },
            'sex' => $sex,
            'needs_sex' => ! TelemedicinePatientIdentity::isCanonicalSex($sex),
        ];
    }

    /**
     * @return array{key: string, source: string, id: int|null, name: string, document: string, detail: string|null, active: bool, status: string|null, open_cases: int, rank: int}
     */
    private static function candidate(string $source, ?int $id, string $name, mixed $document, ?string $detail, bool $active, ?string $status, int $openCases = 0): array
    {
        $document = TelemedicinePatientIdentity::normalizeDocument(is_string($document) ? $document : null);
        $rank = match ($source) {
            'patient' => 0,
            'individual' => 1,
            'corporate' => 2,
            'associate' => 3,
            default => 9,
        } + ($active ? 0 : 4);

        return [
            'key' => $source === 'new' ? 'new:'.$document : $source.':'.$id,
            'source' => $source,
            'id' => $id,
            'name' => trim($name) !== '' ? mb_strtoupper(trim($name)) : 'SIN NOMBRE',
            'document' => $document,
            'detail' => filled($detail) ? $detail : null,
            'active' => $active,
            'status' => filled($status) ? strtoupper(trim($status)) : null,
            'open_cases' => $openCases,
            'rank' => $rank,
        ];
    }

    /**
     * Una fila por persona (misma cédula): gana la de mejor rango (paciente, luego afiliación vigente).
     *
     * @param  list<array<string, mixed>>  $candidates
     * @return list<array<string, mixed>>
     */
    private static function uniquePeople(array $candidates): array
    {
        $people = [];

        foreach ($candidates as $candidate) {
            $digits = self::documentDigits($candidate['document']);
            $identity = strlen($digits) >= 5 ? 'ci:'.$digits : $candidate['key'];

            if (! isset($people[$identity]) || $candidate['rank'] < $people[$identity]['rank']) {
                $people[$identity] = $candidate;
            }
        }

        return array_values($people);
    }

    /**
     * Estatus como texto (los de Nuevos Negocios vienen como enum).
     */
    private static function statusValue(mixed $status): string
    {
        return strtoupper(trim((string) ($status instanceof \BackedEnum ? $status->value : $status)));
    }

    private static function documentDigits(?string $document): string
    {
        return preg_replace('/\D+/', '', (string) $document) ?? '';
    }

    private static function isoDate(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $value = trim((string) $value);

        foreach (['d/m/Y', 'Y-m-d', 'd-m-Y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);

                if ($date !== false && $date->format($format) === $value && $date->isPast()) {
                    return $date->format('Y-m-d');
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }
    /**
     * Registra (si hace falta) al paciente y le crea el caso.
     *
     * @param  array<string, mixed>  $data  selection (o document), reason, doctor_id, address_mode (patient|other),
     *                                      y según el caso: datos del paciente nuevo, sex (afiliado sin sexo), dirección de atención
     * @return array{case: TelemedicineCase, patient: TelemedicinePatient, patient_created: bool, linked_affiliation: bool, other_open_cases: list<string>, data_changes: list<array{field: string, label: string, old: string|null, new: string|null}>}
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

        // La selección del buscador («patient:12», «individual:5», «new:12345678»…); «document» suelto se
        // trata como una cédula escrita.
        $selection = trim((string) ($data['selection'] ?? ''));
        $selection = $selection !== '' ? $selection : 'new:'.trim((string) ($data['document'] ?? ''));
        $chosen = self::resolve($selection);

        if ($chosen['status'] === 'invalid') {
            throw ValidationException::withMessages(['selection' => 'Elija al paciente en el buscador o escriba una cédula válida.']);
        }

        $assignee = TelemedicineDoctor::query()->findOrFail($doctorId);
        $digits = self::documentDigits($chosen['document']);
        $lock = Cache::lock('doctor-case-intake:'.(strlen($digits) >= 5 ? $digits : $selection), 20);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['selection' => 'Ya se está registrando un caso para este paciente. Espere unos segundos.']);
        }

        try {
            $result = DB::transaction(function () use ($user, $actor, $assignee, $data, $reason, $selection): array {
                // Siempre se vuelve a consultar dentro del candado: lo que vio el médico pudo cambiar.
                $lookup = self::resolve($selection);
                $patientCreated = false;
                $linked = false;
                $openBefore = collect();
                $origin = null;
                $dataBefore = null;

                if ($lookup['status'] === 'patient') {
                    $patient = $lookup['patient'];
                    // Un paciente puede tener varios casos abiertos: solo se deja constancia.
                    $openBefore = $lookup['open_cases'];
                    $dataBefore = TelemedicinePatientDataEditor::apply($patient, $data, TelemedicinePatientDataEditor::prefillForPatient($patient));
                } elseif ($lookup['status'] === 'affiliate') {
                    $prefill = TelemedicinePatientDataEditor::prefillForAffiliate($lookup['affiliate']);
                    $patient = self::patientFromAffiliate($lookup['affiliate'], $data, $user);
                    $patientCreated = true;
                    $linked = true;
                    $dataBefore = TelemedicinePatientDataEditor::apply($patient, $data, $prefill);
                } elseif ($lookup['status'] === 'new' || $lookup['status'] === 'inactive') {
                    $patient = self::createPatient($lookup['document'], $data, $user);
                    $patientCreated = true;

                    if ($lookup['status'] === 'inactive') {
                        $origin = 'Su afiliación '.mb_strtolower(self::SOURCE_LABELS[$lookup['source']]).' no está vigente ('.$lookup['affiliation_status'].').';
                    }
                } else {
                    throw ValidationException::withMessages(['selection' => 'Elija al paciente en el buscador o escriba una cédula válida.']);
                }

                if ($dataBefore !== null) {
                    $patient->refresh();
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
                        : 'Paciente registrado como particular (sin afiliación) desde '.self::ORIGIN.'.'.($origin !== null ? ' '.$origin : ''), $responsable, self::patientObservations($patient, $data));
                }

                $dataChanges = $dataBefore !== null
                    ? TelemedicinePatientDataAudit::record($patient, $dataBefore, $user, self::ORIGIN, $case, $responsable)
                    : [];
                $openCodes = $openBefore->pluck('code')->filter()->values()->all();

                self::log($patient, $case, self::OPERATION_CASE,
                    'Caso '.$case->code.' creado por '.$responsable.' y asignado a '.($toSelf ? 'sí mismo' : trim((string) $assignee->full_name)).'. Motivo: '.$reason
                        .($openCodes !== [] ? ' El paciente ya tenía '.count($openCodes).' caso'.(count($openCodes) === 1 ? '' : 's').' abierto'.(count($openCodes) === 1 ? '' : 's').': '.implode(', ', $openCodes).'.' : ''),
                    $responsable,
                    $attention['label']);

                return ['case' => $case, 'patient' => $patient, 'patient_created' => $patientCreated, 'linked_affiliation' => $linked, 'to_self' => $toSelf, 'address' => $attention['address_text'], 'open_before' => $openCodes, 'data_changes' => $dataChanges];
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['selection' => 'Otro usuario acaba de registrar esta cédula. Búsquela de nuevo.']);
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
            'selection' => $selection,
            'other_open_cases' => $result['open_before'],
            'patient_data_changed' => array_column($result['data_changes'], 'field'),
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
            'other_open_cases' => $result['open_before'],
            'data_changes' => $result['data_changes'],
        ];
    }

    /**
     * «Guardar datos del paciente» sin crear caso: corrige la ficha (y si aún no es paciente, la crea
     * desde su afiliación). Todo junto o nada, con la misma traza.
     *
     * @param  array<string, mixed>  $data  selection, campos pd_* y, si la afiliación no tiene sexo, sex
     * @return array{patient: TelemedicinePatient, patient_created: bool, changes: list<array{field: string, label: string, old: string|null, new: string|null}>}
     *
     * @throws ValidationException
     */
    public static function savePatientData(User $user, array $data): array
    {
        $actor = self::doctorFor($user) ?? throw ValidationException::withMessages(['selection' => 'Solo los médicos pueden corregir datos de pacientes aquí.']);
        $selection = trim((string) ($data['selection'] ?? ''));
        $chosen = self::resolve($selection);

        if (! in_array($chosen['status'], ['patient', 'affiliate'], true)) {
            throw ValidationException::withMessages(['selection' => 'Elija en el buscador al paciente o afiliado cuyos datos quiere corregir.']);
        }

        $digits = self::documentDigits($chosen['document']);
        $lock = Cache::lock('doctor-case-intake:'.(strlen($digits) >= 5 ? $digits : $selection), 20);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['selection' => 'Ya se está guardando algo de este paciente. Espere unos segundos.']);
        }

        $responsable = mb_substr(trim((string) ($actor->full_name ?: $user->name)), 0, 255);

        try {
            $result = DB::transaction(function () use ($user, $data, $selection, $responsable): array {
                $lookup = self::resolve($selection);
                $created = false;

                if ($lookup['status'] === 'patient') {
                    $patient = $lookup['patient'];
                    $before = TelemedicinePatientDataEditor::apply($patient, $data, TelemedicinePatientDataEditor::prefillForPatient($patient));
                } elseif ($lookup['status'] === 'affiliate') {
                    $prefill = TelemedicinePatientDataEditor::prefillForAffiliate($lookup['affiliate']);
                    $patient = self::patientFromAffiliate($lookup['affiliate'], $data, $user);
                    $created = true;
                    self::log($patient, null, self::OPERATION_PATIENT, 'Paciente registrado y vinculado a su afiliación '.($patient->code_affiliation ?: '').' ('.($patient->type_affiliation ?: '').') desde '.self::ORIGIN.'.', $responsable, 'Cédula '.$patient->nro_identificacion);
                    $before = TelemedicinePatientDataEditor::apply($patient, $data, $prefill);
                } else {
                    throw ValidationException::withMessages(['selection' => 'Elija en el buscador al paciente o afiliado cuyos datos quiere corregir.']);
                }

                $patient->refresh();
                $changes = $before !== null ? TelemedicinePatientDataAudit::record($patient, $before, $user, self::ORIGIN, null, $responsable) : [];

                return ['patient' => $patient, 'patient_created' => $created, 'changes' => $changes];
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['selection' => 'Otro usuario acaba de registrar esta cédula. Búsquela de nuevo.']);
        } finally {
            $lock->release();
        }

        return $result;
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

        $sexOverride = $affiliate['needs_sex'] ? $sex : null;
        $result = match ($affiliate['type']) {
            'individual' => AssociateAffiliateWithTelemedicinePatientService::run(Affiliate::query()->findOrFail($affiliate['id']), $user->name, $sexOverride),
            'corporate' => AssociateAffiliateCorporateWithTelemedicinePatientService::run(AffiliateCorporate::query()->findOrFail($affiliate['id']), $user->name, $sexOverride),
            default => AssociateCompanyAssociateWithTelemedicinePatientService::run(CompanyAssociate::query()->findOrFail($affiliate['id']), $user->name, $sexOverride),
        };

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

    private static function log(TelemedicinePatient $patient, ?TelemedicineCase $case, string $operation, string $description, string $responsable, string $observations): void
    {
        TelemedicineOperationsLog::query()->create([
            'telemedicine_patient_id' => (int) $patient->id,
            'telemedicine_case_id' => (int) ($case?->id ?? 0),
            'telemedicine_consultation_patient_id' => 0,
            'code_reference' => (string) ($case?->code ?? ''),
            'operation' => $operation,
            'description' => mb_substr($description, 0, 255),
            'status' => (string) ($case !== null ? ($case->status ?: 'ASIGNADO') : 'REGISTRO'),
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
