<?php

declare(strict_types=1);

namespace App\Observers;

use App\Support\AffiliationLog\AffiliationLogDescriber;
use App\Support\AffiliationLog\AffiliationLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lleva a la bitácora de afiliaciones pagos, comprobantes, vouchers ILS, documentos, notas,
 * observaciones y renovaciones ({@see AffiliationLogDescriber::MODELS}). Nunca interrumpe
 * el guardado.
 */
class AffiliationLogObserver
{
    public function created(Model $model): void
    {
        $this->log($model, 'created');
    }

    public function updated(Model $model): void
    {
        $changes = [];

        foreach ($model->getChanges() as $field => $value) {
            $changes[$field] = ['old' => $model->getRawOriginal($field), 'new' => $value];
        }

        $this->log($model, 'updated', $changes);
    }

    public function deleted(Model $model): void
    {
        $this->log($model, 'deleted');
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    private function log(Model $model, string $event, array $changes = []): void
    {
        try {
            $entry = AffiliationLogDescriber::describe($model, $event, $changes);

            if ($entry === null || $entry['id'] <= 0) {
                return;
            }

            AffiliationLogger::record(
                $entry['type'],
                $entry['id'],
                $entry['category'],
                $entry['event'],
                $entry['title'],
                $entry['details'] ?? [],
                $entry['affiliate_id'] ?? null,
                $entry['affiliate_name'] ?? null,
                null,
                null,
                $entry['actor'] ?? null,
            );
        } catch (Throwable $exception) {
            Log::warning('Bitácora de afiliaciones: no se registró el evento', ['model' => $model::class, 'id' => $model->getKey(), 'error' => $exception->getMessage()]);
        }
    }
}
