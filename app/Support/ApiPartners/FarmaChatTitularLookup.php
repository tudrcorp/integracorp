<?php

declare(strict_types=1);

namespace App\Support\ApiPartners;

use App\Enums\PersonIdentitySource;
use App\Models\Affiliate;
use App\Models\AffiliateCorporate;
use App\Models\CompanyAssociate;
use App\Models\Plan;
use App\Models\TelemedicinePatient;
use App\Support\Affiliations\PersonIdentity\PersonIdentityIndex;
use App\Support\Affiliations\PersonIdentity\PersonIdentityNormalizer;
use App\Support\Affiliations\PersonIdentity\PersonIdentityRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * FarmaChat (farmasysdoc) identifica al titular que escribe por medicamentos: con la cédula busca a la persona en
 * las tres poblaciones (individual, corporativo, Nuevos Negocios) y en los pacientes de telemedicina.
 *
 * Devuelve lo mínimo para la «ficha»: si está registrado, el tipo de afiliación, la empresa o convenio, el plan y si
 * está vigente. Sin registro, FarmaChat lo trata como RETAIL. Nunca devuelve teléfonos, correos ni datos clínicos.
 */
final class FarmaChatTitularLookup
{
    public const RETAIL = 'RETAIL';

    private const MAX_MATCHES = 5;

    /**
     * @return array{
     *     encontrado: bool,
     *     clasificacion: string,
     *     cedula: string,
     *     titular: array{nombre: string, tipo: string, tipo_etiqueta: string, empresa: ?string, plan: ?string, vigente: bool, estado: string, codigo: ?string}|null,
     *     otros_registros: int,
     *     paciente_telemedicina_id: int|null
     * }
     */
    public static function find(string $document): array
    {
        $key = PersonIdentityNormalizer::documentKey($document);
        $digits = (string) preg_replace('/\D+/', '', $document);

        $records = $key === null ? [] : self::records($key, $digits);
        usort($records, static fn (array $a, array $b): int => [$b['vigente'], self::weight($b['tipo'])] <=> [$a['vigente'], self::weight($a['tipo'])]);

        $patientId = $key !== null && $digits !== '' ? TelemedicinePatient::query()
            ->whereIn('nro_identificacion', array_values(array_unique([$digits, ltrim($digits, '0')])))
            ->orderByDesc('id')
            ->value('id') : null;

        $best = $records[0] ?? null;

        return [
            'encontrado' => $best !== null,
            'clasificacion' => $best !== null ? $best['tipo'] : self::RETAIL,
            'cedula' => $digits,
            'titular' => $best,
            'otros_registros' => max(0, count($records) - 1),
            'paciente_telemedicina_id' => $patientId !== null ? (int) $patientId : null,
        ];
    }

    /**
     * @return list<array{nombre: string, tipo: string, tipo_etiqueta: string, empresa: ?string, plan: ?string, vigente: bool, estado: string, codigo: ?string}>
     */
    private static function records(string $key, string $digits): array
    {
        $out = [];

        foreach (PersonIdentitySource::cases() as $source) {
            /** @var class-string<Affiliate|AffiliateCorporate|CompanyAssociate> $class */
            $class = $source->modelClass();
            $query = $class::query();

            if (PersonIdentityIndex::isAvailable(new $class)) {
                $query->where(PersonIdentityIndex::DOCUMENT_COLUMN, $key);
            } elseif ($digits !== '') {
                $query->whereIn($source->documentColumn(), array_values(array_unique([$digits, ltrim($digits, '0')])));
            } else {
                continue;
            }

            foreach ($query->orderByDesc('id')->limit(self::MAX_MATCHES)->get() as $model) {
                $out[] = self::row($source, $model);
            }
        }

        return $out;
    }

    /**
     * @return array{nombre: string, tipo: string, tipo_etiqueta: string, empresa: ?string, plan: ?string, vigente: bool, estado: string, codigo: ?string}
     */
    private static function row(PersonIdentitySource $source, Model $model): array
    {
        $record = PersonIdentityRecord::fromModel($model);
        $planId = (int) ($model->getAttribute('plan_id') ?? 0);
        $plan = $planId > 0 ? Plan::query()->whereKey($planId)->value('description') : null;

        return [
            'nombre' => $record->name,
            'tipo' => $source->value,
            'tipo_etiqueta' => $source->label(),
            'empresa' => $source === PersonIdentitySource::Individual ? null : (trim($record->parentName) !== '' ? trim($record->parentName) : null),
            'plan' => is_string($plan) && trim($plan) !== '' ? trim($plan) : null,
            'vigente' => $record->isActive(),
            'estado' => $record->status !== '' ? $record->status : 'SIN ESTADO',
            'codigo' => $record->parentCode !== '' && $source !== PersonIdentitySource::Associate ? $record->parentCode : null,
        ];
    }

    /**
     * A igual vigencia, primero el convenio corporativo (es el que trae condiciones de medicamentos).
     */
    private static function weight(string $type): int
    {
        return match ($type) {
            PersonIdentitySource::Corporate->value => 3,
            PersonIdentitySource::Individual->value => 2,
            default => 1,
        };
    }
}
