<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AffiliationLogEntry as Entry;
use App\Models\DataChangeAudit;
use App\Models\PaidMembership;
use App\Models\PaidMembershipCorporate;
use App\Support\AffiliationLog\AffiliationLogDescriber;
use App\Support\AffiliationLog\AffiliationLogFromAudit;
use App\Support\AffiliationLog\AffiliationLogger;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Carga en la bitácora de afiliaciones el historial que ya existe en el sistema: la auditoría
 * de cambios, pagos, comprobantes, vouchers ILS, documentos, notas, observaciones y
 * renovaciones; y, para lo anterior a la auditoría, el alta de afiliaciones, afiliados,
 * ventas y cuotas. Se puede correr varias veces: cada evento tiene una llave y no se repite.
 * Sin --apply solo cuenta lo que cargaría.
 */
class BackfillAffiliationLogCommand extends Command
{
    protected $signature = 'affiliations:bitacora-historial {--apply : Escribe en la bitácora (sin esto solo cuenta)}';

    protected $description = 'Carga en la bitácora de afiliaciones el historial que ya existe (idempotente).';

    /** @var array<string, int> */
    private array $counts = [];

    public function handle(): int
    {
        if (! Schema::hasTable('affiliation_log_entries')) {
            $this->error('Falta la tabla affiliation_log_entries: aplique primero su migración.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $cutoff = DB::table('data_change_audits')->whereIn('entity', AffiliationLogFromAudit::ENTITIES)->min('created_at');
        $cutoff = $cutoff !== null ? Carbon::parse($cutoff) : now();

        $this->info($apply ? 'Cargando el historial en la bitácora…' : 'Simulación: no se escribe nada (use --apply para cargar).');
        $this->line('Lo anterior al '.$cutoff->format('d/m/Y').' (inicio de la auditoría) se carga como alta de afiliaciones, afiliados, ventas y cuotas.');

        $this->fromAudits($apply);
        $this->fromModels($apply);
        $this->beforeAudits($apply, $cutoff);

        $this->table(['Origen', $apply ? 'Eventos nuevos' : 'Eventos a revisar'], collect($this->counts)->map(fn (int $count, string $source): array => [$source, number_format($count, 0, ',', '.')])->values()->all());
        $this->info($apply ? 'Listo. Total en la bitácora: '.number_format(DB::table('affiliation_log_entries')->count(), 0, ',', '.').'.' : 'Fin de la simulación.');

        return self::SUCCESS;
    }

    private function fromAudits(bool $apply): void
    {
        DB::table('data_change_audits')
            ->whereIn('entity', AffiliationLogFromAudit::ENTITIES)
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($apply): void {
                foreach ($rows as $row) {
                    $this->count('Auditoría de cambios');

                    if (! $apply) {
                        continue;
                    }

                    $changes = json_decode((string) $row->changes, true);

                    if (! is_array($changes)) {
                        continue;
                    }

                    AffiliationLogger::withContext(['panel' => $row->panel, 'source' => 'historial'], fn (): bool => AffiliationLogFromAudit::project(
                        (string) $row->entity,
                        (int) $row->entity_id,
                        $row->entity_label,
                        (string) $row->event,
                        $changes,
                        'audit:'.$row->id,
                        Carbon::parse($row->created_at),
                        ['id' => $row->user_id !== null ? (int) $row->user_id : null, 'name' => $row->user_name],
                        'historial',
                    ));
                }
            });
    }

    private function fromModels(bool $apply): void
    {
        foreach (AffiliationLogDescriber::MODELS as $class) {
            $label = class_basename($class);

            $class::query()->orderBy('id')->chunkById(300, function ($models) use ($apply, $label): void {
                foreach ($models as $model) {
                    $this->count($label);

                    if ($apply) {
                        $this->writeModel($model, 'created', [], $model->created_at, 'model:'.$label.':'.$model->getKey());

                        if (($model instanceof PaidMembership || $model instanceof PaidMembershipCorporate) && filled($model->annulled_at)) {
                            $this->writeModel($model, 'updated', ['annulled_at' => ['old' => null, 'new' => $model->annulled_at]], $model->annulled_at, 'model:'.$label.':'.$model->getKey().':annulled', $model->annulled_by_name);
                        }
                    }
                }
            });
        }
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    private function writeModel(Model $model, string $event, array $changes, mixed $when, string $key, ?string $actorName = null): void
    {
        try {
            $entry = AffiliationLogDescriber::describe($model, $event, $changes);

            if ($entry === null || $entry['id'] <= 0) {
                return;
            }

            $createdBy = $model->getAttribute('created_by') ?? $model->getAttribute('uploaded_by');
            $actor = $actorName !== null ? ['id' => null, 'name' => $actorName]
                : ($entry['actor'] ?? (filled($createdBy) && ! is_numeric($createdBy) ? ['id' => null, 'name' => (string) $createdBy] : ['id' => null, 'name' => null]));

            AffiliationLogger::withContext(['panel' => null, 'source' => 'historial'], fn (): bool => AffiliationLogger::record(
                $entry['type'],
                $entry['id'],
                $entry['category'],
                $entry['event'],
                $entry['title'],
                $entry['details'] ?? [],
                $entry['affiliate_id'] ?? null,
                $entry['affiliate_name'] ?? null,
                $key,
                $when !== null ? Carbon::parse($when) : null,
                $actor,
                'historial',
            ));
        } catch (Throwable $exception) {
            $this->warn('No se cargó '.$key.': '.$exception->getMessage());
        }
    }

    /**
     * Antes de la auditoría solo se sabe cuándo se creó cada cosa.
     */
    private function beforeAudits(bool $apply, Carbon $cutoff): void
    {
        $plain = function (string $label, string $table, array $columns, callable $write) use ($apply, $cutoff): void {
            DB::table($table)->where('created_at', '<', $cutoff)->orderBy('id')->select($columns)->chunkById(500, function ($rows) use ($apply, $label, $write): void {
                foreach ($rows as $row) {
                    $this->count($label);

                    if ($apply) {
                        AffiliationLogger::withContext(['panel' => null, 'source' => 'historial'], fn () => $write($row));
                    }
                }
            });
        };

        $plain('Afiliaciones (alta)', 'affiliations', ['id', 'created_at', 'created_by'], fn (object $row): bool => AffiliationLogger::record(Entry::TYPE_INDIVIDUAL, (int) $row->id, 'datos', 'affiliation.created', 'Afiliación creada', [], null, null, 'pre:affiliation:'.$row->id, Carbon::parse($row->created_at), ['id' => null, 'name' => self::name($row->created_by)], 'historial'));
        $plain('Afiliaciones corporativas (alta)', 'affiliation_corporates', ['id', 'created_at', 'created_by'], fn (object $row): bool => AffiliationLogger::record(Entry::TYPE_CORPORATE, (int) $row->id, 'datos', 'affiliation_corporate.created', 'Afiliación corporativa creada', [], null, null, 'pre:affiliation_corporate:'.$row->id, Carbon::parse($row->created_at), ['id' => null, 'name' => self::name($row->created_by)], 'historial'));
        $plain('Afiliados (alta)', 'affiliates', ['id', 'affiliation_id', 'full_name', 'created_at', 'created_by'], fn (object $row): bool => $row->affiliation_id !== null && AffiliationLogger::record(Entry::TYPE_INDIVIDUAL, (int) $row->affiliation_id, 'afiliados', 'affiliate.created', 'Afiliado agregado: '.trim((string) $row->full_name), [], (int) $row->id, (string) $row->full_name, 'pre:affiliate:'.$row->id, Carbon::parse($row->created_at), ['id' => null, 'name' => self::name($row->created_by)], 'historial'));
        $plain('Afiliados corporativos (alta)', 'affiliate_corporates', ['id', 'affiliation_corporate_id', 'first_name', 'last_name', 'created_at', 'created_by'], function (object $row): bool {
            $name = trim((string) preg_replace('/\s+/', ' ', $row->first_name.' '.$row->last_name));

            return $row->affiliation_corporate_id !== null && AffiliationLogger::record(Entry::TYPE_CORPORATE, (int) $row->affiliation_corporate_id, 'afiliados', 'affiliate_corporate.created', 'Afiliado agregado: '.$name, [], (int) $row->id, $name, 'pre:affiliate_corporate:'.$row->id, Carbon::parse($row->created_at), ['id' => null, 'name' => self::name($row->created_by)], 'historial');
        });
        $plain('Ventas (registro)', 'sales', ['id', 'affiliation_code', 'invoice_number', 'total_amount', 'payment_method', 'created_at', 'created_by'], fn (object $row): bool => AffiliationLogFromAudit::project('sale', (int) $row->id, $row->invoice_number, DataChangeAudit::EVENT_CREATED, self::changes($row, ['affiliation_code', 'invoice_number', 'total_amount', 'payment_method']), 'pre:sale:'.$row->id, Carbon::parse($row->created_at), ['id' => null, 'name' => self::name($row->created_by)], 'historial'));
        $plain('Cuotas de cobranza (registro)', 'collections', ['id', 'affiliation_code', 'collection_invoice_number', 'total_amount', 'expiration_date', 'status', 'created_at', 'created_by'], fn (object $row): bool => AffiliationLogFromAudit::project('collection', (int) $row->id, $row->collection_invoice_number, DataChangeAudit::EVENT_CREATED, self::changes($row, ['affiliation_code', 'collection_invoice_number', 'total_amount', 'expiration_date', 'status']), 'pre:collection:'.$row->id, Carbon::parse($row->created_at), ['id' => null, 'name' => self::name($row->created_by)], 'historial'));
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, array{old: null, new: mixed}>
     */
    private static function changes(object $row, array $fields): array
    {
        $out = [];

        foreach ($fields as $field) {
            if (($row->{$field} ?? null) !== null && $row->{$field} !== '') {
                $out[$field] = ['old' => null, 'new' => $row->{$field}];
            }
        }

        return $out;
    }

    private static function name(mixed $createdBy): ?string
    {
        return filled($createdBy) && ! is_numeric($createdBy) ? (string) $createdBy : null;
    }

    private function count(string $source): void
    {
        $this->counts[$source] = ($this->counts[$source] ?? 0) + 1;
    }
}
