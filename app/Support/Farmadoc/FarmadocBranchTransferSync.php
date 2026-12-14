<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Models\FarmadocBranchTransfer;
use App\Services\Farmadoc\FarmadocBranchTransfersClient;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Trae de Farmadoc el estado de un traslado entre sucursales y lo guarda. Solo acepta valores
 * conocidos, y cada cambio de estado se agrega a la bitácora del traslado (`events`) con quién y cuándo.
 */
final class FarmadocBranchTransferSync
{
    /** Segundos mínimos entre dos consultas automáticas del mismo traslado. */
    public const MIN_INTERVAL_SECONDS = 30;

    private const MAX_LINES = 200;

    /**
     * @param  array<string, mixed>  $data  `data` de la respuesta de Farmadoc
     *
     * @throws FarmadocException si los datos son de otro traslado
     */
    public static function apply(FarmadocBranchTransfer $transfer, array $data): FarmadocBranchTransfer
    {
        if (($data['transfer_number'] ?? null) !== $transfer->transfer_number) {
            throw new FarmadocException('Farmadoc respondió con los datos de otro traslado. Intente de nuevo.');
        }

        if (FarmadocVisibleBranches::positiveInt($data['from_branch_id'] ?? null) !== $transfer->origin_branch_id
            || FarmadocVisibleBranches::positiveInt($data['to_branch_id'] ?? null) !== $transfer->destination_branch_id) {
            throw new FarmadocException('Farmadoc reporta otras sucursales para este traslado. Avísale a soporte.');
        }

        $remote = is_string($data['status'] ?? null) ? $data['status'] : null;
        $status = FarmadocBranchTransfer::REMOTE_STATUS_MAP[$remote] ?? null;

        $attributes = [
            'transfer_code' => self::text($data['code'] ?? null, 60) ?? $transfer->transfer_code,
            'transfer_lines' => self::lines($data['items'] ?? null) ?? $transfer->transfer_lines,
            'in_progress_at' => self::date($data['in_progress_at'] ?? null),
            'completed_at' => self::date($data['completed_at'] ?? null),
            'completed_by' => self::text($data['completed_by'] ?? null, 255),
            'cancelled_at' => self::date($data['cancelled_at'] ?? null),
            'cancelled_by' => self::text($data['cancelled_by'] ?? null, 255),
            'farmadoc_updated_at' => self::date($data['updated_at'] ?? null),
            'status_checked_at' => now(),
            'status_check_error' => null,
        ];

        if ($status !== null && $status !== $transfer->status) {
            $attributes['status'] = $status;
            $attributes['events'] = self::withEvent($transfer->events, $status, match ($status) {
                FarmadocBranchTransfer::STATUS_COMPLETED => [$attributes['completed_at'], $attributes['completed_by']],
                FarmadocBranchTransfer::STATUS_CANCELLED => [$attributes['cancelled_at'], $attributes['cancelled_by']],
                FarmadocBranchTransfer::STATUS_IN_PROGRESS => [$attributes['in_progress_at'], null],
                default => [$attributes['farmadoc_updated_at'], null],
            });
        }

        $transfer->forceFill($attributes)->save();

        // Al completarse, Farmadoc movió la mercancía: cambian las existencias de origen y destino.
        if (($attributes['status'] ?? null) === FarmadocBranchTransfer::STATUS_COMPLETED) {
            app(FarmadocMeneGrandeInventoryClient::class)->invalidate($transfer->origin_branch_id, $transfer->destination_branch_id);
        }

        return $transfer;
    }

    /**
     * Consulta Farmadoc y guarda. Devuelve el error para el analista, o null si salió bien.
     */
    public static function refresh(FarmadocBranchTransfer $transfer, FarmadocBranchTransfersClient $client, bool $force = false): ?string
    {
        if ($transfer->status === FarmadocBranchTransfer::STATUS_SENDING || $transfer->status === FarmadocBranchTransfer::STATUS_REJECTED) {
            return null;
        }

        if (! $force && ($transfer->isClosed() || ($transfer->status_checked_at !== null && $transfer->status_checked_at->gt(now()->subSeconds(self::MIN_INTERVAL_SECONDS))))) {
            return null;
        }

        $lock = Cache::lock('farmadoc-branch-transfer-sync:'.$transfer->getKey(), 30);

        if (! $lock->get()) {
            return null;
        }

        try {
            self::apply($transfer, $client->status($transfer->transfer_number));

            return null;
        } catch (FarmadocException $exception) {
            $transfer->forceFill([
                'status_checked_at' => now(),
                'status_check_error' => mb_substr($exception->getMessage(), 0, 500),
            ])->save();

            return $exception->getMessage();
        } catch (Throwable $exception) {
            report($exception);

            return 'Error inesperado al consultar Farmadoc. Intente de nuevo en unos segundos.';
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  list<array<string, mixed>>|null  $events
     * @param  array{0: Carbon|null, 1: string|null}  $when
     * @return list<array{status: string, at: string, by: string|null}>
     */
    public static function withEvent(?array $events, string $status, array $when): array
    {
        $events = is_array($events) ? array_values($events) : [];
        $events[] = [
            'status' => $status,
            'at' => ($when[0] ?? now())->toIso8601String(),
            'by' => $when[1] ?? null,
        ];

        return $events;
    }

    /**
     * @return list<array{product_id: int, name: string|null, code: string|null, quantity: float}>|null
     */
    private static function lines(mixed $raw): ?array
    {
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > self::MAX_LINES) {
            return null;
        }

        $lines = [];

        foreach ($raw as $line) {
            $productId = is_array($line) ? FarmadocVisibleBranches::positiveInt($line['product_id'] ?? null) : null;
            $quantity = is_array($line) && is_numeric($line['quantity'] ?? null) ? round((float) $line['quantity'], 3) : null;

            if ($productId === null || $quantity === null || $quantity < 0) {
                continue;
            }

            $lines[] = [
                'product_id' => $productId,
                'name' => self::text($line['name'] ?? null, 255),
                'code' => self::text($line['code'] ?? null, 64),
                'quantity' => $quantity,
            ];
        }

        return $lines;
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->timezone((string) config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $clean = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value)));

        return $clean === '' ? null : mb_substr($clean, 0, $max);
    }
}
