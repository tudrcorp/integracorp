<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Models\FarmadocTransferOrder;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Nota de entrega o de recibido de un pedido de MENE GRANDE. La emite Farmadoc (mismo número en
 * los dos sistemas); aquí se imprime con el membrete de Tu Dr Group a partir de la foto guardada.
 */
final class FarmadocTransferOrderDocument
{
    public static function title(string $type): string
    {
        return $type === FarmadocTransferOrder::DOCUMENT_RECEIPT ? 'Nota de recibido' : 'Nota de entrega';
    }

    /**
     * @param  array<string, mixed>  $document
     */
    public static function filename(array $document): string
    {
        $slug = ($document['type'] ?? null) === FarmadocTransferOrder::DOCUMENT_RECEIPT ? 'nota-de-recibido' : 'nota-de-entrega';

        return $slug.'-'.preg_replace('/[^A-Z0-9-]/', '', (string) ($document['number'] ?? '')).'.pdf';
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    public static function data(array $document): array
    {
        $type = (string) ($document['type'] ?? FarmadocTransferOrder::DOCUMENT_DELIVERY);

        return [
            'type' => $type,
            'title' => self::title($type),
            'number' => (string) ($document['number'] ?? ''),
            'status' => (string) ($document['status'] ?? 'vigente'),
            'issued_at' => $document['issued_at'] ?? null,
            'issued_by' => $document['issued_by'] ?? null,
            'voided_at' => $document['voided_at'] ?? null,
            'void_reason' => $document['void_reason'] ?? null,
            'reconstructed' => ($document['reconstructed'] ?? false) === true,
            'p' => is_array($document['payload'] ?? null) ? $document['payload'] : [],
            'logo' => self::logo(),
            'accent' => '#052F60',
            'company_name' => 'Tu Dr Group',
            'company_lines' => ['IntegraCorp · Operaciones · Inventario Diagnomóvil'],
            'generated_note' => 'Copia de IntegraCorp del documento emitido por Farmadoc. Número y contenido son los mismos en los dos sistemas.',
        ];
    }

    /**
     * @param  array<string, mixed>  $document
     */
    public static function render(array $document): string
    {
        return Pdf::loadView('documents.farmadoc.mene-grande-transfer-document', self::data($document))
            ->setPaper('letter')
            ->setOption('isFontSubsettingEnabled', true)
            ->output();
    }

    private static function logo(): ?string
    {
        $path = public_path('image/logoNewPdf.png');

        return is_readable($path) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($path)) : null;
    }
}
