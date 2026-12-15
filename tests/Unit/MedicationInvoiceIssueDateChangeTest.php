<?php

declare(strict_types=1);

use App\Models\BcvHistoricalRate;
use App\Models\OperationAccountsReceivable;
use App\Models\OperationCoordinationService;
use App\Models\OperationMedicationInvoice as Invoice;
use App\Models\OperationMedicationInvoiceEvent;
use App\Models\User;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use App\Support\Operations\MedicationInvoiceException;
use App\Support\Operations\MedicationInvoiceIssueDateChange;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    DB::beginTransaction();
    Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00'));

    $this->user = (new User)->forceFill(['id' => 0, 'name' => 'QA Analista', 'email' => 'qa@tudrencasa.com']);
    $this->service = OperationCoordinationService::query()->orderBy('id')->firstOrFail();
    // La fecha del servicio de prueba: el 01/12/2026.
    $this->service->forceFill(['created_at' => Carbon::parse('2026-12-01 08:00:00')])->saveQuietly();

    // Tasas conocidas para no depender de la API: el 05/12 (viernes) y nada el fin de semana.
    foreach (['2026-12-05' => 400.5, '2026-12-10' => 450.25, '2026-12-15' => 500] as $date => $rate) {
        BcvHistoricalRate::query()->updateOrCreate(['rate_date' => $date], ['rate' => $rate, 'source' => 'qa']);
    }

    $this->invoice = function (array $attributes = []): Invoice {
        $invoice = (new Invoice)->forceFill([
            'invoice_number' => 'FAC-QA-'.uniqid(),
            'patient_name' => 'PACIENTE QA',
            'status' => Invoice::STATUS_PENDING_PAYMENT,
            'claim_number' => 'SIN-QA-1',
            'operation_coordination_service_id' => $this->service->id,
            'total_usd' => 10,
            'bcv_rate' => 300,
            'total_ves' => 3000,
            'issued_at' => Carbon::parse('2026-12-12 15:42:10'),
            ...$attributes,
        ]);
        $invoice->save();

        OperationAccountsReceivable::query()->create([
            'operation_coordination_service_id' => $this->service->id,
            'operation_medication_invoice_id' => $invoice->id,
            'quote_amount_usd' => 10,
            'quote_amount_ves' => 3000,
            'bcv_rate' => 300,
            'status' => OperationAccountsReceivable::STATUS_PENDING_PAYMENT,
        ]);

        return $invoice;
    };
});

afterEach(function (): void {
    Carbon::setTestNow();
    DB::rollBack();
});

it('cambia la fecha conservando la hora, recalcula los Bs. con la tasa de ese día y lo deja en la bitácora', function (): void {
    $invoice = ($this->invoice)();

    $result = MedicationInvoiceIssueDateChange::changeMany([$invoice->id], '2026-12-10', 'La aseguradora pide la fecha del cierre', $this->user);
    $invoice->refresh();
    $receivable = OperationAccountsReceivable::query()->where('operation_medication_invoice_id', $invoice->id)->firstOrFail();
    $event = OperationMedicationInvoiceEvent::query()->where('operation_medication_invoice_id', $invoice->id)->firstOrFail();

    expect($result['changed'])->toHaveCount(1)
        ->and($result['skipped'])->toBe([])
        ->and($invoice->issued_at->format('Y-m-d H:i:s'))->toBe('2026-12-10 15:42:10')
        ->and((float) $invoice->bcv_rate)->toBe(450.25)
        ->and((float) $invoice->total_ves)->toBe(4502.5)
        ->and((float) $invoice->total_usd)->toBe(10.0)
        ->and((float) $receivable->quote_amount_ves)->toBe(4502.5)
        ->and((float) $receivable->bcv_rate)->toBe(450.25)
        ->and($event->event)->toBe(OperationMedicationInvoiceEvent::EVENT_ISSUE_DATE_CHANGED)
        ->and($event->description)->toContain('12/12/2026 → 10/12/2026')
        ->and($event->description)->toContain('Bs. 3.000,00 → Bs. 4.502,50')
        ->and($event->description)->toContain('Motivo: La aseguradora pide la fecha del cierre.')
        ->and($event->user_name)->toBe('QA Analista')
        ->and($event->payload['before']['total_ves'])->toBe('3000.00')
        ->and($event->payload['after']['bcv_rate'])->toBe('450.25');
});

it('en fin de semana usa la última tasa publicada y con la fecha de hoy no deja la hora en el futuro', function (): void {
    $weekend = ($this->invoice)();
    $today = ($this->invoice)();

    MedicationInvoiceIssueDateChange::changeMany([$weekend->id], '2026-12-06', 'Fecha del siniestro', $this->user);

    expect((float) $weekend->refresh()->bcv_rate)->toBe(400.5)
        ->and(OperationMedicationInvoiceEvent::query()->where('operation_medication_invoice_id', $weekend->id)->value('description'))->toContain('tasa BCV del 05/12/2026');

    MedicationInvoiceIssueDateChange::changeMany([$today->id], '2026-12-15', 'Reemisión con la tasa de hoy', $this->user);

    expect($today->refresh()->issued_at->format('Y-m-d H:i'))->toBe('2026-12-15 10:00')
        ->and((float) $today->total_ves)->toBe(5000.0);
});

it('omite las que no están pendientes por cobrar, las que no tienen siniestro y las anteriores al servicio', function (): void {
    $ok = ($this->invoice)();
    $invoiced = ($this->invoice)(['status' => Invoice::STATUS_INVOICED]);
    $paid = ($this->invoice)(['status' => Invoice::STATUS_PAID]);
    $noClaim = ($this->invoice)(['claim_number' => null]);
    $early = ($this->invoice)();

    $result = MedicationInvoiceIssueDateChange::changeMany([$ok->id, $invoiced->id, $paid->id, $noClaim->id], '2026-12-10', 'Cambio en lote', $this->user);

    expect(array_column($result['changed'], 'number'))->toBe([$ok->invoice_number])
        ->and(array_column($result['skipped'], 'reason'))->toBe(['no está pendiente por cobrar.', 'no está pendiente por cobrar.', 'no tiene N.º de siniestro.'])
        ->and((float) $invoiced->refresh()->total_ves)->toBe(3000.0)
        ->and(OperationMedicationInvoiceEvent::query()->whereIn('operation_medication_invoice_id', [$invoiced->id, $paid->id, $noClaim->id])->exists())->toBeFalse();

    $before = MedicationInvoiceIssueDateChange::changeMany([$early->id], '2026-11-20', 'Antes del servicio', $this->user);

    expect($before['changed'])->toBe([])
        ->and($before['skipped'][0]['reason'])->toContain('anterior al servicio (01/12/2026)');
});

it('no cambia nada con fecha futura, sin motivo o sin tasa para la fecha', function (): void {
    $invoice = ($this->invoice)();

    expect(fn () => MedicationInvoiceIssueDateChange::changeMany([$invoice->id], '2026-12-16', 'Fecha futura', $this->user))->toThrow(MedicationInvoiceException::class, 'no puede ser futura')
        ->and(fn () => MedicationInvoiceIssueDateChange::changeMany([$invoice->id], '2026-12-10', '  ', $this->user))->toThrow(MedicationInvoiceException::class, 'motivo')
        ->and(fn () => MedicationInvoiceIssueDateChange::changeMany([$invoice->id], 'ayer', 'Fecha inválida', $this->user))->toThrow(MedicationInvoiceException::class, 'fecha de emisión válida')
        ->and(fn () => MedicationInvoiceIssueDateChange::changeMany([$invoice->id], '1990-01-01', 'Sin tasa', $this->user))->toThrow(MedicationInvoiceException::class, 'No hay tasa BCV');

    expect((float) $invoice->refresh()->total_ves)->toBe(3000.0)
        ->and(OperationMedicationInvoiceEvent::query()->where('operation_medication_invoice_id', $invoice->id)->exists())->toBeFalse();
});

it('la acción masiva existe en la tabla con su permiso propio', function (): void {
    $table = file_get_contents(app_path('Filament/Operations/Resources/OperationMedicationInvoices/Tables/OperationMedicationInvoicesTable.php'));
    $action = file_get_contents(app_path('Filament/Operations/Resources/OperationMedicationInvoices/Actions/ChangeMedicationInvoicesIssueDateBulkAction.php'));

    expect($table)->toContain('ChangeMedicationInvoicesIssueDateBulkAction::make()')
        ->and($action)->toContain('->visible(fn (): bool => MedicationInvoiceActions::canChangeIssueDate())')
        ->and($action)->toContain('! MedicationInvoiceActions::canChangeIssueDate()')
        ->and(BusinessFilamentActionPermissionRegistry::CHANGE_MEDICATION_INVOICE_ISSUE_DATE)->toBe('cambiar-fecha-emision-factura-medicamentos')
        ->and(DB::table('permissions')->where('slug', BusinessFilamentActionPermissionRegistry::CHANGE_MEDICATION_INVOICE_ISSUE_DATE)->exists())->toBeTrue();
});
