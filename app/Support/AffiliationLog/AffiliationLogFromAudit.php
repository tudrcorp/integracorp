<?php

declare(strict_types=1);

namespace App\Support\AffiliationLog;

use App\Models\AffiliationLogEntry as Entry;
use App\Models\DataChangeAudit;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Lleva a la bitácora de afiliaciones los cambios que ya registra la auditoría general
 * (afiliación, afiliados, ventas y cuotas de cobranza), en palabras de negocio: «Afiliado
 * Ana Pérez: se actualizó Plan, Tarifa», «Cuota 0045 pasó de PENDIENTE a PAGADA».
 */
final class AffiliationLogFromAudit
{
    /** Entidades de la auditoría que tocan una afiliación. */
    public const ENTITIES = ['affiliation', 'affiliate', 'affiliation_corporate', 'affiliate_corporate', 'sale', 'collection'];

    /** Campos del voucher ILS en el afiliado. */
    private const VOUCHER_FIELDS = ['vaucherIls', 'document_ils', 'dateInit', 'dateEnd'];

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes  cambios ya limpios de la auditoría
     * @param  array{id?: int|null, name?: string|null}|null  $actor
     */
    public static function project(
        string $entity,
        int $entityId,
        ?string $label,
        string $event,
        array $changes,
        ?string $dedupeKey = null,
        ?DateTimeInterface $occurredAt = null,
        ?array $actor = null,
        ?string $source = null,
    ): bool {
        if (! in_array($entity, self::ENTITIES, true) || $changes === []) {
            return false;
        }

        // Un cambio solo de campos técnicos (llaves de búsqueda, candados) no es un hecho de negocio.
        if ($event === DataChangeAudit::EVENT_UPDATED && AffiliationLogger::changeList($changes) === []) {
            return false;
        }

        $entry = match ($entity) {
            'affiliation' => self::affiliation(Entry::TYPE_INDIVIDUAL, $entityId, $event, $changes),
            'affiliation_corporate' => self::affiliation(Entry::TYPE_CORPORATE, $entityId, $event, $changes),
            'affiliate' => self::affiliate(Entry::TYPE_INDIVIDUAL, $entityId, $label, $event, $changes),
            'affiliate_corporate' => self::affiliate(Entry::TYPE_CORPORATE, $entityId, $label, $event, $changes),
            'sale' => self::sale($entityId, $label, $event, $changes),
            'collection' => self::collection($entityId, $label, $event, $changes),
        };

        if ($entry === null) {
            return false;
        }

        return AffiliationLogger::record(
            $entry['type'],
            $entry['id'],
            $entry['category'],
            $entity.'.'.$event,
            $entry['title'],
            array_filter([
                'changes' => AffiliationLogger::changeList($changes, $event === DataChangeAudit::EVENT_CREATED ? 25 : 40),
                'group' => $entry['group'] ?? null,
            ], fn (mixed $value): bool => $value !== null),
            $entry['affiliate_id'] ?? null,
            $entry['affiliate_name'] ?? null,
            $dedupeKey,
            $occurredAt,
            $actor,
            $source,
        );
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @return array{type: string, id: int, category: string, title: string}
     */
    private static function affiliation(string $type, int $id, string $event, array $changes): array
    {
        $noun = $type === Entry::TYPE_CORPORATE ? 'Afiliación corporativa' : 'Afiliación';

        if (isset($changes['status']) && $event === DataChangeAudit::EVENT_UPDATED) {
            $others = AffiliationLogger::changeList(array_diff_key($changes, ['status' => true]));

            return [
                'type' => $type,
                'id' => $id,
                'category' => 'estatus',
                'title' => 'Estatus de la afiliación: '.self::value($changes['status']['old']).' → '.self::value($changes['status']['new'])
                    .($others !== [] ? ' (también: '.AffiliationLogger::fieldNames($others).')' : ''),
            ];
        }

        return [
            'type' => $type,
            'id' => $id,
            'category' => 'datos',
            'title' => match ($event) {
                DataChangeAudit::EVENT_CREATED => $noun.' creada',
                DataChangeAudit::EVENT_DELETED => $noun.' eliminada',
                DataChangeAudit::EVENT_RESTORED => $noun.' restaurada',
                DataChangeAudit::EVENT_REVERTED => 'Se revirtió un cambio: '.AffiliationLogger::fieldNames(AffiliationLogger::changeList($changes)),
                default => 'Se actualizó: '.AffiliationLogger::fieldNames(AffiliationLogger::changeList($changes)),
            },
        ];
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @return array{type: string, id: int, category: string, title: string, affiliate_id: int, affiliate_name: string}|null
     */
    private static function affiliate(string $type, int $affiliateId, ?string $label, string $event, array $changes): ?array
    {
        $parentField = $type === Entry::TYPE_CORPORATE ? 'affiliation_corporate_id' : 'affiliation_id';
        $affiliationId = (int) ($changes[$parentField]['new'] ?? $changes[$parentField]['old'] ?? 0);
        $name = self::nameFromChanges($type, $changes);

        // Solo se consulta la base si el cambio no trae la afiliación o el nombre.
        if ($affiliationId <= 0 || $name === '') {
            $known = AffiliationLogger::affiliate($type, $affiliateId);
            $affiliationId = $affiliationId > 0 ? $affiliationId : (int) ($known['affiliation_id'] ?? 0);
            $name = $name !== '' ? $name : trim((string) ($known['name'] ?? $label ?? ''));
        }

        if ($affiliationId <= 0) {
            return null;
        }

        $name = $name !== '' ? $name : 'Afiliado #'.$affiliateId;
        $base = ['type' => $type, 'id' => $affiliationId, 'affiliate_id' => $affiliateId, 'affiliate_name' => $name];

        if ($event === DataChangeAudit::EVENT_CREATED) {
            return $base + ['category' => 'afiliados', 'title' => 'Afiliado incluido: '.$name, 'group' => 'inclusion'];
        }

        if ($event === DataChangeAudit::EVENT_DELETED) {
            return $base + ['category' => 'afiliados', 'title' => 'Afiliado eliminado: '.$name, 'group' => 'exclusion'];
        }

        if ($event === DataChangeAudit::EVENT_RESTORED) {
            return $base + ['category' => 'afiliados', 'title' => 'Afiliado restaurado: '.$name];
        }

        $relevant = array_intersect_key($changes, array_flip(array_column(AffiliationLogger::changeList($changes), 'field')));
        $voucher = array_intersect_key($relevant, array_flip(self::VOUCHER_FIELDS));

        if ($voucher !== [] && count($voucher) === count($relevant)) {
            $loaded = filled($changes['document_ils']['new'] ?? null) || filled($changes['vaucherIls']['new'] ?? null);

            return $base + [
                'category' => 'vouchers',
                'title' => ($loaded ? 'Voucher ILS cargado o actualizado para ' : 'Voucher ILS retirado de ').$name
                    .(filled($changes['vaucherIls']['new'] ?? null) ? ' (código '.$changes['vaucherIls']['new'].')' : ''),
            ];
        }

        if (isset($changes['status'])) {
            $exclusion = in_array(mb_strtoupper((string) $changes['status']['new']), ['INACTIVO', 'INACTIVA', 'EXCLUIDO', 'EXCLUIDA', 'BAJA', 'ANULADO', 'ANULADA'], true);

            return $base + [
                'category' => 'afiliados',
                'title' => ($exclusion ? 'Afiliado excluido: ' : 'Afiliado '.$name.': ').($exclusion ? $name.' (' : '').self::value($changes['status']['old']).' → '.self::value($changes['status']['new']).($exclusion ? ')' : ''),
                'group' => count($relevant) === 1 ? 'status:'.mb_strtoupper(self::value($changes['status']['new'])) : null,
            ];
        }

        return $base + [
            'category' => 'afiliados',
            'title' => 'Afiliado '.$name.': se actualizó '.AffiliationLogger::fieldNames(AffiliationLogger::changeList($changes)),
        ];
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @return array{type: string, id: int, category: string, title: string}|null
     */
    private static function sale(int $id, ?string $label, string $event, array $changes): ?array
    {
        $owner = AffiliationLogger::affiliationForCode(self::code('sales', $id, $changes));

        if ($owner === null) {
            return null;
        }

        $invoice = trim((string) ($changes['invoice_number']['new'] ?? $label ?? ''));
        $suffix = $invoice !== '' ? ' (factura '.$invoice.')' : '';

        return $owner + [
            'category' => 'pagos',
            'title' => match ($event) {
                DataChangeAudit::EVENT_CREATED => 'Venta registrada'.$suffix.' por US$ '.AffiliationLogger::money($changes['total_amount']['new'] ?? 0),
                DataChangeAudit::EVENT_DELETED => 'Venta eliminada'.$suffix,
                default => 'Venta'.$suffix.': se actualizó '.AffiliationLogger::fieldNames(AffiliationLogger::changeList($changes)),
            },
        ];
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @return array{type: string, id: int, category: string, title: string}|null
     */
    private static function collection(int $id, ?string $label, string $event, array $changes): ?array
    {
        $owner = AffiliationLogger::affiliationForCode(self::code('collections', $id, $changes));

        if ($owner === null) {
            return null;
        }

        $number = trim((string) ($changes['collection_invoice_number']['new'] ?? $label ?? ''));
        $name = 'Cuota'.($number !== '' ? ' '.$number : '');

        if ($event === DataChangeAudit::EVENT_CREATED) {
            $due = $changes['expiration_date']['new'] ?? $changes['next_payment_date']['new'] ?? null;

            return $owner + [
                'category' => 'cobranza',
                'title' => $name.' generada por US$ '.AffiliationLogger::money($changes['total_amount']['new'] ?? 0).($due !== null ? ', vence '.self::value($due) : ''),
            ];
        }

        if ($event === DataChangeAudit::EVENT_DELETED) {
            return $owner + ['category' => 'cobranza', 'title' => $name.' eliminada'];
        }

        if (isset($changes['status'])) {
            return $owner + ['category' => 'cobranza', 'title' => $name.': '.self::value($changes['status']['old']).' → '.self::value($changes['status']['new'])];
        }

        return $owner + ['category' => 'cobranza', 'title' => $name.': se actualizó '.AffiliationLogger::fieldNames(AffiliationLogger::changeList($changes))];
    }

    /**
     * Código de afiliación de una venta o cuota: el del cambio, o el guardado en la fila.
     *
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    private static function code(string $table, int $id, array $changes): string
    {
        $code = $changes['affiliation_code']['new'] ?? $changes['affiliation_code']['old'] ?? null;

        return (string) ($code ?? DB::table($table)->where('id', $id)->value('affiliation_code'));
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    private static function nameFromChanges(string $type, array $changes): string
    {
        $pick = fn (string $field): string => trim((string) ($changes[$field]['new'] ?? $changes[$field]['old'] ?? ''));
        // Con un solo apellido o nombre cambiado no se arma el nombre completo: se consulta.
        if ($type === Entry::TYPE_CORPORATE && ($pick('first_name') === '' || $pick('last_name') === '')) {
            return '';
        }

        $name = $type === Entry::TYPE_CORPORATE ? $pick('first_name').' '.$pick('last_name') : $pick('full_name');

        return trim((string) preg_replace('/\s+/', ' ', $name));
    }

    private static function value(mixed $value): string
    {
        return AffiliationLogger::text($value) ?? '(vacío)';
    }
}
