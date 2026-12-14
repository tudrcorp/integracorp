<?php

declare(strict_types=1);

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Support\Farmadoc\FarmadocInventoryLogbook;
use App\Support\Farmadoc\FarmadocInventoryLogbookLoader;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use App\Support\SecurityAudit;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * PDF de la bitácora de un medicamento de Inventario TDG (para auditorías o reclamos). Mismo
 * contenido y reglas de acceso que la pantalla, con los filtros que tenía aplicados. Es un documento
 * corto (sin imágenes: los comprobantes van listados con su fecha y quién los cargó), así que se
 * genera al vuelo; queda registrado en la auditoría de seguridad porque incluye datos de pacientes.
 */
class FarmadocInventoryLogbookPdfController extends Controller
{
    /** Eventos por documento: el más largo razonable para una auditoría. */
    public const MAX_EVENTS = 400;

    public function __invoke(Request $request): Response
    {
        abort_unless(FarmadocInventoryLogbookLoader::canAccess(), 403);

        $limiterKey = 'tdg-inventory-logbook-pdf:'.$request->user()?->getAuthIdentifier();
        abort_if(RateLimiter::tooManyAttempts($limiterKey, 10), 429, 'Generó varios PDF seguidos. Intente de nuevo en un minuto.');
        RateLimiter::hit($limiterKey, 60);

        $inventoryId = FarmadocVisibleBranches::positiveInt($request->query('inventario'));
        $branch = FarmadocInventoryLogbookLoader::branch($request->query('sucursal'));
        abort_if($inventoryId === null || $branch === null, 404, 'Esa sucursal o ese producto no están disponibles.');

        $logbook = FarmadocInventoryLogbookLoader::load($branch, $inventoryId);
        abort_if($logbook === null, 404, 'Ese producto no está en el inventario de la sucursal.');

        $kind = (string) $request->query('tipo', '');
        $kind = array_key_exists($kind, FarmadocInventoryLogbook::kindOptions()) ? $kind : '';
        $from = self::date($request->query('desde'));
        $until = self::date($request->query('hasta'))?->endOfDay();

        $events = array_values(array_filter($logbook['events'], function (array $event) use ($kind, $from, $until): bool {
            if ($kind !== '' && $event['kind'] !== $kind) {
                return false;
            }

            if ($from === null && $until === null) {
                return true;
            }

            $at = $event['at'] !== null ? Carbon::parse($event['at']) : null;

            return $at !== null && ($from === null || $at->gte($from)) && ($until === null || $at->lte($until));
        }));

        $truncated = count($events) > self::MAX_EVENTS;
        $events = array_slice($events, 0, self::MAX_EVENTS);

        $filters = array_filter([
            $kind !== '' ? FarmadocInventoryLogbook::kindOptions()[$kind] : null,
            $from !== null ? 'desde '.$from->format('d/m/Y') : null,
            $until !== null ? 'hasta '.$until->format('d/m/Y') : null,
        ]);

        SecurityAudit::log('AUDIT_TDG_INVENTORY_LOGBOOK_PDF', 'operations.tdg-inventory.logbook', [
            'branch_id' => (int) $branch['id'],
            'inventory_id' => $inventoryId,
            'events' => count($events),
            'filters' => $filters,
        ], $request->user());

        try {
            $content = Pdf::loadView('documents.farmadoc.inventory-logbook', [
                'logbook' => $logbook,
                'events' => $events,
                'filters' => $filters,
                'truncated' => $truncated,
                'issuedBy' => (string) ($request->user()?->name ?? ''),
                'issuedAt' => now(),
            ])->setPaper('letter')->output();
        } catch (Throwable $exception) {
            report($exception);
            abort(500, 'No se pudo generar el PDF de la bitácora. Intente de nuevo.');
        }

        $filename = 'bitacora-'.Str::slug(Str::limit((string) $logbook['product']['name'], 60, '')).'-'.now()->format('Ymd-His').'.pdf';

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('descargar') ? 'attachment' : 'inline').'; filename="'.$filename.'"',
            'Content-Length' => (string) strlen($content),
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }
}
