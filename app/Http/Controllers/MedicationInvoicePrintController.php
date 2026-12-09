<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\MedicationInvoicePdfService;
use App\Support\Operations\MedicationInvoiceBatchPrint;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lote de facturas para imprimir: la página abre la ventana de impresión del navegador con el PDF
 * combinado. Solo lo ve quien armó el lote y mientras no venza.
 */
class MedicationInvoicePrintController extends Controller
{
    public function show(Request $request, string $token): View
    {
        $user = $request->user();

        abort_unless($user instanceof User && MedicationInvoiceBatchPrint::pathFor($token, $user) !== null, 404);

        return view('operations.medication-invoices-print', [
            'pdfUrl' => route('operations.medication-invoices.print.pdf', ['token' => $token]),
            'count' => MedicationInvoiceBatchPrint::count($token),
            'copies' => MedicationInvoiceBatchPrint::COPIES,
            'ttl' => MedicationInvoiceBatchPrint::TTL_MINUTES,
        ]);
    }

    public function pdf(Request $request, string $token): Response
    {
        $path = MedicationInvoiceBatchPrint::pathFor($token, $request->user() instanceof User ? $request->user() : null);

        abort_if($path === null, 404);

        return response((string) Storage::disk(MedicationInvoicePdfService::DISK)->get($path), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition('inline', 'facturas-para-imprimir.pdf'),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
