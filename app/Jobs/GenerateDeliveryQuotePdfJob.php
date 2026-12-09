<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\OperationCoordinationService;
use App\Models\OperationQuoteGenerator;
use App\Models\OperationServiceOrder;
use App\Services\OperationQuoteGeneratorPdfService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * PDF de la cotización que nace de una entrega del Inventario TDG (gestión directa o comprobante del
 * analista). Va en cola para que ni el médico ni el analista esperen a DomPDF. Idempotente: si ya hay
 * PDF no lo regenera; la orden toma la ruta si aún no la tiene.
 */
class GenerateDeliveryQuotePdfJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public readonly int $quoteId, public readonly float $bcvRate) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(): void
    {
        $quote = OperationQuoteGenerator::query()->find($this->quoteId);

        if (! $quote instanceof OperationQuoteGenerator) {
            return;
        }

        if (blank($quote->quote_pdf_path)) {
            $coordination = OperationCoordinationService::query()->find($quote->operation_coordination_service_id);

            if (! $coordination instanceof OperationCoordinationService) {
                return;
            }

            $quote->forceFill(['quote_pdf_path' => OperationQuoteGeneratorPdfService::store($quote, $coordination, $this->bcvRate)])->save();
        }

        if (filled($quote->operation_service_order_id)) {
            OperationServiceOrder::query()
                ->whereKey($quote->operation_service_order_id)
                ->whereNull('associated_quote_pdf_path')
                ->update(['associated_quote_pdf_path' => $quote->quote_pdf_path]);
        }
    }
}
