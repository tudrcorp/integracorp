<?php

declare(strict_types=1);

namespace App\Http\Controllers\Operations;

use App\Filament\Operations\Resources\FarmadocTransferOrders\FarmadocTransferOrderResource;
use App\Http\Controllers\Controller;
use App\Models\FarmadocTransferOrder;
use App\Support\Farmadoc\FarmadocTransferOrderDocument;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Nota de entrega o de recibido de un pedido de MENE GRANDE, para los analistas con el permiso.
 */
class FarmadocTransferOrderDocumentController extends Controller
{
    public function __invoke(Request $request, FarmadocTransferOrder $farmadocTransferOrder, string $number): Response
    {
        abort_unless(FarmadocTransferOrderResource::canAccess(), 403);

        $document = $farmadocTransferOrder->documentByNumber($number);
        abort_if($document === null, 404, 'Esa nota no existe en este pedido.');

        $content = FarmadocTransferOrderDocument::render($document);
        $disposition = $request->boolean('descargar') ? 'attachment' : 'inline';

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.FarmadocTransferOrderDocument::filename($document).'"',
            'Content-Length' => (string) strlen($content),
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
