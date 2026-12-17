<?php

declare(strict_types=1);

namespace App\Support\Telemedicine;

use App\Models\Affiliate;
use App\Models\AffiliateCorporate;
use App\Models\City;
use App\Models\CompanyAssociate;
use App\Models\Region;
use App\Models\State;
use App\Models\TelemedicinePatient;
use App\Models\TelemedicineRepresentative;
use Illuminate\Validation\ValidationException;

/**
 * Corrección de los datos de un paciente desde «Crear/Asignar Paciente». El formulario usa campos
 * `pd_*`; el valor de partida que vio el médico ({@see prefillForPatient()} / {@see prefillForAffiliate()})
 * se recalcula en el servidor y solo se aplican los campos que el médico cambió: lo demás queda
 * intacto. Los datos de la afiliación (plan, tipo, empresa, código, estatus) no se tocan nunca.
 *
 * La traza la deja {@see TelemedicinePatientDataAudit}: el llamador toma la foto que devuelve
 * {@see apply()} y llama a `record()` cuando ya conoce el caso.
 */
final class TelemedicinePatientDataEditor
{
    /** @var list<string> */
    public const FIELDS = [
        'pd_full_name', 'pd_nro_identificacion', 'pd_birth_date', 'pd_sex', 'pd_phone', 'pd_email',
        'pd_phone_contact', 'pd_email_contact', 'pd_address', 'pd_country_id', 'pd_state_id', 'pd_city_id',
        'pd_re_full_name', 'pd_re_nro_identificacion', 'pd_re_phone', 'pd_re_email', 'pd_re_relationship',
    ];

    public const RELATIONSHIPS = ['MADRE' => 'MADRE', 'PADRE' => 'PADRE', 'TUTOR LEGAL' => 'TUTOR LEGAL', 'ABUELO' => 'ABUELO', 'ABUELA' => 'ABUELA', 'OTRO' => 'OTRO'];

    /**
     * @return array<string, mixed>
     */
    public static function prefillForPatient(TelemedicinePatient $patient): array
    {
        $representative = TelemedicinePatientDataAudit::representative($patient);
        [$countryId, $stateId, $cityId] = self::coherentLocation($patient->country_id, $patient->state_id, $patient->city_id);

        return [
            'pd_full_name' => $patient->full_name,
            'pd_nro_identificacion' => $patient->nro_identificacion,
            'pd_birth_date' => TelemedicinePatientBirthDate::parse($patient->birth_date)?->format('Y-m-d'),
            'pd_sex' => TelemedicinePatientIdentity::normalizeSex($patient->sex),
            'pd_phone' => $patient->phone,
            'pd_email' => $patient->email,
            'pd_phone_contact' => $patient->phone_contact,
            'pd_email_contact' => $patient->email_contact,
            'pd_address' => $patient->address,
            'pd_country_id' => $countryId,
            'pd_state_id' => $stateId,
            'pd_city_id' => $cityId,
            'pd_re_full_name' => $representative?->full_name,
            'pd_re_nro_identificacion' => $representative?->nro_identificacion,
            'pd_re_phone' => $representative?->phone,
            'pd_re_email' => $representative?->email,
            'pd_re_relationship' => $representative?->relationship,
        ];
    }

    /**
     * Lo que trae la afiliación de alguien que aún no es paciente (punto de partida de la ficha).
     *
     * @param  array{type: string, id: int, name: string, sex: string|null}  $affiliate
     * @return array<string, mixed>
     */
    public static function prefillForAffiliate(array $affiliate): array
    {
        $record = match ($affiliate['type']) {
            'individual' => Affiliate::query()->find($affiliate['id']),
            'corporate' => AffiliateCorporate::query()->find($affiliate['id']),
            'associate' => CompanyAssociate::query()->with('state:id,country_id')->find($affiliate['id']),
            default => null,
        };

        if ($record === null) {
            return [];
        }

        [$countryId, $stateId, $cityId] = self::coherentLocation(
            $record instanceof CompanyAssociate ? $record->state?->country_id : $record->getAttribute('country_id'),
            $record->getAttribute('state_id'),
            $record->getAttribute('city_id'),
        );

        return [
            'pd_full_name' => $affiliate['name'],
            'pd_nro_identificacion' => $record instanceof CompanyAssociate ? $record->identity_card : $record->nro_identificacion,
            'pd_birth_date' => TelemedicinePatientBirthDate::parse($record->birth_date)?->format('Y-m-d'),
            'pd_sex' => $affiliate['sex'],
            'pd_phone' => $record->phone,
            'pd_email' => $record->email,
            'pd_phone_contact' => null,
            'pd_email_contact' => null,
            'pd_address' => $record->getAttribute('address'),
            'pd_country_id' => $countryId,
            'pd_state_id' => $stateId,
            'pd_city_id' => $cityId,
            'pd_re_full_name' => null,
            'pd_re_nro_identificacion' => null,
            'pd_re_phone' => null,
            'pd_re_email' => null,
            'pd_re_relationship' => null,
        ];
    }

    /**
     * Campos que el médico cambió respecto al punto de partida.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $prefill
     * @return array<string, string|null>
     */
    public static function touched(array $input, array $prefill): array
    {
        $touched = [];

        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $input)) {
                continue;
            }

            $new = self::text($input[$field]);

            if ($new !== self::text($prefill[$field] ?? null)) {
                $touched[$field] = $new;
            }
        }

        return $touched;
    }

    /**
     * Valida y guarda en el paciente los campos que el médico cambió. Devuelve la foto previa para
     * la traza, o null si no cambió nada. Debe llamarse dentro de una transacción.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $prefill
     * @return array<string, string|null>|null
     *
     * @throws ValidationException con mensajes para el médico (claves `pd_*`)
     */
    public static function apply(TelemedicinePatient $patient, array $input, array $prefill): ?array
    {
        $touched = self::touched($input, $prefill);

        if ($touched === []) {
            return null;
        }

        $patient = TelemedicinePatient::query()->lockForUpdate()->findOrFail($patient->getKey());
        $before = TelemedicinePatientDataAudit::snapshot($patient);
        $errors = [];
        $attributes = [];

        if (array_key_exists('pd_full_name', $touched)) {
            if ($touched['pd_full_name'] === null) {
                $errors['pd_full_name'] = 'Escriba el nombre y apellido del paciente.';
            } else {
                $attributes['full_name'] = mb_strtoupper(mb_substr($touched['pd_full_name'], 0, 255));
            }
        }

        if (array_key_exists('pd_nro_identificacion', $touched)) {
            $document = TelemedicinePatientIdentity::normalizeDocument($touched['pd_nro_identificacion']);

            if ($document === '' || mb_strlen($document) < 5 || mb_strlen($document) > 20) {
                $errors['pd_nro_identificacion'] = 'Escriba una cédula válida (entre 5 y 20 caracteres).';
            } else {
                $taken = TelemedicinePatient::query()
                    ->whereIn('nro_identificacion', DoctorCaseIntake::documentVariants($document))
                    ->whereKeyNot($patient->getKey())
                    ->first(['id', 'code', 'full_name']);

                if ($taken !== null) {
                    $errors['pd_nro_identificacion'] = 'La cédula '.$document.' ya es de otro paciente ('.trim((string) $taken->full_name).($taken->code ? ', '.$taken->code : '').'). No se guardó.';
                } else {
                    $attributes['nro_identificacion'] = $document;
                }
            }
        }

        if (array_key_exists('pd_birth_date', $touched)) {
            $birthDate = TelemedicinePatientBirthDate::parse($touched['pd_birth_date']);

            if ($birthDate === null || $birthDate->isFuture() || $birthDate->age > 120) {
                $errors['pd_birth_date'] = 'La fecha de nacimiento no es válida.';
            } else {
                $attributes['birth_date'] = $birthDate->format('d/m/Y');
                $attributes['age'] = $birthDate->age;
            }
        }

        if (array_key_exists('pd_sex', $touched)) {
            $sex = TelemedicinePatientIdentity::normalizeSex($touched['pd_sex']);

            if (! TelemedicinePatientIdentity::isCanonicalSex($sex)) {
                $errors['pd_sex'] = 'Indique el sexo.';
            } else {
                $attributes['sex'] = $sex;
            }
        }

        foreach (['pd_phone' => ['phone', 'Escriba el teléfono del paciente.'], 'pd_address' => ['address', 'Escriba la dirección del paciente.']] as $field => [$column, $message]) {
            if (array_key_exists($field, $touched)) {
                if ($touched[$field] === null) {
                    $errors[$field] = $message;
                } else {
                    $attributes[$column] = mb_substr($touched[$field], 0, $column === 'address' ? 2000 : 255);
                }
            }
        }

        if (array_key_exists('pd_phone_contact', $touched)) {
            $attributes['phone_contact'] = $touched['pd_phone_contact'] !== null ? mb_substr($touched['pd_phone_contact'], 0, 255) : null;
        }

        foreach (['pd_email' => 'email', 'pd_email_contact' => 'email_contact'] as $field => $column) {
            if (array_key_exists($field, $touched)) {
                $email = $touched[$field] !== null ? mb_strtolower($touched[$field]) : null;

                if ($email !== null && (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
                    $errors[$field] = 'Escriba un correo válido (ej.: nombre@dominio.com) o déjelo vacío.';
                } else {
                    $attributes[$column] = $email;
                }
            }
        }

        if (array_intersect_key($touched, array_flip(['pd_country_id', 'pd_state_id', 'pd_city_id'])) !== []) {
            $location = self::location($input, $errors);

            if ($location !== null) {
                $attributes = [...$attributes, ...$location];
            }
        }

        $representative = self::representativeChanges($touched, $input, $errors);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($attributes !== []) {
            $patient->forceFill($attributes)->save();
        }

        if ($representative !== null) {
            $current = TelemedicinePatientDataAudit::representative($patient);

            if ($current instanceof TelemedicineRepresentative) {
                $current->forceFill($representative)->save();
            } else {
                TelemedicineRepresentative::query()->create(['telemedicine_patient_id' => $patient->id, ...$representative]);
            }
        }

        return $before;
    }

    /**
     * País, estado y ciudad van juntos y deben ser coherentes; la región sale del estado.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $errors
     * @return array<string, int|string|null>|null
     */
    private static function location(array $input, array &$errors): ?array
    {
        $countryId = (int) ($input['pd_country_id'] ?? 0);
        $stateId = (int) ($input['pd_state_id'] ?? 0);
        $cityId = (int) ($input['pd_city_id'] ?? 0);

        if ($countryId <= 0 || $stateId <= 0 || $cityId <= 0) {
            $errors['pd_city_id'] = 'Elija país, estado y ciudad.';

            return null;
        }

        $state = State::query()->whereKey($stateId)->where('country_id', $countryId)->first(['id', 'region_id']);
        $cityMatches = City::query()->whereKey($cityId)->where('state_id', $stateId)->exists();

        if ($state === null || ! $cityMatches) {
            $errors['pd_city_id'] = 'La ciudad no corresponde al estado o el estado al país. Elíjalos de nuevo.';

            return null;
        }

        return [
            'country_id' => $countryId,
            'state_id' => $stateId,
            'city_id' => $cityId,
            'region' => $state->region_id !== null ? Region::query()->whereKey($state->region_id)->value('definition') : null,
        ];
    }

    /**
     * @param  array<string, string|null>  $touched
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $errors
     * @return array<string, string|null>|null
     */
    private static function representativeChanges(array $touched, array $input, array &$errors): ?array
    {
        if (! self::representativesEnabled() || array_intersect_key($touched, array_flip(['pd_re_full_name', 'pd_re_nro_identificacion', 'pd_re_phone', 'pd_re_email', 'pd_re_relationship'])) === []) {
            return null;
        }

        $values = [
            'full_name' => self::text($input['pd_re_full_name'] ?? null),
            'nro_identificacion' => self::text($input['pd_re_nro_identificacion'] ?? null),
            'phone' => self::text($input['pd_re_phone'] ?? null),
            'email' => self::text($input['pd_re_email'] ?? null),
            'relationship' => self::text($input['pd_re_relationship'] ?? null),
        ];

        foreach (['full_name' => 'Escriba el nombre del representante.', 'nro_identificacion' => 'Escriba la cédula del representante.', 'phone' => 'Escriba el teléfono del representante.', 'relationship' => 'Indique el parentesco del representante.'] as $field => $message) {
            if ($values[$field] === null) {
                $errors['pd_re_'.$field] = $message;
            }
        }

        if ($values['relationship'] !== null && ! array_key_exists($values['relationship'], self::RELATIONSHIPS)) {
            $errors['pd_re_relationship'] = 'Indique el parentesco del representante.';
        }

        if ($values['email'] !== null && filter_var($values['email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['pd_re_email'] = 'Escriba un correo válido para el representante o déjelo vacío.';
        }

        return [
            'full_name' => $values['full_name'] !== null ? mb_substr($values['full_name'], 0, 255) : null,
            'nro_identificacion' => $values['nro_identificacion'] !== null ? mb_substr($values['nro_identificacion'], 0, 30) : null,
            'phone' => $values['phone'] !== null ? mb_substr($values['phone'], 0, 255) : null,
            'email' => $values['email'] !== null ? mb_substr(mb_strtolower($values['email']), 0, 255) : null,
            'relationship' => $values['relationship'],
        ];
    }

    /**
     * Ubicación que el formulario puede mostrar: completa el estado y el país desde la ciudad (o el
     * país desde el estado) y descarta lo que no cuadra, para no mostrar una ciudad que no se puede
     * elegir.
     *
     * @return array{0: int|null, 1: int|null, 2: int|null}
     */
    public static function coherentLocation(mixed $countryId, mixed $stateId, mixed $cityId): array
    {
        $id = fn (mixed $value): ?int => is_numeric($value) && (int) $value > 0 ? (int) $value : null;
        [$countryId, $stateId, $cityId] = [$id($countryId), $id($stateId), $id($cityId)];

        if ($cityId !== null) {
            $city = City::query()->whereKey($cityId)->first(['id', 'state_id', 'country_id']);

            if ($city === null || ($stateId !== null && (int) $city->state_id !== $stateId) || ($countryId !== null && (int) $city->country_id !== $countryId)) {
                $cityId = null;
            } else {
                $stateId ??= (int) $city->state_id;
                $countryId ??= (int) $city->country_id;
            }
        }

        if ($stateId !== null) {
            $state = State::query()->whereKey($stateId)->first(['id', 'country_id']);

            if ($state === null || ($countryId !== null && (int) $state->country_id !== $countryId)) {
                [$stateId, $cityId] = [null, null];
            } else {
                $countryId ??= (int) $state->country_id;
            }
        }

        return [$countryId, $stateId, $cityId];
    }

    public static function representativesEnabled(): bool
    {
        return once(fn (): bool => \Illuminate\Support\Facades\Schema::hasTable((new TelemedicineRepresentative)->getTable()));
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null || is_array($value)) {
            return null;
        }

        $value = trim((string) ($value instanceof \BackedEnum ? $value->value : $value));

        return $value !== '' ? $value : null;
    }
}
