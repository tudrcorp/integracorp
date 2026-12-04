<?php

declare(strict_types=1);

namespace App\Support\CrmInbox\Audit;

use App\Models\CrmAuditDocument;
use App\Models\CrmAuditEvent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Registro de los documentos de auditoría emitidos (PDF y Excel) y su verificación.
 *
 * Cada documento lleva un código (AW-XXXX-XXXX). Al verificarlo se muestra quién lo emitió, cuándo
 * y sobre qué, y se recalcula su contenido desde la bitácora: si coincide, lo que dice el papel
 * sigue respaldado por registros sin alterar.
 */
final class CrmAuditDocuments
{
    public const KIND_CASE = 'expediente';

    public const KIND_ANALYST = 'analista';

    public const KIND_PERIOD = 'periodo';

    /**
     * @param  array<string, mixed>  $scope
     */
    public static function issue(string $kind, string $format, string $subject, array $scope, string $contentHash, User $user): CrmAuditDocument
    {
        $head = CrmAuditEvent::query()->whereNotNull('seal_seq')->orderByDesc('seal_seq')->first(['seal_seq', 'hash']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = self::code();

            if (! CrmAuditDocument::query()->where('code', $code)->exists()) {
                break;
            }
        }

        return CrmAuditDocument::query()->create([
            'code' => $code,
            'kind' => $kind,
            'format' => $format,
            'subject' => mb_substr($subject, 0, 255),
            'scope' => $scope,
            'seq_to' => $head?->seal_seq,
            'head_hash' => $head?->hash,
            'content_hash' => $contentHash,
            'issued_by' => $user->getKey(),
            'issued_by_name' => mb_substr((string) $user->name, 0, 255),
            'ip' => self::ip(),
            'issued_at' => Carbon::now(),
        ]);
    }

    public static function attachFile(CrmAuditDocument $document, string $bytes): void
    {
        $document->forceFill(['file_hash' => hash('sha256', $bytes)])->save();
    }

    /**
     * Huella del contenido de un expediente: las huellas selladas de sus eventos hasta el corte.
     */
    public static function caseContentHash(string $handoffId, int $seqTo): string
    {
        $hashes = CrmAuditEvent::query()
            ->where('handoff_id', $handoffId)
            ->whereNotNull('seal_seq')
            ->where('seal_seq', '<=', $seqTo)
            ->orderBy('seal_seq')
            ->pluck('hash')
            ->implode('');

        return hash('sha256', 'case|'.$handoffId.'|'.$hashes);
    }

    /**
     * Huella de un reporte de estadísticas: los números tal como salieron en el documento.
     *
     * @param  array<string, mixed>  $numbers
     */
    public static function reportContentHash(array $numbers): string
    {
        return hash('sha256', 'report|'.CrmAuditTrail::encode(self::sortRecursive($numbers)));
    }

    /**
     * @param  callable(array<string, mixed>): ?string  $recompute  vuelve a calcular la huella del contenido con el alcance guardado
     * @return array{found: bool, document?: CrmAuditDocument, matches?: bool|null, chain_ok?: bool, message?: string}
     */
    public static function verify(string $code, callable $recompute): array
    {
        $code = strtoupper(trim($code));
        $document = CrmAuditDocument::query()->where('code', $code)->first();

        if ($document === null) {
            return ['found' => false, 'message' => 'No existe ningún documento con ese código. El documento no fue emitido por IntegraCorp o el código está mal escrito.'];
        }

        $chainOk = true;

        if ($document->seq_to !== null && $document->head_hash !== null) {
            $at = CrmAuditEvent::query()->where('seal_seq', $document->seq_to)->first();
            $chainOk = $at !== null && hash_equals((string) $document->head_hash, (string) $at->hash)
                && hash_equals((string) $at->hash, CrmAuditSealer::hash($at, (string) $at->prev_hash, (int) $at->seal_seq));
        }

        try {
            $current = $recompute((array) $document->scope);
        } catch (Throwable $exception) {
            report($exception);
            $current = null;
        }

        return [
            'found' => true,
            'document' => $document,
            'matches' => $current === null ? null : hash_equals((string) $document->content_hash, $current),
            'chain_ok' => $chainOk,
        ];
    }

    private static function code(): string
    {
        $raw = strtoupper(Str::random(8));
        $raw = strtr($raw, ['0' => 'Q', 'O' => 'P', '1' => 'R', 'I' => 'T', 'L' => 'W']);

        return 'AW-'.substr($raw, 0, 4).'-'.substr($raw, 4, 4);
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function sortRecursive(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sortRecursive($item);
            }
        }

        return $value;
    }

    private static function ip(): ?string
    {
        try {
            return app()->runningInConsole() ? null : mb_substr((string) request()->ip(), 0, 45);
        } catch (Throwable) {
            return null;
        }
    }
}
