<?php

declare(strict_types=1);

use App\Models\FarmadocBranchDispatch;
use App\Models\OperationCoordinationService;
use App\Models\OperationServiceOrder;
use App\Models\TelemedicineConsultationPatient;
use App\Models\TelemedicinePatientMedications;
use App\Models\TelemedicineReceiptContact;
use App\Models\User;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Farmadoc\FarmadocDeliveryTrace;
use App\Support\Telemedicine\TelemedicineDirectMedicationDelivery;
use App\Support\Telemedicine\TelemedicineReceiptUploadLinks;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(Tests\TestCase::class);

/**
 * Link para que un tercero cargue el comprobante de la gestión directa: el registro genera todo
 * (orden EN GESTION y descuento en Farmadoc), cada foto cubre los medicamentos elegidos y la orden
 * se finaliza cuando todos tienen foto. Escribe en una transacción revertida; disco y Farmadoc simulados.
 */
const RECEIPT_LINK_BRANCH = 990011;

beforeEach(function (): void {
    if (! Schema::hasTable('telemedicine_receipt_upload_links') || ! Schema::hasTable('telemedicine_receipt_contacts')) {
        $this->markTestSkipped('Faltan las migraciones del link del comprobante.');
    }

    Cache::put(FarmadocMeneGrandeInventoryClient::CACHE_KEY.'.'.RECEIPT_LINK_BRANCH, [
        'branch_id' => RECEIPT_LINK_BRANCH, 'branch_name' => 'SUCURSAL QA', 'generated_at' => now()->toIso8601String(), 'fetched_at' => now()->toIso8601String(), 'stale' => false, 'error' => null,
        'rows' => [
            ['inventory_id' => 601, 'product_id' => 9601, 'name' => 'QA LOSARTAN 50MG', 'category' => 'MEDICAMENTOS', 'available_quantity' => 10, 'sale_price_with_vat' => 2.5],
            ['inventory_id' => 602, 'product_id' => 9602, 'name' => 'QA OMEPRAZOL 20MG', 'category' => 'MEDICAMENTOS', 'available_quantity' => 10, 'sale_price_with_vat' => 3.0],
        ],
    ], 300);

    Storage::fake('public');
    DB::beginTransaction();

    $this->coordination = OperationCoordinationService::query()->where('specific_service', 'MEDICAMENTOS')->whereNotNull('telemedicine_consultation_patient_id')->latest('id')->first();
    $this->doctor = User::query()->whereNotNull('doctor_id')->first();

    if (! $this->coordination instanceof OperationCoordinationService || ! $this->doctor instanceof User) {
        $this->markTestSkipped('No hay un servicio de medicamentos con consulta o un usuario médico.');
    }

    $this->actingAs($this->doctor);
    $this->consultation = TelemedicineConsultationPatient::query()->findOrFail($this->coordination->telemedicine_consultation_patient_id);
});

afterEach(function (): void {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    FarmadocDeliveryTrace::releaseOrderNumberLock();
    Cache::forget(FarmadocMeneGrandeInventoryClient::CACHE_KEY.'.'.RECEIPT_LINK_BRANCH);
});

function receiptLinkMedication(TelemedicineConsultationPatient $consultation, OperationCoordinationService $coordination, string $name, int $inventoryId): TelemedicinePatientMedications
{
    return TelemedicinePatientMedications::query()->create([
        'telemedicine_patient_id' => $consultation->telemedicine_patient_id,
        'telemedicine_case_id' => $consultation->telemedicine_case_id,
        'telemedicine_consultation_patient_id' => $consultation->getKey(),
        'operation_coordination_service_id' => $coordination->getKey(),
        'medicine' => $name,
        'indications' => 'QA',
        'quantity' => 2,
        'status' => 'PENDIENTE',
        'is_covered' => true,
        'farmadoc_branch_id' => RECEIPT_LINK_BRANCH,
        'farmadoc_branch_name' => 'SUCURSAL QA',
        'farmadoc_inventory_id' => $inventoryId,
        'farmadoc_product_id' => $inventoryId + 9000,
    ]);
}

it('valida a quién se envía el link y guarda la persona para la próxima vez', function (): void {
    expect(fn () => TelemedicineReceiptUploadLinks::recipientFromFormData(['receipt_link' => ['name' => 'X']]))->toThrow(ValidationException::class)
        ->and(fn () => TelemedicineReceiptUploadLinks::recipientFromFormData(['receipt_link' => ['phone' => '02121234567']]))->toThrow(ValidationException::class);

    $recipient = TelemedicineReceiptUploadLinks::recipientFromFormData(['receipt_link' => ['name' => 'Enf. QA', 'phone' => '0414-1234567', 'email' => 'QA@Example.com']]);
    TelemedicineReceiptUploadLinks::rememberContact($this->doctor, $recipient);
    $contactId = TelemedicineReceiptContact::query()->where('user_id', $this->doctor->id)->where('phone', '584141234567')->value('id');

    expect($recipient)->toBe(['name' => 'Enf. QA', 'phone' => '584141234567', 'email' => 'qa@example.com'])
        ->and(TelemedicineReceiptUploadLinks::contactOptions($this->doctor))->toHaveKey($contactId)
        ->and(TelemedicineReceiptUploadLinks::recipientFromFormData(['receipt_link' => ['contact_id' => $contactId]], $this->doctor)['phone'])->toBe('584141234567');
});

it('registra todo, cada foto cubre lo elegido y la orden se finaliza cuando todos tienen foto', function (): void {
    $first = receiptLinkMedication($this->consultation, $this->coordination, 'QA LOSARTAN 50MG', 601);
    $second = receiptLinkMedication($this->consultation, $this->coordination, 'QA OMEPRAZOL 20MG', 602);
    $viaLink = ['mode' => TelemedicineDirectMedicationDelivery::MODE_LINK, 'document_file' => null, 'document_type_ids' => TelemedicineDirectMedicationDelivery::defaultDocumentTypeIds()];

    $summary = TelemedicineDirectMedicationDelivery::apply($this->consultation, $this->coordination, [$first->id => $viaLink, $second->id => $viaLink], ['id' => RECEIPT_LINK_BRANCH, 'name' => 'SUCURSAL QA'], $this->doctor, 'DR QA', ['name' => 'Enf. QA', 'phone' => '584141234567', 'email' => null]);
    $order = OperationServiceOrder::query()->where('order_number', $summary['awaiting_orders'][0])->firstOrFail();
    $token = basename((string) parse_url((string) $summary['link_url'], PHP_URL_PATH));
    $link = TelemedicineReceiptUploadLinks::findByToken($token);

    expect($summary['error'])->toBeNull()
        ->and($order->status)->toBe('EN GESTION')
        ->and(FarmadocBranchDispatch::query()->where('operation_service_order_id', $order->id)->count())->toBe(1)
        ->and($link?->token_hash)->toBe(hash('sha256', $token))
        ->and(TelemedicineReceiptUploadLinks::state($link))->toBe(TelemedicineReceiptUploadLinks::STATE_ACTIVE);

    expect(fn () => TelemedicineReceiptUploadLinks::registerUpload($link, UploadedFile::fake()->create('x.txt', 10, 'text/plain'), [$first->id]))->toThrow(ValidationException::class);

    $partial = TelemedicineReceiptUploadLinks::registerUpload($link->refresh(), UploadedFile::fake()->image('foto1.jpg'), [$first->id]);

    expect($partial['finalized_orders'])->toBe([])
        ->and($partial['pending'])->toBe(1)
        ->and($order->refresh()->status)->toBe('EN GESTION');

    $final = TelemedicineReceiptUploadLinks::registerUpload($link->refresh(), UploadedFile::fake()->image('foto2.jpg'), [$second->id]);

    expect($final['completed'])->toBeTrue()
        ->and($order->refresh()->status)->toBe('FINALIZADO')
        ->and($first->refresh()->status)->toBe('FINALIZADO')
        ->and($second->refresh()->status)->toBe('FINALIZADO')
        ->and(FarmadocBranchDispatch::query()->where('operation_service_order_id', $order->id)->count())->toBe(1)
        ->and(TelemedicineReceiptUploadLinks::state($link->refresh()))->toBe(TelemedicineReceiptUploadLinks::STATE_COMPLETED);
});

it('el link vence, se puede regenerar y queda sin efecto si Operaciones finaliza primero', function (): void {
    $medication = receiptLinkMedication($this->consultation, $this->coordination, 'QA LOSARTAN 50MG', 601);
    $summary = TelemedicineDirectMedicationDelivery::apply($this->consultation, $this->coordination, [$medication->id => ['mode' => TelemedicineDirectMedicationDelivery::MODE_LINK, 'document_file' => null, 'document_type_ids' => []]], ['id' => RECEIPT_LINK_BRANCH, 'name' => 'SUCURSAL QA'], $this->doctor, 'DR QA', ['name' => null, 'phone' => null, 'email' => 'qa@example.com']);
    $oldToken = basename((string) parse_url((string) $summary['link_url'], PHP_URL_PATH));
    $link = TelemedicineReceiptUploadLinks::findByToken($oldToken);
    $link->forceFill(['expires_at' => now()->subMinute()])->save();

    expect(fn () => TelemedicineReceiptUploadLinks::registerUpload($link->refresh(), UploadedFile::fake()->image('v.jpg'), [$medication->id]))->toThrow(ValidationException::class);

    $newToken = basename((string) parse_url(TelemedicineReceiptUploadLinks::regenerate($link, $this->doctor)['url'], PHP_URL_PATH));
    $order = OperationServiceOrder::query()->where('order_number', $summary['awaiting_orders'][0])->firstOrFail();

    expect(TelemedicineReceiptUploadLinks::findByToken($oldToken))->toBeNull()
        ->and(TelemedicineReceiptUploadLinks::state(TelemedicineReceiptUploadLinks::findByToken($newToken)))->toBe(TelemedicineReceiptUploadLinks::STATE_ACTIVE);

    $order->forceFill(['status' => 'FINALIZADO'])->saveQuietly();

    expect(TelemedicineReceiptUploadLinks::state(TelemedicineReceiptUploadLinks::findByToken($newToken)))->toBe(TelemedicineReceiptUploadLinks::STATE_CLOSED);
});
