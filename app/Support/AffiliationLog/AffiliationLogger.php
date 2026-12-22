<?php

declare(strict_types=1);

namespace App\Support\AffiliationLog;

use App\Models\AffiliationLogEntry;
use App\Support\Audit\DataChangeAuditContext;
use App\Support\Audit\DataChangeAuditRegistry;
use BackedEnum;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Escribe en la bitácora de afiliaciones. Nunca interrumpe la operación que la llama: si
 * falla, queda en el log y el guardado sigue.
 *
 * Rendimiento: los eventos se juntan en memoria y se escriben en lote al terminar la
 * petición, el proceso en cola o el comando (después de enviar la respuesta al usuario).
 * Dentro de una transacción esperan a que se confirme: lo que se revierte no queda en la
 * bitácora. Las inclusiones, exclusiones o cambios de estatus masivos de una misma operación
 * se resumen en una sola entrada.
 */
final class AffiliationLogger
{
    private static ?bool $tableExists = null;

    /** @var array<string, array{type: string, id: int}|null> */
    private static array $codes = [];

    /** @var array<string, array{affiliation_id: int|null, name: string}|null> */
    private static array $affiliates = [];

    private static bool $paused = false;

    /** @var list<array<string, mixed>> */
    private static array $buffer = [];

    private static bool $immediate = false;

    private static bool $flushing = false;

    /** Eventos en memoria antes de escribir un lote aunque la operación no haya terminado. */
    private const FLUSH_AT = 1000;

    /** Desde cuántas inclusiones/exclusiones iguales de una operación se resumen en una entrada. */
    private const GROUP_MIN = 6;

    /** Campos técnicos que no dicen nada a quien lee la bitácora (llaves de búsqueda, candados). */
    private const INTERNAL_FIELDS = [
        'id', 'created_at', 'updated_at', 'deleted_at', 'remember_token',
        'identity_document_key', 'identity_name_key', 'identity_birth_date',
        'specific_business_unit_locked_at', 'specific_business_unit_locked_by',
        // Recalculados solos (días del voucher a diario, edad) o copias técnicas.
        'numberDays', 'age', 'subtotal_daily',
        'follow_up_status', 'days', 'filter_next_payment_date', 'affiliate_status', 'sale_id',
        'invoice_generated', 'invoice_snapshot', 'status_payment_commission',
    ];

    /** Nombres de campos de afiliados, pagos y vouchers que la auditoría general no traduce. */
    private const FIELD_LABELS = [
        'full_name' => 'Nombre completo',
        'first_name' => 'Nombres',
        'last_name' => 'Apellidos',
        'nro_identificacion' => 'Cédula',
        'birth_date' => 'Fecha de nacimiento',
        'age' => 'Edad',
        'sex' => 'Sexo',
        'stature' => 'Estatura',
        'weight' => 'Peso',
        'relationship' => 'Parentesco',
        'phone' => 'Teléfono',
        'email' => 'Correo',
        'address' => 'Dirección',
        'document' => 'Documento',
        'condition_medical' => 'Condición médica',
        'position_company' => 'Cargo en la empresa',
        'initial_date' => 'Fecha de ingreso',
        'full_name_emergency' => 'Contacto de emergencia',
        'phone_emergency' => 'Teléfono de emergencia',
        'vaucherIls' => 'Código del voucher ILS',
        'document_ils' => 'Documento del voucher ILS',
        'dateInit' => 'Inicio del voucher',
        'dateEnd' => 'Fin del voucher',
        'numberDays' => 'Días del voucher',
        'voucher_code' => 'Código del voucher',
        'document_path' => 'Documento',
        'date_init' => 'Inicio',
        'date_end' => 'Fin',
        'number_days' => 'Días',
        'document_usd' => 'Comprobante (US$)',
        'document_ves' => 'Comprobante (Bs.)',
        'date_payment_voucher' => 'Fecha del comprobante',
        'pay_amount_usd' => 'Monto pagado (US$)',
        'pay_amount_ves' => 'Monto pagado (Bs.)',
        'reference_payment_usd' => 'Referencia (US$)',
        'reference_payment_ves' => 'Referencia (Bs.)',
        'bank_usd' => 'Banco (US$)',
        'bank_ves' => 'Banco (Bs.)',
        'tasa_bcv' => 'Tasa BCV',
        'payment_date' => 'Fecha del pago',
        'prox_payment_date' => 'Próximo pago',
        'renewal_date' => 'Fecha de renovación',
        'aproved_by' => 'Aprobado por',
        'annulled_at' => 'Anulado el',
        'annulment_reason' => 'Motivo de anulación',
        'invoice_number' => 'Factura',
        'subtotal_anual' => 'Subtotal anual',
        'subtotal_payment_frequency' => 'Subtotal por frecuencia',
        'subtotal_daily' => 'Subtotal diario',
        'expiration_date' => 'Vencimiento',
        'next_payment_date' => 'Próximo pago',
        'collection_invoice_number' => 'Número de cuota',
        'follow_up_status' => 'Seguimiento',
    ];

    /** @var array{panel?: string|null, source?: string}|null */
    private static ?array $contextOverride = null;

    /**
     * @param  array<string, mixed>  $details  `changes` (lista de {field, label, old, new}) y datos extra
     * @param  array{id?: int|null, name?: string|null}|null  $actor  quién lo hizo, si no es el usuario actual
     */
    public static function record(
        string $type,
        int $affiliationId,
        string $category,
        string $event,
        string $title,
        array $details = [],
        ?int $affiliateId = null,
        ?string $affiliateName = null,
        ?string $dedupeKey = null,
        ?DateTimeInterface $occurredAt = null,
        ?array $actor = null,
        ?string $source = null,
    ): bool {
        if (self::$paused || $affiliationId <= 0 || ! self::tableExists()) {
            return false;
        }

        try {
            $context = self::$contextOverride ?? DataChangeAuditContext::describe();
            $user = $actor === null ? Auth::user() : null;

            $group = isset($details['group']) && is_string($details['group']) ? $details['group'] : null;
            unset($details['group']);

            $row = [
                '_group' => $group,
                'affiliation_type' => $type,
                'affiliation_id' => $affiliationId,
                'affiliate_id' => $affiliateId,
                'affiliate_name' => $affiliateName !== null ? Str::limit(trim($affiliateName), 185, '') : null,
                'category' => array_key_exists($category, AffiliationLogEntry::CATEGORIES) ? $category : 'datos',
                'event' => Str::limit($event, 60, ''),
                'title' => Str::limit(trim($title), 495, '…'),
                'details' => $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                'user_id' => $actor !== null ? ($actor['id'] ?? null) : $user?->getAuthIdentifier(),
                'user_name' => Str::limit((string) ($actor !== null ? ($actor['name'] ?? '') : ($user->name ?? '')), 185, '') ?: null,
                'panel' => $context['panel'] ?? null,
                'source' => Str::limit($source ?? (string) ($context['source'] ?? 'sistema'), 30, ''),
                'dedupe_key' => $dedupeKey !== null ? Str::limit($dedupeKey, 120, '') : null,
                'occurred_at' => ($occurredAt !== null ? Carbon::instance($occurredAt) : now())->format('Y-m-d H:i:s.v'),
                'created_at' => now()->format('Y-m-d H:i:s.v'),
            ];

            return self::queue($row);
        } catch (Throwable $exception) {
            Log::warning('Bitácora de afiliaciones: no se registró el evento', [
                'type' => $type,
                'affiliation_id' => $affiliationId,
                'event' => $event,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Escribe los eventos pendientes en un solo lote. Se llama al terminar la petición, cada
     * proceso en cola y cada comando; también al juntar demasiados.
     */
    public static function flush(): void
    {
        if (self::$flushing || self::$buffer === []) {
            return;
        }

        self::$flushing = true;
        $rows = self::$buffer;
        self::$buffer = [];

        try {
            foreach (array_chunk(self::collapse($rows), 200) as $chunk) {
                self::insert($chunk);
            }
        } catch (Throwable $exception) {
            Log::warning('Bitácora de afiliaciones: no se escribió un lote', ['events' => count($rows), 'error' => $exception->getMessage()]);
        } finally {
            self::$flushing = false;
        }
    }

    /** Pruebas: escribe cada evento al instante (sin lote ni espera de la transacción). */
    public static function writeImmediately(bool $immediate = true): void
    {
        self::$immediate = $immediate;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function queue(array $row): bool
    {
        if (self::$immediate) {
            return self::insert(self::collapse([$row])) > 0;
        }

        $push = static function () use ($row): void {
            self::$buffer[] = $row;

            if (count(self::$buffer) >= self::FLUSH_AT) {
                self::flush();
            }
        };

        // Lo que pasa dentro de una transacción solo cuenta si se confirma.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($push);
        } else {
            $push();
        }

        return true;
    }

    /**
     * Quita repetidos idénticos de una misma operación (un doble guardado) y resume las
     * inclusiones, exclusiones o cambios de estatus masivos en una sola entrada.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function collapse(array $rows): array
    {
        $seen = [];
        $groups = [];
        $out = [];

        foreach ($rows as $row) {
            $fingerprint = $row['dedupe_key'] ?? implode('|', [$row['affiliation_type'], $row['affiliation_id'], $row['event'], $row['title'], $row['affiliate_id'], $row['user_name'], $row['details']]);

            if (isset($seen[$fingerprint])) {
                continue;
            }

            $seen[$fingerprint] = true;

            if ($row['_group'] !== null) {
                $key = implode('|', [$row['affiliation_type'], $row['affiliation_id'], $row['_group'], $row['user_name'], $row['panel'], substr((string) $row['occurred_at'], 0, 16)]);
                $groups[$key][] = count($out);
            }

            $out[] = $row;
        }

        foreach ($groups as $indexes) {
            if (count($indexes) < self::GROUP_MIN) {
                continue;
            }

            $first = $out[$indexes[0]];
            $names = [];

            foreach ($indexes as $index) {
                $names[] = (string) ($out[$index]['affiliate_name'] ?? '');
                $out[$index] = null;
            }

            $out[$indexes[0]] = self::summary($first, array_values(array_filter($names)), count($indexes));
        }

        return array_values(array_filter($out));
    }

    /**
     * @param  array<string, mixed>  $first
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    private static function summary(array $first, array $names, int $count): array
    {
        $group = (string) $first['_group'];

        $title = match (true) {
            $group === 'inclusion' => 'Se incluyeron '.$count.' afiliados',
            $group === 'exclusion' => 'Se eliminaron '.$count.' afiliados',
            str_starts_with($group, 'status:') => $count.' afiliados pasaron a '.substr($group, 7),
            default => $count.' cambios de afiliados',
        };

        return [
            ...$first,
            'affiliate_id' => null,
            'affiliate_name' => null,
            'event' => Str::limit('affiliates.bulk.'.Str::before($group, ':'), 60, ''),
            'title' => $title.' en la misma operación',
            'details' => json_encode(['people' => array_slice($names, 0, 2000)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            'dedupe_key' => $first['dedupe_key'] !== null ? Str::limit('grp:'.$first['dedupe_key'], 120, '') : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private static function insert(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $rows = array_map(static function (array $row): array {
            unset($row['_group']);

            return $row;
        }, $rows);

        return DB::table('affiliation_log_entries')->insertOrIgnore($rows);
    }

    /**
     * Ejecuta sin escribir en la bitácora (la carga del historial escribe por su cuenta).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutLogging(callable $callback): mixed
    {
        $previous = self::$paused;
        self::$paused = true;

        try {
            return $callback();
        } finally {
            self::$paused = $previous;
        }
    }

    /**
     * Ejecuta registrando con un origen fijo (la carga del historial conserva el panel de
     * cada evento original en vez de «consola»).
     *
     * @template T
     *
     * @param  array{panel?: string|null, source?: string}  $context
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withContext(array $context, callable $callback): mixed
    {
        $previous = self::$contextOverride;
        self::$contextOverride = $context;

        try {
            return $callback();
        } finally {
            self::$contextOverride = $previous;
        }
    }

    /**
     * Afiliación dueña de un código (ventas y cobranza guardan el código, no el id).
     *
     * @return array{type: string, id: int}|null
     */
    public static function affiliationForCode(?string $code): ?array
    {
        $code = trim((string) $code);

        if ($code === '') {
            return null;
        }

        if (array_key_exists($code, self::$codes)) {
            return self::$codes[$code];
        }

        $individual = DB::table('affiliations')->where('code', $code)->value('id');

        if ($individual !== null) {
            return self::$codes[$code] = ['type' => AffiliationLogEntry::TYPE_INDIVIDUAL, 'id' => (int) $individual];
        }

        $corporate = DB::table('affiliation_corporates')->where('code', $code)->value('id');

        return self::$codes[$code] = $corporate !== null ? ['type' => AffiliationLogEntry::TYPE_CORPORATE, 'id' => (int) $corporate] : null;
    }

    /**
     * Afiliación y nombre de un afiliado (incluye eliminados, para registrar la baja).
     *
     * @return array{affiliation_id: int|null, name: string}|null
     */
    public static function affiliate(string $type, int $affiliateId): ?array
    {
        $key = $type.':'.$affiliateId;

        if (array_key_exists($key, self::$affiliates)) {
            return self::$affiliates[$key];
        }

        if ($type === AffiliationLogEntry::TYPE_CORPORATE) {
            $row = DB::table('affiliate_corporates')->where('id', $affiliateId)->first(['affiliation_corporate_id', 'first_name', 'last_name']);

            return self::$affiliates[$key] = $row === null ? null : [
                'affiliation_id' => $row->affiliation_corporate_id !== null ? (int) $row->affiliation_corporate_id : null,
                'name' => trim((string) preg_replace('/\s+/', ' ', $row->first_name.' '.$row->last_name)),
            ];
        }

        $row = DB::table('affiliates')->where('id', $affiliateId)->first(['affiliation_id', 'full_name']);

        return self::$affiliates[$key] = $row === null ? null : [
            'affiliation_id' => $row->affiliation_id !== null ? (int) $row->affiliation_id : null,
            'name' => trim((string) $row->full_name),
        ];
    }

    /**
     * Lista legible de cambios campo por campo: {field, label, old, new}.
     *
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @return list<array{field: string, label: string, old: string|null, new: string|null}>
     */
    public static function changeList(array $changes, int $limit = 40): array
    {
        $list = [];

        foreach ($changes as $field => $change) {
            if (in_array($field, DataChangeAuditRegistry::IGNORED_FIELDS, true) || in_array($field, self::INTERNAL_FIELDS, true)) {
                continue;
            }

            $list[] = [
                'field' => (string) $field,
                'label' => self::FIELD_LABELS[$field] ?? DataChangeAuditRegistry::fieldLabel((string) $field),
                'old' => self::text($change['old'] ?? null),
                'new' => self::text($change['new'] ?? null),
            ];

            if (count($list) >= $limit) {
                break;
            }
        }

        return $list;
    }

    /**
     * @param  list<array{label: string}>  $changes
     */
    public static function fieldNames(array $changes, int $max = 4): string
    {
        $labels = array_map(fn (array $change): string => $change['label'], $changes);
        $shown = array_slice($labels, 0, $max);

        return implode(', ', $shown).(count($labels) > $max ? ' y '.(count($labels) - $max).' más' : '');
    }

    public static function text(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof BackedEnum) {
            $value = $value->value;
        } elseif ($value instanceof CarbonInterface || $value instanceof DateTimeInterface) {
            $value = $value->format('H:i:s') === '00:00:00' ? $value->format('d/m/Y') : $value->format('d/m/Y H:i');
        } elseif (is_bool($value)) {
            $value = $value ? 'Sí' : 'No';
        } elseif (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::\d{2}(?:\.\d+)?)?)?$/', trim($value), $date) === 1) {
            $value = $date[3].'/'.$date[2].'/'.$date[1].(isset($date[4]) && ($date[4].$date[5]) !== '0000' ? ' '.$date[4].':'.$date[5] : '');
        } elseif (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return Str::limit((string) $value, 300, '…');
    }

    public static function money(mixed $amount): string
    {
        return is_numeric($amount) ? number_format((float) $amount, 2, ',', '.') : '0,00';
    }

    /** Solo para pruebas: olvida lo guardado en memoria. */
    public static function flushMemory(): void
    {
        self::$codes = [];
        self::$affiliates = [];
        self::$tableExists = null;
    }

    private static function tableExists(): bool
    {
        if (self::$tableExists === null) {
            try {
                self::$tableExists = Schema::hasTable('affiliation_log_entries');
            } catch (Throwable) {
                self::$tableExists = false;
            }
        }

        return self::$tableExists;
    }
}
