<?php

declare(strict_types=1);

namespace App\Support\Telemedicine;

use App\Models\City;
use App\Models\Country;
use App\Models\State;
use App\Models\TelemedicineCase;
use App\Models\TelemedicineOperationsLog;
use App\Models\TelemedicinePatient;
use App\Models\TelemedicinePatientDataChange;
use App\Models\TelemedicineRepresentative;
use App\Models\User;
use App\Support\SecurityAudit;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Traza de auditoría de los datos de un paciente de telemedicina: se toma una foto antes de guardar
 * ({@see snapshot()}) y, después, {@see record()} compara y deja cada campo cambiado con su valor
 * anterior y el nuevo:
 *
 * - `telemedicine_patient_data_changes`: una fila inmutable por campo, con los valores completos.
 * - Bitácora del paciente (`telemedicine_operations_logs`): un resumen, ligado al caso si lo hay.
 * - Auditoría de seguridad.
 *
 * Si nada cambió no escribe nada.
 */
final class TelemedicinePatientDataAudit
{
    public const OPERATION = 'ACTUALIZACIÓN DE DATOS DEL PACIENTE';

    /** @var array<string, string> campo => nombre para el usuario */
    public const FIELDS = [
        'full_name' => 'Nombre',
        'nro_identificacion' => 'Cédula',
        'birth_date' => 'Fecha de nacimiento',
        'sex' => 'Sexo',
        'phone' => 'Teléfono',
        'email' => 'Correo',
        'phone_contact' => 'Teléfono de contacto',
        'email_contact' => 'Correo de contacto',
        'address' => 'Dirección',
        'country_id' => 'País',
        'state_id' => 'Estado',
        'city_id' => 'Ciudad',
    ];

    /** @var array<string, string> */
    public const REPRESENTATIVE_FIELDS = [
        'full_name' => 'Representante: nombre',
        'nro_identificacion' => 'Representante: cédula',
        'phone' => 'Representante: teléfono',
        'email' => 'Representante: correo',
        'relationship' => 'Representante: parentesco',
    ];

    /**
     * Valores actuales del paciente (y de su representante) que se auditan.
     *
     * @return array<string, string|null>
     */
    public static function snapshot(TelemedicinePatient $patient): array
    {
        $values = [];

        foreach (array_keys(self::FIELDS) as $field) {
            $values[$field] = self::clean($patient->getAttribute($field));
        }

        $representative = self::representative($patient);

        foreach (array_keys(self::REPRESENTATIVE_FIELDS) as $field) {
            $values['representative.'.$field] = self::clean($representative?->getAttribute($field));
        }

        return $values;
    }

    /**
     * Compara la foto previa con el paciente guardado y deja la traza. Devuelve los cambios.
     *
     * @param  array<string, string|null>  $before
     * @return list<array{field: string, label: string, old: string|null, new: string|null}>
     */
    public static function record(TelemedicinePatient $patient, array $before, ?User $user, string $origin, ?TelemedicineCase $case = null, ?string $responsable = null): array
    {
        $after = self::snapshot($patient);
        $changes = [];

        foreach ($after as $field => $value) {
            $old = $before[$field] ?? null;

            if ($old === $value) {
                continue;
            }

            $label = self::FIELDS[$field] ?? self::REPRESENTATIVE_FIELDS[str_replace('representative.', '', $field)] ?? $field;
            $changes[] = ['field' => $field, 'label' => $label, 'old' => self::display($field, $old), 'new' => self::display($field, $value)];
        }

        if ($changes === []) {
            return [];
        }

        $batch = (string) Str::uuid();
        $who = mb_substr(trim((string) ($responsable ?: $user?->name ?: 'Sistema')), 0, 255);

        foreach ($changes as $change) {
            TelemedicinePatientDataChange::query()->create([
                'telemedicine_patient_id' => (int) $patient->id,
                'telemedicine_case_id' => $case?->id,
                'batch' => $batch,
                'field' => $change['field'],
                'label' => $change['label'],
                'old_value' => $change['old'],
                'new_value' => $change['new'],
                'origin' => mb_substr($origin, 0, 120),
                'user_id' => $user?->getKey(),
                'user_name' => $who,
            ]);
        }

        TelemedicineOperationsLog::query()->create([
            'telemedicine_patient_id' => (int) $patient->id,
            'telemedicine_case_id' => (int) ($case?->id ?? 0),
            'telemedicine_consultation_patient_id' => 0,
            'code_reference' => (string) ($case?->code ?? ''),
            'operation' => self::OPERATION,
            'description' => self::limit('Datos corregidos desde '.$origin.': '.implode(', ', array_column($changes, 'label')).'.'),
            'status' => (string) ($case?->status ?: 'REGISTRO'),
            'observations' => self::limit(self::summary($changes)),
            'responsable' => $who,
        ]);

        SecurityAudit::log('AUDIT_TELEMEDICINE_PATIENT_DATA_UPDATED', 'telemedicina.patient-data', [
            'telemedicine_patient_id' => (int) $patient->id,
            'telemedicine_case_id' => $case?->id,
            'batch' => $batch,
            'origin' => $origin,
            'changed_by' => $who,
            'changed_fields' => array_column($changes, 'field'),
            'changes' => $changes,
        ]);

        return $changes;
    }

    /**
     * Correcciones del paciente, la más reciente primero (pestaña Registro).
     *
     * @return list<array{date: string, label: string, old: string, new: string, origin: string, user: string, case: string}>
     */
    public static function history(mixed $patient, int $limit = 100): array
    {
        if (! $patient instanceof TelemedicinePatient || ! Schema::hasTable('telemedicine_patient_data_changes')) {
            return [];
        }

        $cases = [];

        return TelemedicinePatientDataChange::query()
            ->where('telemedicine_patient_id', $patient->getKey())
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(function (TelemedicinePatientDataChange $change) use (&$cases): array {
                $caseId = $change->telemedicine_case_id;

                if ($caseId !== null && ! array_key_exists($caseId, $cases)) {
                    $cases[$caseId] = (string) TelemedicineCase::query()->whereKey($caseId)->value('code');
                }

                return [
                    'date' => $change->created_at?->timezone(config('app.timezone'))->format('d/m/Y h:i A') ?? '—',
                    'label' => $change->label,
                    'old' => $change->old_value ?? '(vacío)',
                    'new' => $change->new_value ?? '(vacío)',
                    'origin' => $change->origin,
                    'user' => (string) $change->user_name,
                    'case' => $caseId !== null ? ($cases[$caseId] ?? '') : '',
                ];
            })
            ->all();
    }

    /**
     * @param  list<array{label: string, old: string|null, new: string|null}>  $changes
     */
    public static function summary(array $changes): string
    {
        return implode('; ', array_map(
            fn (array $change): string => $change['label'].': '.($change['old'] ?? '(vacío)').' → '.($change['new'] ?? '(vacío)'),
            $changes,
        ));
    }

    public static function representative(TelemedicinePatient $patient): ?TelemedicineRepresentative
    {
        if (! Schema::hasTable((new TelemedicineRepresentative)->getTable())) {
            return null;
        }

        return TelemedicineRepresentative::query()->where('telemedicine_patient_id', $patient->getKey())->orderBy('id')->first();
    }

    private static function clean(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) ($value instanceof \BackedEnum ? $value->value : $value));

        return $value !== '' ? $value : null;
    }

    /**
     * Valor legible: países, estados y ciudades por su nombre.
     */
    private static function display(string $field, ?string $value): ?string
    {
        if ($value === null || ! ctype_digit($value)) {
            return $value;
        }

        $name = match ($field) {
            'country_id' => Country::query()->whereKey((int) $value)->value('name'),
            'state_id' => State::query()->whereKey((int) $value)->value('definition'),
            'city_id' => City::query()->whereKey((int) $value)->value('definition'),
            default => null,
        };

        return filled($name) ? $name.' (#'.$value.')' : $value;
    }

    private static function limit(string $text): string
    {
        return mb_strlen($text) > 255 ? mb_substr($text, 0, 254).'…' : $text;
    }
}
