<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Filament\Operations\Resources\OperationMedicationInvoices\OperationMedicationInvoiceResource;
use App\Models\OperationMedicationInvoice;
use App\Models\OperationMedicationInvoiceEvent;
use App\Models\User;
use App\Services\MedicationInvoicePdfService;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use App\Support\SecurityAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use setasign\Fpdi\Fpdi;
use Throwable;

/**
 * Impresión en lote de facturas a pacientes: las seleccionadas se unen en un solo PDF (el mismo
 * de «Ver PDF», en orden de número) que se abre con la ventana de impresión. Cada factura sale
 * {@see COPIES} veces seguidas (A, A, A, B, B, B…) para separarlas sin reordenar.
 *
 * - Las anuladas no se imprimen. Solo entran las facturas que el usuario ve (consulta del recurso).
 * - El PDF combinado queda en el disco privado; solo lo abre quien lo pidió y vence a los
 *   {@see TTL_MINUTES} minutos. Los lotes viejos se borran al armar uno nuevo.
 * - Cada factura deja en su bitácora «Enviada a imprimir» y el lote va a la auditoría.
 */
final class MedicationInvoiceBatchPrint
{
    public const MAX_PER_BATCH = 100;

    /** Copias impresas de cada factura, una tras otra. */
    public const COPIES = 3;

    /** Hasta aquí se arma al instante; más, en cola con aviso en la campana. */
    public const SYNC_LIMIT = 15;

    public const TTL_MINUTES = 15;

    public const DIRECTORY = MedicationInvoicePdfService::DIRECTORY.'/print-batches';

    private const CACHE_PREFIX = 'medication-invoice-print:';

    public static function allows(?User $user = null): bool
    {
        return OperationMedicationInvoiceResource::canViewAny()
            && BusinessFilamentActionAccess::userCan(BusinessFilamentActionPermissionRegistry::PRINT_MEDICATION_INVOICES);
    }

    /**
     * Facturas imprimibles de una selección, en orden de número: visibles para el usuario y no anuladas.
     *
     * @param  list<int>  $ids
     * @return Builder<OperationMedicationInvoice>
     */
    public static function printableQuery(array $ids): Builder
    {
        return OperationMedicationInvoiceResource::getEloquentQuery()
            ->whereIn('operation_medication_invoices.id', $ids === [] ? [0] : $ids)
            ->where('operation_medication_invoices.status', '!=', OperationMedicationInvoice::STATUS_ANNULLED)
            ->orderBy('operation_medication_invoices.invoice_number')
            ->orderBy('operation_medication_invoices.id');
    }

    /**
     * Arma el PDF del lote y deja la traza. Devuelve el token para abrirlo.
     *
     * @param  list<int>  $ids
     * @return array{token: string, count: int, skipped: int}
     */
    public static function build(array $ids, User $user): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            throw new RuntimeException('Seleccione al menos una factura.');
        }

        if (count($ids) > self::MAX_PER_BATCH) {
            throw new RuntimeException('Seleccione hasta '.self::MAX_PER_BATCH.' facturas por lote.');
        }

        $invoices = self::printableQuery($ids)->get();

        if ($invoices->isEmpty()) {
            throw new RuntimeException('Ninguna de las facturas seleccionadas se puede imprimir (las anuladas no se imprimen).');
        }

        self::purgeOld();

        $disk = Storage::disk(MedicationInvoicePdfService::DISK);
        $token = Str::random(48);
        $path = self::DIRECTORY.'/lote-'.$token.'.pdf';
        $pdf = new Fpdi;

        foreach ($invoices as $invoice) {
            $document = MedicationInvoicePdfService::document($invoice);
            $source = $disk->path($document['path']);

            if (! is_file($source)) {
                throw new RuntimeException('No se pudo preparar el PDF de la factura '.$invoice->displayNumber().'. Intente de nuevo.');
            }

            // Cada página se importa una vez y se reutiliza en las copias.
            $templates = [];
            $pages = $pdf->setSourceFile($source);

            for ($page = 1; $page <= $pages; $page++) {
                $template = $pdf->importPage($page);
                $templates[] = [$template, $pdf->getTemplateSize($template)];
            }

            for ($copy = 1; $copy <= self::COPIES; $copy++) {
                foreach ($templates as [$template, $size]) {
                    $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $pdf->useTemplate($template, 0, 0, $size['width'], $size['height']);
                }
            }
        }

        $disk->put($path, $pdf->Output('S'));

        Cache::put(self::CACHE_PREFIX.$token, [
            'user_id' => (int) $user->getKey(),
            'path' => $path,
            'count' => $invoices->count(),
        ], now()->addMinutes(self::TTL_MINUTES));

        $userName = filled($user->name) ? (string) $user->name : 'SISTEMA';
        $when = now()->format('d/m/Y h:i A');

        foreach ($invoices as $invoice) {
            try {
                OperationMedicationInvoiceEvent::query()->create([
                    'operation_medication_invoice_id' => $invoice->getKey(),
                    'event' => OperationMedicationInvoiceEvent::EVENT_PRINTED,
                    'description' => 'Enviada a imprimir por '.$userName.' el '.$when.' ('.self::COPIES.' copias; lote de '.$invoices->count().' factura(s)).',
                    'payload' => ['batch_size' => $invoices->count(), 'copies' => self::COPIES],
                    'user_id' => $user->getKey(),
                    'user_name' => mb_substr($userName, 0, 120),
                ]);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        SecurityAudit::log('AUDIT_OPERATIONS_MEDICATION_INVOICES_PRINTED', 'operations.medication-invoices.print', [
            'invoice_ids' => $invoices->pluck('id')->all(),
            'count' => $invoices->count(),
            'copies' => self::COPIES,
            'skipped' => count($ids) - $invoices->count(),
        ], $user);

        return ['token' => $token, 'count' => $invoices->count(), 'skipped' => count($ids) - $invoices->count()];
    }

    /**
     * Ruta del PDF del lote si es de este usuario y no venció; null en cualquier otro caso.
     */
    public static function pathFor(string $token, ?User $user): ?string
    {
        if (! $user instanceof User || preg_match('/\A[A-Za-z0-9]{48}\z/', $token) !== 1) {
            return null;
        }

        $batch = Cache::get(self::CACHE_PREFIX.$token);

        if (! is_array($batch) || (int) ($batch['user_id'] ?? 0) !== (int) $user->getKey()) {
            return null;
        }

        $path = (string) ($batch['path'] ?? '');

        return $path !== '' && Storage::disk(MedicationInvoicePdfService::DISK)->exists($path) ? $path : null;
    }

    public static function count(string $token): int
    {
        $batch = Cache::get(self::CACHE_PREFIX.$token);

        return is_array($batch) ? (int) ($batch['count'] ?? 0) : 0;
    }

    public static function printUrl(string $token): string
    {
        return route('operations.medication-invoices.print', ['token' => $token]);
    }

    /**
     * Borra los lotes que ya vencieron (con margen): ningún PDF de pacientes queda circulando.
     */
    private static function purgeOld(): void
    {
        try {
            $disk = Storage::disk(MedicationInvoicePdfService::DISK);
            $limit = now()->subMinutes(self::TTL_MINUTES * 2)->getTimestamp();

            foreach ($disk->files(self::DIRECTORY) as $file) {
                if ($disk->lastModified($file) < $limit) {
                    $disk->delete($file);
                }
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
