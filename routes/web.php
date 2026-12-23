<?php

use App\Http\Controllers\AdministrationAgencyReportsExportController;
use App\Http\Controllers\AdministrationAgentReportsExportController;
use App\Http\Controllers\AffiliationBusinessDocumentsController;
use App\Http\Controllers\AffiliationCorporateBusinessDocumentsController;
use App\Http\Controllers\AffiliationCorporateFichaPdfController;
use App\Http\Controllers\AffiliationFichaPdfController;
use App\Http\Controllers\AgenciasTdevPresentationController;
use App\Http\Controllers\ApiBcvController;
use App\Http\Controllers\BirthdayAnimationAccessController;
use App\Http\Controllers\BirthdayCouponRedemptionController;
use App\Http\Controllers\Business\CorporateAgendaInvitationResponseController;
use App\Http\Controllers\Business\MarkHelpdeskTicketInProgressController;
use App\Http\Controllers\BusinessAgencyFichaPdfController;
use App\Http\Controllers\BusinessAgentFichaPdfController;
use App\Http\Controllers\BusinessAppointmentsController;
use App\Http\Controllers\BusinessPlanGeneratorPdfController;
use App\Http\Controllers\BusinessTravelAgencyFichaPdfController;
use App\Http\Controllers\CierreMesController;
use App\Http\Controllers\CorporateQuotePdfController;
use App\Http\Controllers\DoctorNurseFichaPdfController;
use App\Http\Controllers\FormularioExternoController;
use App\Http\Controllers\HelpdeskAttachmentDownloadController;
use App\Http\Controllers\HelpdeskFlowProcessFileController;
use App\Http\Controllers\HelpdeskVideoTutorialFileController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Operations\DoctorNurseDocumentAuditController;
use App\Http\Controllers\Operations\OperationCoordinationClinicDocumentDownloadController;
use App\Http\Controllers\Operations\SupplierDocumentAuditController;
use App\Http\Controllers\OperationServiceOrderPdfController;
use App\Http\Controllers\PdfController;
use App\Http\Controllers\PresentationHubController;
use App\Http\Controllers\ProspectAgentFichaPdfController;
use App\Http\Controllers\PublicChatController;
use App\Http\Controllers\ScrumPresentationController;
use App\Http\Controllers\SupplierFichaPdfController;
use App\Http\Controllers\SupplierReportPdfController;
use App\Http\Controllers\TarjetaAfiliacionController;
use App\Http\Controllers\TdgCalendarSchedulePdfController;
use App\Http\Controllers\TechnologyAdvancesPresentationController;
use App\Http\Controllers\TelemedicineSchemaDocumentationController;
use App\Http\Controllers\TelemedicineSchemaDocumentationTemporaryLinkController;
use App\Http\Controllers\UtilsController;
use App\Http\Middleware\EnsurePresentationHubAccess;
use App\Mail\NotificationRenewAffiliationMail;
use App\Models\AgentDocument;
use App\Models\Benefit;
use App\Models\BirthdayNotification;
use App\Models\Collection;
use App\Models\Guest;
use App\Support\SecurityAudit;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Livewire\Volt\Volt;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

Volt::route('/', 'volt.integracorp.hub-login')->name('home');

Volt::route('/recuperar-contrasena', 'volt.integracorp.hub-forgot-password')->name('integracorp.hub.password.request');

Volt::route('/restablecer-contrasena/{token}', 'volt.integracorp.hub-reset-password')->name('integracorp.hub.password.reset');

Route::middleware('auth')->group(function (): void {
    Volt::route('/modulos', 'volt.integracorp.hub-modules')->name('integracorp.hub.modules');
});

Route::post('/', function () {
    Filament::auth()->logout();
    session()->invalidate();
    session()->regenerateToken();

    return redirect('/');
})->name('internal');

Route::post('/external', function () {
    Filament::auth()->logout();
    session()->invalidate();
    session()->regenerateToken();

    return redirect()->to(config('parameters.REDIRECT_LOGOUT_EXTERNAL_URL'));
})->name('external');

// Route::redirect('/', '/admin');

Route::get('/at/c', function () {
    return view('create-agent');
})->name('agent.create');

Route::get('/w/p', function () {
    return view('welcome-public');
})->name('welcome.public');

Route::get('/docs/telemedicina/esquema', TelemedicineSchemaDocumentationController::class)
    ->middleware('signed')
    ->name('telemedicine.schema.documentation');

Route::get('/operations/docs/telemedicina/esquema/enlace-temporal', TelemedicineSchemaDocumentationTemporaryLinkController::class)
    ->middleware(['web', 'auth'])
    ->name('telemedicine.schema.documentation.link');

Route::get('/ay/c', function () {
    return view('create-agency');
})->name('agency.create');

Route::get('/ay/lk/{code?}', function ($code) {
    return view('create-agent', ['code' => $code]);
})->name('agency.link.create');

Route::get('/at/lk/{code?}', function ($code) {
    return view('create-sub-agent', ['code' => $code]);
})->name('agent.link.create');

/**
 * RUTAS DE PRE-AFILIACION INDIVIDUAL Y CORPORATIVO
 *
 * @see \App\Http\Livewire\IndividualPreAffiliation
 * @see \App\Http\Livewire\CorporatePreAffiliation
 */
Route::get('/plk/{id}', function ($id) {
    return view('individual-pre-affiliation', [
        'id' => $id,
    ]);
})->name('pre-affiliation.create');

Route::get('/plk/c/{id}', function ($id) {
    return view('corporate-pre-affiliation', [
        'id' => $id,
    ]);
})->name('corporate-pre-affiliation.create');

Route::get('/nb/{token}', App\Livewire\CompanyAssociateRegistration::class)
    ->name('company-associates.register');

// Link público para que un tercero cargue la foto del comprobante de entrega (gestión directa).
Route::get('/comprobante-entrega/{token}', App\Livewire\TelemedicineReceiptUpload::class)
    ->where('token', '[A-Za-z0-9]{1,100}')
    ->middleware('throttle:60,1')
    ->name('telemedicine-receipt-upload.show');

Route::get('/tdev/web/{token}', App\Livewire\TdevAgencyLanding::class)
    ->name('tdev-agencies.landing');

Route::get('/tdev/agencia/{token}', App\Livewire\TdevAgencyRegistration::class)
    ->name('tdev-agencies.register');

Route::get('/tdev/{token}', App\Livewire\TdevAgentRegistration::class)
    ->name('tdev-agents.register');

Route::get('/viajes/agencia/{token}', App\Livewire\TravelAgencyRegistration::class)
    ->name('travel-agencies.register');

Route::get('/viajes/agente/{token}', App\Livewire\TravelAgentRegistration::class)
    ->name('travel-agents.register');

Route::view('dashboard', 'dashboard')
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::get('operations/farmadoc-orders/{farmadocOrder}/nota-de-entrega', App\Http\Controllers\Operations\FarmadocDeliveryNoteController::class)
    ->middleware(['web', 'auth'])
    ->whereNumber('farmadocOrder')
    ->name('operations.farmadoc-orders.delivery-note');

Route::get('operations/farmadoc-orders/{farmadocOrder}/nota-de-recibido', App\Http\Controllers\Operations\FarmadocReceiptNoteController::class)
    ->middleware(['web', 'auth'])
    ->whereNumber('farmadocOrder')
    ->name('operations.farmadoc-orders.receipt-note');

Route::get('operations/pedidos-mene-grande/{farmadocTransferOrder}/notas/{number}', App\Http\Controllers\Operations\FarmadocTransferOrderDocumentController::class)
    ->middleware(['web', 'auth'])
    ->whereNumber('farmadocTransferOrder')
    ->where('number', 'N[ER]-[0-9]{6,9}')
    ->name('operations.farmadoc-transfer-orders.document');

Route::get('operations/inventario-tdg/bitacora/pdf', App\Http\Controllers\Operations\FarmadocInventoryLogbookPdfController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.tdg-inventory.logbook.pdf');

Route::get('operations/export-suppliers-csv', App\Http\Controllers\SupplierExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.suppliers.export-csv');

Route::get('operations/export-doctor-nurses-csv', App\Http\Controllers\DoctorNurseExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.doctor-nurses.export-csv');

Route::get('operations/export-inventory-products-csv', App\Http\Controllers\OperationInventoryProductExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.inventory-products.export-csv');

Route::get('operations/export-inventory-entries-csv', App\Http\Controllers\OperationInventoryEntryExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.inventory-entries.export-csv');

Route::get('operations/export-inventory-outflows-csv', App\Http\Controllers\OperationInventoryOutflowExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.inventory-outflows.export-csv');

Route::get('operations/export-operation-service-orders-csv', App\Http\Controllers\OperationServiceOrderExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.operation-service-orders.export-csv');

Route::get('operations/export-cuentas-por-pagar-csv', App\Http\Controllers\OperationAccountsPayableExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.operation-accounts-payables.export-csv');

Route::get('operations/telemedicine-patients/siniestralidad/preview', [App\Http\Controllers\TelemedicinePatientSiniestralidadReportController::class, 'previewPdf'])
    ->middleware(['web', 'auth'])
    ->name('operations.telemedicine-patients.siniestralidad.preview');

Route::get('operations/telemedicine-patients/siniestralidad/pdf', [App\Http\Controllers\TelemedicinePatientSiniestralidadReportController::class, 'downloadPdf'])
    ->middleware(['web', 'auth'])
    ->name('operations.telemedicine-patients.siniestralidad.pdf');

Route::get('guardias/cronograma/pdf', TdgCalendarSchedulePdfController::class)
    ->middleware(['web', 'auth'])
    ->name('tdg-calendar.schedule-pdf');

Route::get('operations/guardias-medicas/pdf', App\Http\Controllers\MedicalGuardSchedulePdfController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.medical-guards.pdf');

Route::get('operations/telemedicine-patients/siniestralidad/csv', [App\Http\Controllers\TelemedicinePatientSiniestralidadReportController::class, 'downloadCsv'])
    ->middleware(['web', 'auth'])
    ->name('operations.telemedicine-patients.siniestralidad.csv');

Route::get('operations/telemedicine-patients/{patient}/siniestralidad-detalle/preview', [App\Http\Controllers\TelemedicinePatientDetailedSiniestralidadReportController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('operations.telemedicine-patients.siniestralidad-detalle.preview');

Route::get('operations/telemedicine-patients/{patient}/siniestralidad-detalle/pdf', [App\Http\Controllers\TelemedicinePatientDetailedSiniestralidadReportController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('operations.telemedicine-patients.siniestralidad-detalle.pdf');

Route::get('operations/reportes/descargar/{file}', App\Http\Controllers\OperationReportDownloadController::class)
    ->middleware(['web', 'auth'])
    ->where('file', 'reporte-operaciones-[a-z0-9-]+\.(xlsx|csv|pdf)')
    ->name('operations.reports.download');

Route::get('organigrama/exportes/{file}', App\Http\Controllers\OrgChartExportDownloadController::class)
    ->middleware(['web', 'auth'])
    ->where('file', App\Support\OrgStructure\OrgChartPdfExporter::FILE_PATTERN)
    ->name('org-structure.exports.download');

Route::get('administration/libros-fiscales/{book}/{period}/{format}', App\Http\Controllers\FiscalBookDownloadController::class)
    ->middleware(['web', 'auth'])
    ->where(['book' => 'ventas|compras', 'period' => '\d{4}-\d{2}', 'format' => 'xlsx|pdf'])
    ->name('administration.fiscal-books.download');

Route::get('administration/reportes/descargar/{file}', App\Http\Controllers\AdministrationReportDownloadController::class)
    ->middleware(['web', 'auth'])
    ->where('file', 'reporte-administracion-[a-z0-9-]+\.(xlsx|csv|pdf)')
    ->name('administration.reports.download');

Route::get('operations/operation-service-orders/report/preview', [App\Http\Controllers\OperationServiceOrderTableReportPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('operations.operation-service-orders.report.preview');

Route::get('operations/operation-service-orders/report/download', [App\Http\Controllers\OperationServiceOrderTableReportPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('operations.operation-service-orders.report.download');

Route::get('operations/doctor-nurses/{doctorNurse}/ficha/preview', [DoctorNurseFichaPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('operations.doctor-nurses.ficha.preview');

Route::get('operations/doctor-nurses/{doctorNurse}/ficha/download', [DoctorNurseFichaPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('operations.doctor-nurses.ficha.download');

Route::get('operations/doctor-nurses/{doctorNurse}/documents/{index}/download', [DoctorNurseDocumentAuditController::class, 'downloadAffiliationDocument'])
    ->middleware(['web', 'auth'])
    ->whereNumber('index')
    ->name('operations.doctor-nurses.documents.download');

Route::get('operations/doctor-nurses/{doctorNurse}/carta-acceptance/preview', [DoctorNurseDocumentAuditController::class, 'previewCartaAcceptance'])
    ->middleware(['web', 'auth'])
    ->name('operations.doctor-nurses.carta-acceptance.preview');

Route::get('operations/doctor-nurses/{doctorNurse}/carta-acceptance/download', [DoctorNurseDocumentAuditController::class, 'downloadCartaAcceptance'])
    ->middleware(['web', 'auth'])
    ->name('operations.doctor-nurses.carta-acceptance.download');

Route::get('business/companies/{path?}', function (?string $path = null) {
    $target = '/business/nuevos-negocios/companies';

    if (filled($path)) {
        $target .= '/'.$path;
    }

    $query = request()->getQueryString();

    return redirect($query ? "{$target}?{$query}" : $target, 301);
})->where('path', '.*');

Route::get('business/company-associates/{path?}', function (?string $path = null) {
    $target = '/business/nuevos-negocios/company-associates';

    if (filled($path)) {
        $target .= '/'.$path;
    }

    $query = request()->getQueryString();

    return redirect($query ? "{$target}?{$query}" : $target, 301);
})->where('path', '.*');

/**
 * Actividad de usuarios → descarga del reporte por rango (CSV para Excel). Mismo
 * permiso que la pantalla (`actividad-usuarios`), verificado en el controlador.
 */
Route::get('business/export-user-activity-csv', App\Http\Controllers\UserActivityExportCsvController::class)
    ->middleware(['auth', 'throttle:20,1'])
    ->name('business.user-activity.export');

/**
 * Negocios → Diseño de cotización: vista previa del PDF con lo que el analista tiene en pantalla.
 * URL firmada de 30 minutos; el controlador exige el permiso `disenio-de-cotizacion`.
 */
Route::get('business/quote-designs/preview/{token}', App\Http\Controllers\QuoteDesignPreviewController::class)
    ->middleware(['web', 'auth', 'signed'])
    ->name('business.quote-designs.preview');

Route::get('business/export-prospect-agents-csv', App\Http\Controllers\ProspectAgentExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.prospect-agents.export-csv');

Route::get('business/export-travel-agencies-csv', App\Http\Controllers\TravelAgencyExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.travel-agencies.export-csv');

Route::get('business/export-agencies-csv', App\Http\Controllers\AgencyExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.agencies.export-csv');

Route::get('business/export-agents-csv', App\Http\Controllers\AgentExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.agents.export-csv');

Route::get('business/export-corporate-quote-requests-csv', App\Http\Controllers\CorporateQuoteRequestExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.corporate-quote-requests.export-csv');

Route::get('business/export-cities-csv', App\Http\Controllers\CityExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.cities.export-csv');

Route::get('business/export-business-appointments-csv', App\Http\Controllers\BusinessAppointmentExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.business-appointments.export-csv');

Route::get('business/export-company-associates-csv', App\Http\Controllers\CompanyAssociateExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.company-associates.export-csv');

Route::get('business/export-corporate-quotes-csv', App\Http\Controllers\CorporateQuoteExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.corporate-quotes.export-csv');

Route::get('business/export-corporate-quote-data-csv', App\Http\Controllers\CorporateQuoteDataExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.corporate-quote-data.export-csv');

Route::get('business/export-affiliation-corporates-population-csv', App\Http\Controllers\AffiliationCorporatePopulationExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-corporates.export-population-csv');

Route::get('business/export-individual-quotes-csv', App\Http\Controllers\IndividualQuoteExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.individual-quotes.export-csv');

Route::get('business/export-renovations-csv', App\Http\Controllers\RenovationExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.renovations.export-csv');
Route::get('business/export-renovation-corporates-csv', App\Http\Controllers\RenovationCorporateExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.renovation-corporates.export-csv');

Route::get('business/export-helpdesks-csv', App\Http\Controllers\HelpdeskExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.helpdesks.export-csv');

Route::get('business/export-affiliation-corporates-report', App\Http\Controllers\CorporateAffiliationsExportController::class)
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-corporates.export-report');

Route::get('business/export-affiliation-corporates-csv', App\Http\Controllers\AffiliationCorporateExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-corporates.export-csv');

Route::get('business/export-affiliate-corporates-csv', App\Http\Controllers\AffiliateCorporateExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.affiliate-corporates.export-csv');

Route::get('business/export-affiliates-csv', App\Http\Controllers\AffiliateExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.affiliates.export-csv');

Route::get('business/export-affiliations-csv', App\Http\Controllers\AffiliationExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('business.affiliations.export-csv');

Route::get('business/export-affiliations-report', App\Http\Controllers\IndividualAffiliationsExportController::class)
    ->middleware(['web', 'auth'])
    ->name('business.affiliations.export-report');

Route::get('administration/export-helpdesks-csv', App\Http\Controllers\HelpdeskExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('administration.helpdesks.export-csv');

Route::get('administration/export-agencies-csv', App\Http\Controllers\AgencyExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('administration.agencies.export-csv');

Route::get('administration/export-agents-csv', App\Http\Controllers\AgentExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('administration.agents.export-csv');

Route::get('administration/export-affiliation-corporates-report', App\Http\Controllers\CorporateAffiliationsExportController::class)
    ->middleware(['web', 'auth'])
    ->name('administration.affiliation-corporates.export-report');

Route::get('administration/export-affiliation-corporates-csv', App\Http\Controllers\AffiliationCorporateExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('administration.affiliation-corporates.export-csv');

Route::get('administration/export-affiliate-corporates-csv', App\Http\Controllers\AffiliateCorporateExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('administration.affiliate-corporates.export-csv');

Route::get('administration/export-affiliations-report', App\Http\Controllers\IndividualAffiliationsExportController::class)
    ->middleware(['web', 'auth'])
    ->name('administration.affiliations.export-report');

Route::get('administration/export-affiliations-csv', App\Http\Controllers\AffiliationExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('administration.affiliations.export-csv');

Route::get('administration/export-affiliates-csv', App\Http\Controllers\AffiliateExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('administration.affiliates.export-csv');

Route::get('operations/export-helpdesks-csv', App\Http\Controllers\HelpdeskExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.helpdesks.export-csv');

Route::get('operations/export-indicadores-de-desempeno-csv', App\Http\Controllers\IndicadoresDeDesempenoExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.indicadores-de-desempeno.export-csv');

Route::get('operations/export-affiliate-corporates-report', App\Http\Controllers\CorporateAffiliationsExportController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.affiliate-corporates.export-report');

Route::get('operations/export-affiliate-corporates-csv', App\Http\Controllers\AffiliateCorporateExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.affiliate-corporates.export-csv');

Route::get('operations/export-affiliates-report', App\Http\Controllers\IndividualAffiliationsExportController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.affiliates.export-report');

Route::get('operations/export-affiliates-csv', App\Http\Controllers\AffiliateExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('operations.affiliates.export-csv');

Route::get('marketing/export-helpdesks-csv', App\Http\Controllers\HelpdeskExportCsvController::class)
    ->middleware(['web', 'auth'])
    ->name('marketing.helpdesks.export-csv');

Route::get('operations/suppliers/report/preview', [SupplierReportPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('operations.suppliers.report.preview');

Route::get('operations/suppliers/report/download', [SupplierReportPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('operations.suppliers.report.download');

Route::get('operations/suppliers/{supplier}/ficha/preview', [SupplierFichaPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('operations.suppliers.ficha.preview');

Route::get('operations/suppliers/{supplier}/ficha/download', [SupplierFichaPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('operations.suppliers.ficha.download');

Route::get('operations/suppliers/{supplier}/documents/{index}/download', [SupplierDocumentAuditController::class, 'downloadAffiliationDocument'])
    ->middleware(['web', 'auth'])
    ->whereNumber('index')
    ->name('operations.suppliers.documents.download');

Route::get('operations/suppliers/{supplier}/carta-acceptance/preview', [SupplierDocumentAuditController::class, 'previewCartaAcceptance'])
    ->middleware(['web', 'auth'])
    ->name('operations.suppliers.carta-acceptance.preview');

Route::get('operations/suppliers/{supplier}/carta-acceptance/download', [SupplierDocumentAuditController::class, 'downloadCartaAcceptance'])
    ->middleware(['web', 'auth'])
    ->name('operations.suppliers.carta-acceptance.download');

Route::get('operations/quality-control/surveys/{qualityControlSurvey}/pdf/preview', [\App\Http\Controllers\QualityControlPdfController::class, 'surveyPreview'])
    ->middleware(['web', 'auth'])
    ->name('operations.quality-control.survey.pdf.preview');

Route::get('operations/quality-control/surveys/{qualityControlSurvey}/pdf/download', [\App\Http\Controllers\QualityControlPdfController::class, 'surveyDownload'])
    ->middleware(['web', 'auth'])
    ->name('operations.quality-control.survey.pdf.download');

Route::get('operations/quality-control/reports/{token}/pdf/preview', [\App\Http\Controllers\QualityControlPdfController::class, 'reportPreview'])
    ->middleware(['web', 'auth'])
    ->name('operations.quality-control.report.pdf.preview');

Route::get('operations/quality-control/reports/{token}/pdf/download', [\App\Http\Controllers\QualityControlPdfController::class, 'reportDownload'])
    ->middleware(['web', 'auth'])
    ->name('operations.quality-control.report.pdf.download');

/** Copia para WhatsApp: sin sesión, solo con firma vigente (48 h). */
Route::get('qc/pdf/{share}', [\App\Http\Controllers\QualityControlPdfController::class, 'shared'])
    ->middleware(['signed'])
    ->name('quality-control.pdf.shared');

Route::get('operations/medication-invoices/{operationMedicationInvoice}/pdf/preview', [\App\Http\Controllers\MedicationInvoicePdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('operations.medication-invoices.pdf.preview');

Route::get('operations/medication-invoices/{operationMedicationInvoice}/pdf/download', [\App\Http\Controllers\MedicationInvoicePdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('operations.medication-invoices.pdf.download');

/** Lote de facturas para imprimir: solo quien lo armó, mientras no venza. */
Route::get('operations/medication-invoices-print/{token}', [\App\Http\Controllers\MedicationInvoicePrintController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{48}')
    ->middleware(['web', 'auth'])
    ->name('operations.medication-invoices.print');

Route::get('operations/medication-invoices-print/{token}/pdf', [\App\Http\Controllers\MedicationInvoicePrintController::class, 'pdf'])
    ->where('token', '[A-Za-z0-9]{48}')
    ->middleware(['web', 'auth'])
    ->name('operations.medication-invoices.print.pdf');

/** Copia de la factura para WhatsApp: sin sesión, solo con firma vigente (48 h). */
Route::get('fmp/pdf/{share}', [\App\Http\Controllers\MedicationInvoicePdfController::class, 'shared'])
    ->middleware(['signed'])
    ->name('medication-invoices.pdf.shared');

Route::get('operations/operation-service-orders/{operationServiceOrder}/pdf/preview', [OperationServiceOrderPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('operations.operation-service-orders.pdf.preview');

Route::get('operations/operation-service-orders/{operationServiceOrder}/pdf/download', [OperationServiceOrderPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('operations.operation-service-orders.pdf');

/** Expediente del caso (disco privado): portada, índice y todos los documentos en un solo PDF. */
Route::get('operations/telemedicine-cases/{telemedicineCase}/expediente/{fingerprint}', [\App\Http\Controllers\TelemedicineCaseRecordController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->where('fingerprint', '[a-f0-9]{40}')
    ->name('operations.telemedicine-cases.record.download');

Route::get('operations/coordination/clinic-documents/{document}/download', [OperationCoordinationClinicDocumentDownloadController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('operations.coordination.clinic-documents.download');

Route::get('business/medical-questionnaires/{questionnaire}/pdf', \App\Http\Controllers\MedicalQuestionnairePdfController::class)
    ->middleware(['web', 'auth'])
    ->name('business.medical-questionnaires.pdf');

Route::get('business/capitation-plans/pdf', \App\Http\Controllers\CapitationPlanPdfController::class)
    ->middleware(['web', 'auth'])
    ->name('business.capitation-plans.pdf');

Route::get('fichas/afiliado/{kind}/{affiliate}/{scope}/{panel}/{mode}', \App\Http\Controllers\AffiliateFichaPdfController::class)
    ->middleware(['web', 'auth', 'signed'])
    ->whereIn('kind', ['individual', 'corporativo'])
    ->whereNumber('affiliate')
    ->whereIn('scope', ['administracion', 'operaciones', 'todo'])
    ->whereIn('panel', ['business', 'administration', 'operations'])
    ->whereIn('mode', ['vista', 'descarga'])
    ->name('affiliate-ficha.pdf');

Route::get('business/agents/{agent}/ficha-pdf/preview', [BusinessAgentFichaPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('business.agents.ficha-pdf.preview');

Route::get('business/agents/{agent}/ficha-pdf/download', [BusinessAgentFichaPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('business.agents.ficha-pdf.download');

Route::get('business/agencies/{agency}/ficha-pdf/preview', [BusinessAgencyFichaPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('business.agencies.ficha-pdf.preview');

Route::get('business/agencies/{agency}/ficha-pdf/download', [BusinessAgencyFichaPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('business.agencies.ficha-pdf.download');

Route::get('business/travel-agencies/{travelAgency}/ficha-pdf/preview', [BusinessTravelAgencyFichaPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('business.travel-agencies.ficha-pdf.preview');

Route::get('business/travel-agencies/{travelAgency}/ficha-pdf/download', [BusinessTravelAgencyFichaPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('business.travel-agencies.ficha-pdf.download');

Route::get('business/prospect-agents/{prospectAgent}/ficha/preview', [ProspectAgentFichaPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('business.prospect-agents.ficha.preview');

Route::get('business/prospect-agents/{prospectAgent}/ficha/download', [ProspectAgentFichaPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('business.prospect-agents.ficha.download');

Route::get('business/plan-generators/{planGenerator}/pdf/preview', [BusinessPlanGeneratorPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('business.plan-generators.pdf.preview');

Route::get('business/plan-generators/{planGenerator}/pdf/download', [BusinessPlanGeneratorPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('business.plan-generators.pdf.download');

Route::get('business/affiliation-corporates/{affiliationCorporate}/ficha/preview', [AffiliationCorporateFichaPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-corporates.ficha.preview');

Route::get('business/affiliation-corporates/{affiliationCorporate}/ficha/download', [AffiliationCorporateFichaPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-corporates.ficha.download');

Route::get('business/affiliations/{affiliation}/ficha/preview', [AffiliationFichaPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('business.affiliations.ficha.preview');

Route::get('business/affiliations/{affiliation}/ficha/download', [AffiliationFichaPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('business.affiliations.ficha.download');

Route::get('administration/affiliation-corporates/{affiliationCorporate}/ficha/preview', [AffiliationCorporateFichaPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('administration.affiliation-corporates.ficha.preview');

Route::get('administration/affiliation-corporates/{affiliationCorporate}/ficha/download', [AffiliationCorporateFichaPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('administration.affiliation-corporates.ficha.download');

Route::get('administration/affiliations/{affiliation}/ficha/preview', [AffiliationFichaPdfController::class, 'preview'])
    ->middleware(['web', 'auth'])
    ->name('administration.affiliations.ficha.preview');

Route::get('administration/affiliations/{affiliation}/ficha/download', [AffiliationFichaPdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('administration.affiliations.ficha.download');

Route::get('administration/agencies/reports/export', AdministrationAgencyReportsExportController::class)
    ->middleware(['web', 'auth'])
    ->name('administration.agencies.reports.export');

Route::get('administration/agencies/sales-report/download', App\Http\Controllers\AgencySalesReportController::class)
    ->middleware(['web', 'auth'])
    ->name('administration.agencies.sales-report.download');

Route::get('administration/agents/reports/export', AdministrationAgentReportsExportController::class)
    ->middleware(['web', 'auth'])
    ->name('administration.agents.reports.export');

Route::get('business/dress-tylor-quotes/{record}/pdf', function (string $record) {
    $isPreview = request()->boolean('preview');
    $auditRoute = $isPreview
        ? 'business.dress-tylor-quotes.pdf.preview'
        : 'business.dress-tylor-quotes.pdf.download';

    try {
        $quote = \App\Models\DressTylorQuote::findOrFail($record);
        $structure = $quote->quote_structure;
        if (empty($structure)) {
            abort(404, 'Esta cotización no tiene estructura guardada para generar el PDF.');
        }

        SecurityAudit::log(
            $isPreview
                ? 'AUDIT_BUSINESS_DRESS_TYLOR_QUOTE_PDF_VIEWED'
                : 'AUDIT_BUSINESS_DRESS_TYLOR_QUOTE_PDF_DOWNLOADED',
            $auditRoute,
            [
                'panel' => 'business',
                'dress_tylor_quote_id' => $quote->id,
                'status' => $quote->status,
                'email' => $quote->email,
                'requested_record' => $record,
            ]
        );

        if ($isPreview) {
            return \App\Filament\Business\Resources\DressTylorQuotes\Schemas\DressTylorQuoteForm::generateInlinePdfFromQuoteStructure($structure);
        }

        return \App\Filament\Business\Resources\DressTylorQuotes\Schemas\DressTylorQuoteForm::generatePdfFromQuoteStructure($structure);
    } catch (\Throwable $exception) {
        SecurityAudit::log(
            'AUDIT_BUSINESS_DRESS_TYLOR_QUOTE_PDF_FAILED',
            $auditRoute,
            [
                'panel' => 'business',
                'requested_record' => $record,
                'is_preview' => $isPreview,
                'reason' => $exception->getMessage(),
            ]
        );

        throw $exception;
    }
})
    ->middleware(['web', 'auth'])
    ->name('business.dress-tylor-quotes.pdf');

Route::get('business/corporate-quotes/{corporateQuote}/pdf', [CorporateQuotePdfController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('business.corporate-quotes.pdf.download');

Route::get('administration/aviso-cobro/download/{collection}', function (Collection $collection) {
    return \App\Http\Controllers\CollectionController::generateAndDownloadAvisoDeCobro($collection);
})
    ->middleware(['web', 'auth'])
    ->name('aviso-cobro.download');

Route::get('administration/aviso-cobro/regenerate/{collection}', function (Collection $collection) {
    $ok = \App\Filament\Administration\Resources\AnnualCollections\Tables\AnnualCollectionsTable::runRegeneratePdf($collection);

    return redirect()->back()->with($ok ? 'success' : 'error', $ok ? 'Aviso de cobro regenerado.' : 'Error al regenerar.');
})
    ->middleware(['web', 'auth'])
    ->name('aviso-cobro.regenerate');

Route::post('administration/aviso-cobro/regenerate-async/{collection}', [
    \App\Http\Controllers\AvisoCobroController::class,
    'regenerateAsync',
])
    ->middleware(['web', 'auth'])
    ->name('aviso-cobro.regenerate-async');

Route::post('administration/aviso-cobro/send-email/{collection}', [
    \App\Http\Controllers\AvisoCobroController::class,
    'sendEmail',
])
    ->middleware(['web', 'auth'])
    ->name('aviso-cobro.send-email');

Route::post('administration/sales/{sale}/recibo-pago/regenerate-async', [
    \App\Http\Controllers\ReciboPagoController::class,
    'regenerateAsync',
])
    ->middleware(['web', 'auth'])
    ->name('administration.sales.recibo-pago.regenerate-async');

Route::post('administration/sales/{sale}/recibo-pago/send-email', [
    \App\Http\Controllers\ReciboPagoController::class,
    'sendEmail',
])
    ->middleware(['web', 'auth'])
    ->name('administration.sales.recibo-pago.send-email');

Route::post('business/affiliations/documents/regenerate-async/{affiliation}', [
    AffiliationBusinessDocumentsController::class,
    'regenerateAsync',
])
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-documents.regenerate-async');

Route::post('business/affiliations/documents/send-email/{affiliation}', [
    AffiliationBusinessDocumentsController::class,
    'sendEmail',
])
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-documents.send-email');

Route::post('business/affiliations/documents/send-carnet-emails/{affiliation}', [
    AffiliationBusinessDocumentsController::class,
    'sendCarnetEmails',
])
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-documents.send-carnet-emails');

/**
 * Centro de QR de tarjetas. El QR se guarda desde la página de Negocios (Livewire, solo SUPERADMIN);
 * las antiguas rutas POST que lo reemplazaban solo pedían sesión y se retiraron.
 */
Route::get('business/qr-center/imagen/{version}', \App\Http\Controllers\QrCenterImageController::class)
    ->middleware(['web', 'auth'])
    ->whereNumber('version')
    ->name('business.qr-center.image');

/**
 * Enlace estable del QR y páginas alojadas: públicos, sin sesión (cada escaneo anónimo
 * crearía una fila en `sessions`) y con límite de frecuencia.
 */
Route::get('q/{code}', \App\Http\Controllers\QrRedirectController::class)
    ->where('code', '[A-Za-z0-9]{6,16}')
    ->middleware('throttle:120,1')
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    ])
    ->name('qr.go');

Route::get('p/{slug}', \App\Http\Controllers\QrHostedPageController::class)
    ->where('slug', '[a-z0-9-]{1,80}')
    ->middleware('throttle:120,1')
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    ])
    ->name('qr.page');

/**
 * Webhook del bot de Telegram (notificaciones internas). Público, sin sesión ni
 * CSRF: lo protege la clave secreta TELEGRAM_WEBHOOK_SECRET que Telegram manda
 * en la cabecera X-Telegram-Bot-Api-Secret-Token.
 */
Route::post('telegram/webhook', \App\Http\Controllers\Telegram\TelegramWebhookController::class)
    ->middleware('throttle:120,1')
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    ])
    ->name('telegram.webhook');

/**
 * Webhook de UltraMsg: mensajes de WhatsApp recibidos (respuestas SI/NO de los pacientes
 * a la orden de servicio). Público, sin sesión ni CSRF: lo protege la clave secreta
 * ULTRAMSG_WEBHOOK_SECRET en la URL, porque UltraMsg no firma sus llamadas.
 */
Route::post('ultramsg/webhook/{secret}', \App\Http\Controllers\UltraMsg\UltraMsgWebhookController::class)
    ->middleware('throttle:300,1')
    ->where('secret', '[A-Za-z0-9_-]{24,128}')
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    ])
    ->name('ultramsg.webhook');

Route::get('business/notifications/bell-alert', App\Http\Controllers\Business\DatabaseNotificationBellAlertController::class)
    ->middleware(['web', 'auth'])
    ->name('business.notifications.bell-alert');

Route::post('business/affiliation-corporates/documents/regenerate-async/{affiliationCorporate}', [
    AffiliationCorporateBusinessDocumentsController::class,
    'regenerateAsync',
])
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-corporate-documents.regenerate-async');

Route::get('business/affiliation-corporates/documents/status/{affiliationCorporate}/{taskId}', [
    AffiliationCorporateBusinessDocumentsController::class,
    'status',
])
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-corporate-documents.status');

Route::get('reporte-aliada/verificar/{key?}', \App\Http\Controllers\WhiteCompanySalesReportVerificationController::class)
    ->name('white-company-sales-report.verify');

Route::get('certificado/verificar/{key?}', \App\Http\Controllers\AffiliationCertificateVerificationController::class)
    ->middleware('throttle:60,1')
    ->name('affiliation-certificate.verify');

Route::get('business/certificados-afiliacion/{issue}/pdf', \App\Http\Controllers\AffiliationCertificatePdfController::class)
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-certificate.pdf');

Route::get('certificado/envio/{delivery}/descargar', \App\Http\Controllers\AffiliationCertificateDeliveryDownloadController::class)
    ->middleware(['signed', 'throttle:30,1'])
    ->name('affiliation-certificate.delivery.download');

Route::get('administration/population-billing-adjustments/{adjustment}/pdf', \App\Http\Controllers\PopulationBillingAdjustmentPdfController::class)
    ->middleware(['web', 'auth'])
    ->name('administration.population-billing-adjustments.pdf');

Route::post('administration/white-companies/{whiteCompany}/sales-report/preview', [
    \App\Http\Controllers\WhiteCompanySalesReportController::class,
    'preview',
])
    ->middleware(['web', 'auth'])
    ->name('administration.white-companies.sales-report.preview');

Route::post('administration/white-companies/{whiteCompany}/sales-report/send', [
    \App\Http\Controllers\WhiteCompanySalesReportController::class,
    'send',
])
    ->middleware(['web', 'auth'])
    ->name('administration.white-companies.sales-report.send');

Route::get('business/affiliation-corporates/documents/tarjetas/{affiliationCorporate}', [
    AffiliationCorporateBusinessDocumentsController::class,
    'tarjetas',
])
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-corporate-documents.tarjetas');

Route::post('business/affiliation-corporates/documents/send-email/{affiliationCorporate}', [
    AffiliationCorporateBusinessDocumentsController::class,
    'sendEmail',
])
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-corporate-documents.send-email');

Route::post('business/affiliation-corporates/documents/send-carnet-emails/{affiliationCorporate}', [
    AffiliationCorporateBusinessDocumentsController::class,
    'sendCarnetEmails',
])
    ->middleware(['web', 'auth'])
    ->name('business.affiliation-corporate-documents.send-carnet-emails');

Route::post('business/helpdesk-tickets/{helpDesk}/mark-in-progress', MarkHelpdeskTicketInProgressController::class)
    ->middleware(['web', 'auth'])
    ->name('business.helpdesk-ticket.mark-in-progress');

Route::get('helpdesks/{helpDesk}/attachments/{index}/download', HelpdeskAttachmentDownloadController::class)
    ->middleware(['web', 'auth'])
    ->whereNumber('index')
    ->name('helpdesks.attachments.download');

Route::get('helpdesks/flow-process-files/{helpdeskFlowProcessFile}/download', [HelpdeskFlowProcessFileController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('helpdesks.flow-process-files.download');

Route::get('helpdesks/video-tutorial-files/{helpdeskVideoTutorialFile}/download', [HelpdeskVideoTutorialFileController::class, 'download'])
    ->middleware(['web', 'auth'])
    ->name('helpdesks.video-tutorial-files.download');

Route::get('agenda/invitacion/{participant}', [CorporateAgendaInvitationResponseController::class, 'show'])
    ->middleware(['web', 'signed'])
    ->name('agenda.invitation.show');

Route::post('agenda/invitacion/{participant}/responder', [CorporateAgendaInvitationResponseController::class, 'respond'])
    ->middleware(['web', 'signed'])
    ->name('agenda.invitation.respond');

Volt::route('/agent/c/{code?}', 'agentformcreate')->name('volt.agent.create');
Volt::route('/agency/c/{code?}/{type?}', 'agencyformcreate')->name('volt.agency.create');
Volt::route('/m/o/c/{code?}', 'agencymasterform')->name('master.organization.create');
Volt::route('/d/c', 'doctorFormCreate')->name('volt.doctor.create');

// Chat público guiado (UI): página Volt/Livewire en /chat/publico.
// La interfaz usa AgentOrchestrator directamente; no consume la API HTTP /api/public-chat/*.
Volt::route('/chat/publico', 'volt.public.ai_chat')->name('volt.public.ai_chat');

Route::redirect('/guia-chat', '/chat/publico', 301)->name('guia-chat');

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', 'settings/profile');

    Volt::route('settings/profile', 'settings.profile')->name('settings.profile');
    Volt::route('settings/password', 'settings.password')->name('settings.password');
    Volt::route('settings/appearance', 'settings.appearance')->name('settings.appearance');
});

/**
 * RUTAS DE VOLT
 * Cotizaciones Interactivas Individuales
 */
Route::prefix('in/{quote?}')
    ->group(function () {
        Volt::route('/w', 'volt.in.home')->name('volt.home');
        Volt::route('/c', 'volt.in.individual_quote')->name('volt.in.individual_quote');
    });

/**
 * RUTAS DE VOLT
 * Cotizaciones Interactivas Corporativas
 */
Route::prefix('cor/{quote?}')
    ->group(function () {
        Volt::route('/w', 'volt.cor.home')->name('volt.cor.home');
        Volt::route('/c', 'volt.cor.corporate_quote')->name('volt.cor.corporate_quote');
    });

require __DIR__.'/auth.php';

/**
 * RUTA PARA PRUEBAS
 */
Route::get('/pp', function () {

    $array_doc = [
        'DOCUMENTO DE IDENTIDAD',
        'FIRMA DIGITAL AGENTE',
        'W8/W9',
        'CUENTA USD',
        'CUENTA VES',
    ];

    $agents = DB::table('agents')
        ->select('id', 'email', 'phone', 'status', 'name')
        ->where('status', 'ACTIVO')
        ->get()
        ->toArray();

    for ($i = 0; $i < count($agents); $i++) {
        $array_doc_agent = [];
        $doc = AgentDocument::where('agent_id', $agents[$i]->id)->get();
        foreach ($doc as $key => $value) {
            $array_doc_agent[$key] = $value->title;
        }
        $result = array_diff($array_doc, $array_doc_agent);
        $string = implode(', ', $result);

        dd($agents[$i]);

        // Send Notificacion via Whatsapp
        NotificationController::documentUploadReminder($agents[$i]->phone, $agents[$i]->name, $string);
    }
});

Route::get('/pdf', [PdfController::class, 'generatePdf_aviso_de_pago']);

Route::get('/d', function () {

    dd(Benefit::where('plan_id', 1)->get());

    dd(Crypt::encryptString(41));

    $path = public_path('storage/COT-IND-00040.pdf');
    dd($path);

    return response()->download($path);
})->name('panel.notification.download.file');

Route::get('/flux/{name}', function ($name) {
    return view('prueba-flux', [
        'name' => $name,
    ]);
})->name('flux');

Route::get('/notify', function () {

    $array = Guest::all()->toArray();

    for ($i = 0; $i < count($array); $i++) {

        $body = <<<HTML

            Hola!👋

            Apreciado/a: *{$array[0]['firstName']} {$array[0]['lastName']}*

            Usted ha sido seleccionado para esta misión con Tu Dr. Group.
            Donde la innovación será parte de nuestras lineas de negocios de salud y viajes.

            ¿ACEPTAS LA MISIÓN?🕵🏼 Ingresa nuestro sitio web https://tudrgroup.com
            Y llena el formulario

            Más información sobre este encuentro aquí 👇🏼
            https://wa.me/+584142510805
 
            HTML;

        $params = [
            'token' => 'yuvh9eq5kn8bt666',
            'to' => $array[0]['phone'],
            'video' => 'https://tudrgroup.com/images/videoEvento1.mp4',
            'caption' => $body,
        ];
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => 'https://api.ultramsg.com/instance117518/messages/video',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_SSL_VERIFYPEER => 0,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => http_build_query($params),
            CURLOPT_HTTPHEADER => [
                'content-type: application/x-www-form-urlencoded',
            ],
        ]);

        $response = curl_exec($curl);
        $err = curl_error($curl);

        Log::info($response);
        Log::error($err);
    }

    curl_close($curl);

    dd($response);
});

Route::get('/notification', function () {

    NotificationController::notificationImage();
    // NotificationController::notificationVideo();
    dd('listo');
});

Route::get('/truncate', function () {

    // Eliminar todos los registros con id > 3
    DB::table('users')->where('id', '>', 2)->delete();

    // Reiniciar el auto-increment
    DB::statement('ALTER TABLE users AUTO_INCREMENT = 3;');
});

Route::get('/rp', function () {

    $pdf = Pdf::loadView('pr');

    // return view('pr');
    return $pdf->stream();

    // return view ('pr');

});

Route::get('/inter', function () {

    $pdf = Pdf::loadView('documents.referencia-especialista');

    return $pdf->stream();
});

Route::get('/lab', function () {

    $pdf = Pdf::loadView('documents.laboratorios');

    return $pdf->stream();
});

Route::get('/imag', function () {

    $pdf = Pdf::loadView('documents.imagenologia');

    return $pdf->stream();
});

Route::get('/tarjeta', function () {
    $data = TarjetaAfiliacionController::prepareDataForTarjetaPdfView([
        'name' => 'NOMBRE EJEMPLO APELLIDO',
        'ci' => 'V-12345678',
        'code' => 'DEMO-1',
        'plan' => 'PLAN INICIAL',
        'frecuencia' => 'ANUAL',
        'cobertura' => '15304.07',
        'desde' => '01/01/2025',
        'hasta' => '01/01/2026',
    ]);
    $pdf = Pdf::loadView('documents.tarjeta-afiliado', compact('data'));

    return $pdf->stream();
});

Route::get('/largo', function () {

    $dates = DB::table('affiliations')
        ->select('id', 'code', 'agent_id', 'code_agency', 'effective_date')
        ->get()
        ->toArray();
    // dd($dates);
    $today = Carbon::createFromFormat('d/m/Y', now()->format('d/m/Y'))->format('Y-m-d');
    // dd($today);

    for ($i = 0; $i < count($dates); $i++) {

        $effectiveDate = Carbon::createFromFormat('d/m/Y', $dates[$i]->effective_date)->format('Y-m-d');
        // dd($effectiveDate, $today);
        if ($effectiveDate == null) {
            continue;
        }

        if ($effectiveDate > $today) {
            // 1. Calculo los dias faltantes para lleguar al vencimiento
            $diasFaltantes = Carbon::parse($today)->diffInDays($effectiveDate);
            // dd($diasFaltantes);
            // Faltan 30 dias?
            if ($diasFaltantes == 30) {

                // Si la afiliacion pertenece a un agente
                if ($dates[$i]->agent_id != null) {
                    // Si pertenece a un agente
                    $dataAgent = DB::table('agents')->select('name', 'email')->where('id', $dates[$i]->agent_id)->first();
                    Mail::to($dataAgent->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 30))->onQueue('renew'));
                }

                // si la afiliacion pertenece a una agencia
                if ($dates[$i]->agent_id == null) {
                    // Si pertenece a un agente
                    $dataAgency = DB::table('agencies')->select('name_corporative', 'email')->where('code', $dates[$i]->code_agency)->first();
                    Mail::to($dataAgency->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 30))->onQueue('renew'));
                }
            }

            // Faltan 20 dias?
            if ($diasFaltantes == 20) {
                // Si la afiliacion pertenece a un agente
                if ($dates[$i]->agent_id != null) {
                    // Si pertenece a un agente
                    $dataAgent = DB::table('agents')->select('name', 'email')->where('id', $dates[$i]->agent_id)->first();
                    Mail::to($dataAgent->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 20))->onQueue('renew'));
                }

                // si la afiliacion pertenece a una agencia
                if ($dates[$i]->agent_id == null) {
                    // Si pertenece a un agente
                    $dataAgency = DB::table('agencies')->select('name_corporative', 'email')->where('code', $dates[$i]->code_agency)->first();
                    Mail::to($dataAgency->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 20))->onQueue('renew'));
                }
            }

            // Faltan 15 dias?
            if ($diasFaltantes == 15) {
                // Si la afiliacion pertenece a un agente
                if ($dates[$i]->agent_id != null) {
                    // Si pertenece a un agente
                    $dataAgent = DB::table('agents')->select('name', 'email')->where('id', $dates[$i]->agent_id)->first();
                    Mail::to($dataAgent->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 15))->onQueue('renew'));
                }

                // si la afiliacion pertenece a una agencia
                if ($dates[$i]->agent_id == null) {
                    // Si pertenece a un agente
                    $dataAgency = DB::table('agencies')->select('name_corporative', 'email')->where('code', $dates[$i]->code_agency)->first();
                    Mail::to($dataAgency->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 15))->onQueue('renew'));
                }
            }

            // Faltan 10 dias?
            if ($diasFaltantes == 10) {
                // Si la afiliacion pertenece a un agente
                if ($dates[$i]->agent_id != null) {
                    // Si pertenece a un agente
                    $dataAgent = DB::table('agents')->select('name', 'email')->where('id', $dates[$i]->agent_id)->first();
                    Mail::to($dataAgent->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 10))->onQueue('renew'));
                }

                // si la afiliacion pertenece a una agencia
                if ($dates[$i]->agent_id == null) {
                    // Si pertenece a un agente
                    $dataAgency = DB::table('agencies')->select('name_corporative', 'email')->where('code', $dates[$i]->code_agency)->first();
                    Mail::to($dataAgency->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 10))->onQueue('renew'));
                }
            }

            // Faltan 7 dias?
            if ($diasFaltantes == 7) {
                // Si la afiliacion pertenece a un agente
                if ($dates[$i]->agent_id != null) {
                    // Si pertenece a un agente
                    $dataAgent = DB::table('agents')->select('name', 'email')->where('id', $dates[$i]->agent_id)->first();
                    Mail::to($dataAgent->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 7))->onQueue('renew'));
                }

                // si la afiliacion pertenece a una agencia
                if ($dates[$i]->agent_id == null) {
                    // Si pertenece a un agente
                    $dataAgency = DB::table('agencies')->select('name_corporative', 'email')->where('code', $dates[$i]->code_agency)->first();
                    Mail::to($dataAgency->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 7))->onQueue('renew'));
                }
            }

            // Faltan 5 dias?
            if ($diasFaltantes == 5) {
                // Si la afiliacion pertenece a un agente
                if ($dates[$i]->agent_id != null) {
                    // Si pertenece a un agente
                    $dataAgent = DB::table('agents')->select('name', 'email')->where('id', $dates[$i]->agent_id)->first();
                    Mail::to($dataAgent->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 5))->onQueue('renew'));
                }

                // si la afiliacion pertenece a una agencia
                if ($dates[$i]->agent_id == null) {
                    // Si pertenece a un agente
                    $dataAgency = DB::table('agencies')->select('name_corporative', 'email')->where('code', $dates[$i]->code_agency)->first();
                    Mail::to($dataAgency->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 5))->onQueue('renew'));
                }
            }

            // Faltan 4 dias?
            if ($diasFaltantes == 4) {
                // Si la afiliacion pertenece a un agente
                if ($dates[$i]->agent_id != null) {
                    // Si pertenece a un agente
                    $dataAgent = DB::table('agents')->select('name', 'email')->where('id', $dates[$i]->agent_id)->first();
                    Mail::to($dataAgent->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 4))->onQueue('renew'));
                }

                // si la afiliacion pertenece a una agencia
                if ($dates[$i]->agent_id == null) {
                    // Si pertenece a un agente
                    $dataAgency = DB::table('agencies')->select('name_corporative', 'email')->where('code', $dates[$i]->code_agency)->first();
                    Mail::to($dataAgency->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 4))->onQueue('renew'));
                }
            }

            // Faltan 3 dias?
            if ($diasFaltantes == 3) {
                // Si la afiliacion pertenece a un agente
                if ($dates[$i]->agent_id != null) {
                    // Si pertenece a un agente
                    $dataAgent = DB::table('agents')->select('name', 'email')->where('id', $dates[$i]->agent_id)->first();
                    Mail::to($dataAgent->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 3))->onQueue('renew'));
                }

                // si la afiliacion pertenece a una agencia
                if ($dates[$i]->agent_id == null) {
                    // Si pertenece a un agente
                    $dataAgency = DB::table('agencies')->select('name_corporative', 'email')->where('code', $dates[$i]->code_agency)->first();
                    Mail::to($dataAgency->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 3))->onQueue('renew'));
                }
            }

            // Faltan 2 dias?
            if ($diasFaltantes == 2) {
                // Si la afiliacion pertenece a un agente
                if ($dates[$i]->agent_id != null) {
                    // Si pertenece a un agente
                    $dataAgent = DB::table('agents')->select('name', 'email')->where('id', $dates[$i]->agent_id)->first();
                    Mail::to($dataAgent->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 2))->onQueue('renew'));
                }

                // si la afiliacion pertenece a una agencia
                if ($dates[$i]->agent_id == null) {
                    // Si pertenece a un agente
                    $dataAgency = DB::table('agencies')->select('name_corporative', 'email')->where('code', $dates[$i]->code_agency)->first();
                    Mail::to($dataAgency->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 2))->onQueue('renew'));
                }
            }

            // Faltan 1 dias?
            if ($diasFaltantes == 1) {
                // Si la afiliacion pertenece a un agente
                if ($dates[$i]->agent_id != null) {
                    // Si pertenece a un agente
                    $dataAgent = DB::table('agents')->select('name', 'email')->where('id', $dates[$i]->agent_id)->first();
                    Mail::to($dataAgent->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 1))->onQueue('renew'));
                }

                // si la afiliacion pertenece a una agencia
                if ($dates[$i]->agent_id == null) {
                    // Si pertenece a un agente
                    $dataAgency = DB::table('agencies')->select('name_corporative', 'email')->where('code', $dates[$i]->code_agency)->first();
                    Mail::to($dataAgency->email)->queue((new NotificationRenewAffiliationMail($dates[$i]->code, 1))->onQueue('renew'));
                }
            }

            dd($effectiveDate, $today, $diasFaltantes);
        }

        if ($effectiveDate < $today) {
            // dd('es menor');
            // Actualizo el estatus
            DB::table('affiliations')->where('code', $dates[$i]->code)->update([
                'status' => 'VENCIDA-POR-RENOVAR',
            ]);
        }
    }
});

Route::get('/generar-qr', function () {
    // 1. URL que queremos codificar en el QR
    $url = 'https://tudrgroup.com';

    // 2. Generar la imagen QR en formato SVG
    // Usamos el método 'size' para definir el tamaño de la imagen (ej: 300px)
    // El método 'generate' crea la imagen SVG del código QR
    $qrCode = QrCode::size(300)->generate($url);

    // 3. Pasar el código QR (formato SVG) a la vista
    return view('qr_display', compact('qrCode', 'url'));
});

Route::view('/crear-qr', 'qr_creator')
    ->name('qr.creator');

Route::get('/r4/banesco', function () {

    $cuenta = '01340338463381064391';
    $commerceToken = '0952d954b485debb4df0f2e9e70f03382d2c849e01bc9aab29ab61c9ff3f70b3';
    $url = 'https://r4conecta.mibanco.com.ve/TransferenciaOnline/DomiciliacionCNTA';
    $tokenAuthorization = hash_hmac('sha256', $cuenta, $commerceToken);

    $headers = [
        'Content-Type: application/json',
        'Authorization: '.$tokenAuthorization,
        'Commerce: '.$commerceToken,
    ];

    $postData = [
        'docId' => 'V25798531',
        'nombre' => 'Humberto Sanchez',
        'cuenta' => '01340338463381064391',
        'monto' => '100.00',
        'concepto' => 'Pago',
    ];

    $curl = curl_init($url);

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($postData),
        CURLOPT_SSL_VERIFYPEER => true, // Verificar el certificado del servidor
        CURLOPT_SSL_VERIFYHOST => 2,    // Verificar el hostname del certificado
    ]);

    $response = curl_exec($curl);

    if (curl_errno($curl)) {
        throw new \Exception('Error en cURL: '.curl_error($curl));
    }

    // Convierto el JSON to Array
    $result = json_decode($response, true);

    if ($result === null) {
        throw new \Exception('Respuesta de la API inválida');
    }

    curl_close($curl);

    // escribo el response en la tabla de log
    // LogTransactionalR4Controller::response($result['code'], $result['message'], isset($result['uuid']) ? $result['uuid'] : null);

    // Logging de la respuesta de la API
    Log::info($cuenta);
    Log::info($commerceToken);
    Log::info($url);
    Log::info($tokenAuthorization);
    Log::info($headers);
    Log::info(json_encode($postData));

    Log::info($result);

    Log::info($result['codigo']);

    if ($result['codigo'] == '202') {

        Log::info($result['codigo']);

        $uuid = $result['uuid'];
        $url = 'https://r4conecta.mibanco.com.ve/ConsultarOperaciones';

        $tokenAuthorization = hash_hmac('sha256', $uuid, $commerceToken);

        $headers = [
            'Content-Type: application/json',
            'Authorization: '.$tokenAuthorization,
            'Commerce: '.$commerceToken,
        ];

        $id = [
            'id' => $uuid,
        ];

        $curl = curl_init($url);

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($id),
            CURLOPT_SSL_VERIFYPEER => true, // Verificar el certificado del servidor
            CURLOPT_SSL_VERIFYHOST => 2,    // Verificar el hostname del certificado
        ]);

        $responseOperacion = curl_exec($curl);

        if (curl_errno($curl)) {
            throw new \Exception('Error en cURL: '.curl_error($curl));
        }

        $resultOperacion = json_decode($responseOperacion, true);

        if ($result === null) {
            throw new \Exception('Respuesta de la API inválida');
        }

        curl_close($curl);

        Log::info($resultOperacion);
    }
});

Route::get('/r4/vzla', function () {

    $cuenta = '01020234530000310965';
    $commerceToken = '0952d954b485debb4df0f2e9e70f03382d2c849e01bc9aab29ab61c9ff3f70b3';
    $url = 'https://r4conecta.mibanco.com.ve/TransferenciaOnline/DomiciliacionCNTA';
    $tokenAuthorization = hash_hmac('sha256', $cuenta, $commerceToken);

    $headers = [
        'Content-Type: application/json',
        'Authorization: '.$tokenAuthorization,
        'Commerce: '.$commerceToken,
    ];

    $postData = [
        'docId' => 'V25798531',
        'nombre' => 'Humberto Sanchez',
        'cuenta' => '01020234530000310965',
        'monto' => '100.00',
        'concepto' => 'Pago',
    ];

    $curl = curl_init($url);

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($postData),
        CURLOPT_SSL_VERIFYPEER => true, // Verificar el certificado del servidor
        CURLOPT_SSL_VERIFYHOST => 2,    // Verificar el hostname del certificado
    ]);

    $response = curl_exec($curl);

    if (curl_errno($curl)) {
        throw new \Exception('Error en cURL: '.curl_error($curl));
    }

    // Convierto el JSON to Array
    $result = json_decode($response, true);

    if ($result === null) {
        throw new \Exception('Respuesta de la API inválida');
    }

    curl_close($curl);

    // escribo el response en la tabla de log
    // LogTransactionalR4Controller::response($result['code'], $result['message'], isset($result['uuid']) ? $result['uuid'] : null);

    // Logging de la respuesta de la API
    Log::info($cuenta);
    Log::info($commerceToken);
    Log::info($url);
    Log::info($tokenAuthorization);
    Log::info($headers);
    Log::info(json_encode($postData));

    Log::info($result);

    Log::info($result['codigo']);

    if ($result['codigo'] == '202') {

        Log::info($result['codigo']);

        $uuid = $result['uuid'];
        $url = 'https://r4conecta.mibanco.com.ve/ConsultarOperaciones';

        $tokenAuthorization = hash_hmac('sha256', $uuid, $commerceToken);

        $headers = [
            'Content-Type: application/json',
            'Authorization: '.$tokenAuthorization,
            'Commerce: '.$commerceToken,
        ];

        $id = [
            'id' => $uuid,
        ];

        $curl = curl_init($url);

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($id),
            CURLOPT_SSL_VERIFYPEER => true, // Verificar el certificado del servidor
            CURLOPT_SSL_VERIFYHOST => 2,    // Verificar el hostname del certificado
        ]);

        $responseOperacion = curl_exec($curl);

        if (curl_errno($curl)) {
            throw new \Exception('Error en cURL: '.curl_error($curl));
        }

        $resultOperacion = json_decode($responseOperacion, true);

        if ($result === null) {
            throw new \Exception('Respuesta de la API inválida');
        }

        curl_close($curl);

        Log::info($resultOperacion);
    }
});

Route::get('/r4/bnc', function () {

    $cuenta = '01910241672100021488';
    $commerceToken = '0952d954b485debb4df0f2e9e70f03382d2c849e01bc9aab29ab61c9ff3f70b3';
    $url = 'https://r4conecta.mibanco.com.ve/TransferenciaOnline/DomiciliacionCNTA';
    $tokenAuthorization = hash_hmac('sha256', $cuenta, $commerceToken);

    $headers = [
        'Content-Type: application/json',
        'Authorization: '.$tokenAuthorization,
        'Commerce: '.$commerceToken,
    ];

    $postData = [
        'docId' => 'V25798531',
        'nombre' => 'Humberto Sanchez',
        'cuenta' => '01910241672100021488',
        'monto' => '100.00',
        'concepto' => 'Pago',
    ];

    $curl = curl_init($url);

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($postData),
        CURLOPT_SSL_VERIFYPEER => true, // Verificar el certificado del servidor
        CURLOPT_SSL_VERIFYHOST => 2,    // Verificar el hostname del certificado
    ]);

    $response = curl_exec($curl);

    if (curl_errno($curl)) {
        throw new \Exception('Error en cURL: '.curl_error($curl));
    }

    // Convierto el JSON to Array
    $result = json_decode($response, true);

    if ($result === null) {
        throw new \Exception('Respuesta de la API inválida');
    }

    curl_close($curl);

    // escribo el response en la tabla de log
    // LogTransactionalR4Controller::response($result['code'], $result['message'], isset($result['uuid']) ? $result['uuid'] : null);

    // Logging de la respuesta de la API
    Log::info($cuenta);
    Log::info($commerceToken);
    Log::info($url);
    Log::info($tokenAuthorization);
    Log::info($headers);
    Log::info(json_encode($postData));

    Log::info($result);

    Log::info($result['codigo']);

    if ($result['codigo'] == '202') {

        Log::info($result['codigo']);

        $uuid = $result['uuid'];
        $url = 'https://r4conecta.mibanco.com.ve/ConsultarOperaciones';

        $tokenAuthorization = hash_hmac('sha256', $uuid, $commerceToken);

        $headers = [
            'Content-Type: application/json',
            'Authorization: '.$tokenAuthorization,
            'Commerce: '.$commerceToken,
        ];

        $id = [
            'id' => $uuid,
        ];

        $curl = curl_init($url);

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($id),
            CURLOPT_SSL_VERIFYPEER => true, // Verificar el certificado del servidor
            CURLOPT_SSL_VERIFYHOST => 2,    // Verificar el hostname del certificado
        ]);

        $responseOperacion = curl_exec($curl);

        if (curl_errno($curl)) {
            throw new \Exception('Error en cURL: '.curl_error($curl));
        }

        $resultOperacion = json_decode($responseOperacion, true);

        if ($result === null) {
            throw new \Exception('Respuesta de la API inválida');
        }

        curl_close($curl);

        Log::info($resultOperacion);
    }
});

Route::get('/r4/mercantil', function () {

    $cuenta = '01050049451049444078';
    $commerceToken = '0952d954b485debb4df0f2e9e70f03382d2c849e01bc9aab29ab61c9ff3f70b3';
    $url = 'https://r4conecta.mibanco.com.ve/TransferenciaOnline/DomiciliacionCNTA';
    $tokenAuthorization = hash_hmac('sha256', $cuenta, $commerceToken);

    $headers = [
        'Content-Type: application/json',
        'Authorization: '.$tokenAuthorization,
        'Commerce: '.$commerceToken,
    ];

    $postData = [
        'docId' => 'V25798531',
        'nombre' => 'Humberto Sanchez',
        'cuenta' => '01050049451049444078',
        'monto' => '100.00',
        'concepto' => 'Pago',
    ];

    $curl = curl_init($url);

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($postData),
        CURLOPT_SSL_VERIFYPEER => true, // Verificar el certificado del servidor
        CURLOPT_SSL_VERIFYHOST => 2,    // Verificar el hostname del certificado
    ]);

    $response = curl_exec($curl);

    if (curl_errno($curl)) {
        throw new \Exception('Error en cURL: '.curl_error($curl));
    }

    // Convierto el JSON to Array
    $result = json_decode($response, true);

    if ($result === null) {
        throw new \Exception('Respuesta de la API inválida');
    }

    curl_close($curl);

    // escribo el response en la tabla de log
    // LogTransactionalR4Controller::response($result['code'], $result['message'], isset($result['uuid']) ? $result['uuid'] : null);

    // Logging de la respuesta de la API
    Log::info($cuenta);
    Log::info($commerceToken);
    Log::info($url);
    Log::info($tokenAuthorization);
    Log::info($headers);
    Log::info(json_encode($postData));

    Log::info($result);

    Log::info($result['codigo']);

    if ($result['codigo'] == '202') {

        Log::info($result['codigo']);

        $uuid = $result['uuid'];
        $url = 'https://r4conecta.mibanco.com.ve/ConsultarOperaciones';

        $tokenAuthorization = hash_hmac('sha256', $uuid, $commerceToken);

        $headers = [
            'Content-Type: application/json',
            'Authorization: '.$tokenAuthorization,
            'Commerce: '.$commerceToken,
        ];

        $id = [
            'id' => $uuid,
        ];

        $curl = curl_init($url);

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($id),
            CURLOPT_SSL_VERIFYPEER => true, // Verificar el certificado del servidor
            CURLOPT_SSL_VERIFYHOST => 2,    // Verificar el hostname del certificado
        ]);

        $responseOperacion = curl_exec($curl);

        if (curl_errno($curl)) {
            throw new \Exception('Error en cURL: '.curl_error($curl));
        }

        $resultOperacion = json_decode($responseOperacion, true);

        if ($result === null) {
            throw new \Exception('Respuesta de la API inválida');
        }

        curl_close($curl);

        Log::info($resultOperacion);
    }
});

Route::get('/r4/bbva', function () {

    $cuenta = '01080989410100051948';
    $commerceToken = '0952d954b485debb4df0f2e9e70f03382d2c849e01bc9aab29ab61c9ff3f70b3';
    $url = 'https://r4conecta.mibanco.com.ve/TransferenciaOnline/DomiciliacionCNTA';
    $tokenAuthorization = hash_hmac('sha256', $cuenta, $commerceToken);

    $headers = [
        'Content-Type: application/json',
        'Authorization: '.$tokenAuthorization,
        'Commerce: '.$commerceToken,
    ];

    $postData = [
        'docId' => 'V15872584',
        'nombre' => 'Humberto Sanchez',
        'cuenta' => '01080989410100051948',
        'monto' => '100.00',
        'concepto' => 'Pago',
    ];

    $curl = curl_init($url);

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($postData),
        CURLOPT_SSL_VERIFYPEER => true, // Verificar el certificado del servidor
        CURLOPT_SSL_VERIFYHOST => 2,    // Verificar el hostname del certificado
    ]);

    $response = curl_exec($curl);

    if (curl_errno($curl)) {
        throw new \Exception('Error en cURL: '.curl_error($curl));
    }

    // Convierto el JSON to Array
    $result = json_decode($response, true);

    if ($result === null) {
        throw new \Exception('Respuesta de la API inválida');
    }

    curl_close($curl);

    // escribo el response en la tabla de log
    // LogTransactionalR4Controller::response($result['code'], $result['message'], isset($result['uuid']) ? $result['uuid'] : null);

    // Logging de la respuesta de la API
    Log::info($cuenta);
    Log::info($commerceToken);
    Log::info($url);
    Log::info($tokenAuthorization);
    Log::info($headers);
    Log::info(json_encode($postData));

    Log::info($result);

    Log::info($result['codigo']);

    if ($result['codigo'] == '202') {

        Log::info($result['codigo']);

        $uuid = $result['uuid'];
        $url = 'https://r4conecta.mibanco.com.ve/ConsultarOperaciones';

        $tokenAuthorization = hash_hmac('sha256', $uuid, $commerceToken);

        $headers = [
            'Content-Type: application/json',
            'Authorization: '.$tokenAuthorization,
            'Commerce: '.$commerceToken,
        ];

        $id = [
            'id' => $uuid,
        ];

        $curl = curl_init($url);

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($id),
            CURLOPT_SSL_VERIFYPEER => true, // Verificar el certificado del servidor
            CURLOPT_SSL_VERIFYHOST => 2,    // Verificar el hostname del certificado
        ]);

        $responseOperacion = curl_exec($curl);

        if (curl_errno($curl)) {
            throw new \Exception('Error en cURL: '.curl_error($curl));
        }

        $resultOperacion = json_decode($responseOperacion, true);

        if ($result === null) {
            throw new \Exception('Respuesta de la API inválida');
        }

        curl_close($curl);

        Log::info($resultOperacion);
    }
});

Route::get('/tel/r4', function () {

    $telefono = '04127018390';
    $commerceToken = '0952d954b485debb4df0f2e9e70f03382d2c849e01bc9aab29ab61c9ff3f70b3';
    $url = 'https://r4conecta.mibanco.com.ve/TransferenciaOnline/DomiciliacionCNTA';
    $tokenAuthorization = hash_hmac('sha256', $telefono, $commerceToken);

    $headers = [
        'Content-Type: application/json',
        'Authorization: '.$tokenAuthorization,
        'Commerce: '.$commerceToken,
    ];

    $postData = [
        'docId' => 'V16007868',
        'telefono' => '04127018390',
        'nombre' => 'Gustavo Camacho',
        'banco' => '0108',
        'monto' => '1.20',
        'concepto' => 'Pago',
    ];

    $curl = curl_init($url);

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($postData),
        CURLOPT_SSL_VERIFYPEER => true, // Verificar el certificado del servidor
        CURLOPT_SSL_VERIFYHOST => 2,    // Verificar el hostname del certificado
    ]);

    $response = curl_exec($curl);

    if (curl_errno($curl)) {
        throw new \Exception('Error en cURL: '.curl_error($curl));
    }

    $result = json_decode($response, true);

    if ($result === null) {
        throw new \Exception('Respuesta de la API inválida');
    }

    curl_close($curl);

    Log::info($result);

    if ($result['codigo'] == '202') {

        Log::info($result['codigo']);

        $uuid = $result['uuid'];
        $url = 'https://r4conecta.mibanco.com.ve/ConsultarOperaciones';

        $tokenAuthorization = hash_hmac('sha256', $uuid, $commerceToken);

        $headers = [
            'Content-Type: application/json',
            'Authorization: '.$tokenAuthorization,
            'Commerce: '.$commerceToken,
        ];

        $id = [
            'id' => $uuid,
        ];

        $curl = curl_init($url);

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($id),
            CURLOPT_SSL_VERIFYPEER => true, // Verificar el certificado del servidor
            CURLOPT_SSL_VERIFYHOST => 2,    // Verificar el hostname del certificado
        ]);

        $responseOperacion = curl_exec($curl);

        if (curl_errno($curl)) {
            throw new \Exception('Error en cURL: '.curl_error($curl));
        }

        $resultOperacion = json_decode($responseOperacion, true);

        if ($result === null) {
            throw new \Exception('Respuesta de la API inválida');
        }

        curl_close($curl);

        Log::info($resultOperacion);
    }
});

Route::get('/maps', function () {

    // dd(Carbon::parse('10/12/2025')->addMonth(4)->format('d/m/Y'));
    return view('maps-tres');
});

Route::get('/update', function () {

    // DB::connection('mysql2')->beginTransaction();
    // try {

    set_time_limit(120);

    $data = Collection::all();
    for ($i = 0; $i < count($data); $i++) {
        $data[$i]->update([
            'filter_next_payment_date' => Carbon::createFromFormat('d/m/Y', $data[$i]->next_payment_date)->format('Y-m-d'),
        ]);
    }

    // DB::connection('mysql2')->commit();
    // } catch (\Exception $e) {
    //     DB::connection('mysql2')->rollBack();
    //     throw $e;
    // }
});

Route::get('/pr/cumple', function () {

    try {

        set_time_limit(0);

        $rowsNotifications = BirthdayNotification::where('status', 'APROBADA')->get()->toArray();
        // dump($rowsNotifications);

        if (count($rowsNotifications) == 0) {
            return;
        }
        // Fecha actual con el formato para comparar dia y mes
        $now = now()->format('d/m');

        // dump($now);

        // dd($tables);
        for ($i = 0; $i < count($rowsNotifications); $i++) {

            // For para recorrer los canales de envio
            for ($j = 0; $j < count($rowsNotifications[$i]['channels']); $j++) {
                // dump($rowsNotifications[$i]['channels'][$j]);
                // Canal Whatsapp
                if ($rowsNotifications[$i]['channels'][$j] == 'whatsapp') {
                    // dump('whatsapp');

                    // AGENTS, USERS, SUPPLIERS
                    if ($rowsNotifications[$i]['data_type'] == 'agents' || $rowsNotifications[$i]['data_type'] == 'users' || $rowsNotifications[$i]['data_type'] == 'suppliers') {

                        // Selecciono la data que voy a utilizar segun la notificacion
                        $data = DB::table($rowsNotifications[$i]['data_type'])
                            ->select('name', 'email', 'phone', 'birth_date')
                            ->get()
                            ->toArray();

                        // for para recorrer la data, tomar la fecha y enviar la notificacion
                        for ($k = 0; $k < count($data); $k++) {

                            /**
                             * En caso de que la data venga NULL
                             */
                            if ($data[$k]->phone != null && $data[$k]->birth_date != null) {
                                // Tomamos la fecha de nacimiento de la data principal y la convertimos en el formato dd/mm
                                $conversionDate = UtilsController::converterDate($data[$k]->birth_date);

                                // comparamos la fecha de nacimiento con la fecha actual
                                if ($conversionDate == $now) {
                                    // Ejecuto el envio de la notificacion
                                    NotificationController::notificationBirthday($data[$k]->name, $data[$k]->phone, $rowsNotifications[$i]['content'], $rowsNotifications[$i]['file'], $rowsNotifications[$i]['type']);
                                }
                            } else {
                                continue;
                            }
                        }
                    }

                    // AFFILIATIONS
                    if ($rowsNotifications[$i]['data_type'] == 'affiliations') {
                        $data = DB::table($rowsNotifications[$i]['data_type'])
                            ->select('full_name_ti', 'email_ti', 'phone_ti', 'birth_date_ti')
                            ->where('birth_date_ti', $now)
                            ->get()
                            ->toArray();

                        // for para recorrer la data, tomar la fecha y enviar la notificacion
                        for ($k = 0; $k < count($data); $k++) {

                            /**
                             * En caso de que la data venga NULL
                             */
                            if ($data[$k]->phone_ti != null && $data[$k]->birth_date_ti != null) {
                                // Tomamos la fecha de nacimiento de la data principal y la convertimos en el formato dd/mm
                                $conversionDate = UtilsController::converterDate($data[$k]->birth_date_ti);

                                // comparamos la fecha de nacimiento con la fecha actual
                                if ($conversionDate == $now) {
                                    // Ejecuto el envio de la notificacion
                                    NotificationController::notificationBirthday($data[$k]->full_name_ti, $data[$k]->phone_ti, $rowsNotifications[$i]['content'], $rowsNotifications[$i]['file'], $rowsNotifications[$i]['type']);
                                }
                            } else {
                                continue;
                            }
                        }
                    }
                }

                // Canal Email
                // sendEmailBirthday($email, $name, $content, $file)
                if ($rowsNotifications[$i]['channels'][$j] == 'email') {
                    // dump('email');

                    // AGENTS, USERS, SUPPLIERS
                    if ($rowsNotifications[$i]['data_type'] == 'agents' || $rowsNotifications[$i]['data_type'] == 'users' || $rowsNotifications[$i]['data_type'] == 'suppliers') {
                        // dd($rowsNotifications[$i]['data_type']);
                        // Selecciono la data que voy a utilizar segun la notificacion
                        $data = DB::table($rowsNotifications[$i]['data_type'])
                            ->select('name', 'email', 'phone', 'birth_date')
                            ->get()
                            ->toArray();

                        // for para recorrer la data, tomar la fecha y enviar la notificacion
                        for ($k = 0; $k < count($data); $k++) {

                            /**
                             * En caso de que la data venga NULL
                             */
                            if ($data[$k]->email != null) {

                                // Ejecuto el envio de la notificacion
                                self::sendEmailBirthday($data[$k]->email, $data[$k]->name, $rowsNotifications[$i]['content'], $rowsNotifications[$i]['file']);
                            } else {
                                continue;
                            }
                        }
                    }

                    // AFFILIATIONS
                    if ($rowsNotifications[$i]['data_type'] == 'affiliations') {
                        // dump($rowsNotifications[$i]['data_type'], $rowsNotifications[$i]['channels']);
                        $data = DB::table($rowsNotifications[$i]['data_type'])
                            ->select('full_name_ti', 'email_ti', 'phone_ti', 'birth_date_ti')
                            ->get()
                            ->toArray();
                        // dump($data);

                        // for para recorrer la data, tomar la fecha y enviar la notificacion
                        for ($k = 0; $k < count($data); $k++) {

                            // Validamos si esta cumpliendo años
                            $isBirthdayToday = UtilsController::isBirthdayToday($data[$k]->birth_date_ti);
                            dump($isBirthdayToday);
                            if ($isBirthdayToday) {
                                // dd('cumple');
                                /**
                                 * En caso de que la data venga NULL
                                 */
                                if ($data[$k]->email_ti != null) {

                                    // Ejecuto el envio de la notificacion
                                    self::sendEmailBirthday($data[$k]->email_ti, $data[$k]->full_name_ti, $rowsNotifications[$i]['content'], $rowsNotifications[$i]['file']);
                                } else {
                                    continue;
                                }
                            } else {
                                continue;
                            }
                        }
                    }
                }

                // End...
            }

            // End...
        }

        return true;
    } catch (\Throwable $th) {
        Log::error($th->getMessage().' Linea: '.$th->getLine().' Archivo: '.$th->getFile());
    }
});

Route::get('/formulario-externo', function () {
    return view('formulario-externo');
})->name('formulario-externo');

/*
|--------------------------------------------------------------------------
| API Routes - Ubicación y Geografía
|--------------------------------------------------------------------------
|
| Estas rutas han sido optimizadas para permitir el almacenamiento en caché
| y mejorar la legibilidad del sistema de rutas de Laravel.
|
*/

Route::prefix('api')->name('api.')->group(function () {

    // Listado global de países
    Route::get('/countries', [FormularioExternoController::class, 'countries'])
        ->name('countries.index');

    // Listado de estados filtrados por país
    Route::get('/countries/{countryId}/states', [FormularioExternoController::class, 'statesByCountry'])
        ->name('countries.states');

    // Listado de ciudades filtradas por estado
    Route::get('/states/{stateId}/cities', [FormularioExternoController::class, 'citiesByState'])
        ->name('states.cities');

    /**
     * Ruta para cargar la informacion en la tabla
     *
     * @version 1.0.0
     *
     * @author Gustavo Camacho
     *
     * @return void
     */
    Route::post('/info/store', [BusinessAppointmentsController::class, 'store'])
        ->name('info.store');

    /*
    |--------------------------------------------------------------------------
    | API — Chat público guiado (guía-chat)
    |--------------------------------------------------------------------------
    |
    | Endpoints JSON para integrar el agente conversacional desde clientes
    | externos (app móvil, widget, etc.). La página /chat/publico usa Livewire
    | y no depende de estas rutas; comparten la misma lógica vía AgentOrchestrator.
    |
    */

    // POST /api/public-chat/session
    // Inicia una sesión nueva de chat público. No requiere body.
    // Respuesta: session_token, state, intent, handoff_requested.
    Route::post('/public-chat/session', [PublicChatController::class, 'session'])
        ->name('public-chat.session');

    // POST /api/public-chat/message
    // Envía un mensaje del usuario y obtiene la respuesta del agente.
    // Body: message (requerido), session_token (opcional), action_key (opcional, ej. registro_agente).
    // Respuesta: reply, state, intent, handoff_requested, tool_runs, external_redirect_url.
    Route::post('/public-chat/message', [PublicChatController::class, 'message'])
        ->name('public-chat.message');

    // GET /api/public-chat/history?session_token=...
    // Devuelve el historial de mensajes y el estado actual de una sesión existente.
    // Query: session_token (requerido).
    Route::get('/public-chat/history', [PublicChatController::class, 'history'])
        ->name('public-chat.history');

    /*
    |--------------------------------------------------------------------------
    | API — Acciones internas del chat (persistencia)
    |--------------------------------------------------------------------------
    |
    | Invocadas por el orquestador del agente al completar un flujo guiado.
    | Validan el payload con Form Request y delegan en los servicios de registro.
    |
    */

    // POST /api/internal/chat/agent-registration
    // Registra un agente o subagente capturado en el flujo del chat guiado.
    // Body validado por RegisterChatAgentRequest (datos personales, contacto, owner_code, etc.).
    Route::post('/internal/chat/agent-registration', [\App\Http\Controllers\Internal\ChatAgentRegistrationController::class, 'store'])
        ->name('internal.chat.agent-registration');

    // POST /api/internal/chat/agency-master-registration
    // Registra una agencia master desde el flujo del chat guiado.
    // Body validado por RegisterChatAgencyMasterRequest.
    Route::post('/internal/chat/agency-master-registration', [\App\Http\Controllers\Internal\ChatAgencyMasterRegistrationController::class, 'store'])
        ->name('internal.chat.agency-master-registration');

    // POST /api/internal/chat/agency-general-registration
    // Registra una agencia general desde el flujo del chat guiado.
    // Body validado por RegisterChatAgencyGeneralRequest.
    Route::post('/internal/chat/agency-general-registration', [\App\Http\Controllers\Internal\ChatAgencyGeneralRegistrationController::class, 'store'])
        ->name('internal.chat.agency-general-registration');

    // POST /api/internal/chat/individual-quote
    // Crea una cotización de plan individual recopilada en el chat guiado.
    // Body validado por RegisterChatIndividualQuoteRequest.
    Route::post('/internal/chat/individual-quote', [\App\Http\Controllers\Internal\ChatIndividualQuoteController::class, 'store'])
        ->name('internal.chat.individual-quote');
});

/**
 * Ruta para el link de pago
 *
 * @version 1.0.0
 *
 * @author Gustavo Camacho
 *
 * @return void
 */
Route::get('/ldi', function () {
    return view('link-debito-inmediato');
});

Route::get('/tasa-bcv', function () {
    $tasaBcv = ApiBcvController::getTasaBcv();
    $statusApiBcv = ApiBcvController::statusApiBcv();

    return response()->json([
        'tasaBcv' => $tasaBcv,
        'statusApiBcv' => $statusApiBcv,
    ]);
})->name('tasa-bcv');

/**
 * OPTIMIZACIÓN DE SEGURIDAD PARA LINK DE PAGO
 * * 1. Middleware 'signed': Garantiza que la URL no haya sido manipulada.
 * 2. Middleware 'throttle': Evita ataques de denegación de servicio o fuerza bruta.
 * 3. Parámetros validados: Se espera un UUID para identificar la transacción.
 */
Route::get('/ldi/{transaction_id}', [UtilsController::class, 'show'])
    ->name('ldi')
    ->middleware([
        'signed',           // Verifica que la firma de la URL sea válida
        'throttle:10,1',    // Máximo 10 intentos por minuto por IP
    ]);

/**
 * Rutas para pruebas de documentos PDF
 * - Carta de bienvenida de la agencia
 * - Carta de bienvenida del ejecutivo
 * - Carta de bienvenida del agente
 *
 * @version 1.0.0
 *
 * @author Gustavo Camacho
 *
 * @return void
 */
Route::get('/cierre-mes', CierreMesController::class);

Route::redirect('/animacion-cumpleanos/index.html', '/feliz-cumpleanos');

Route::get('/feliz-cumpleanos', fn () => abort(404))->name('birthday.animation.legacy');

Route::get('/feliz-cumpleanos/{token}', BirthdayAnimationAccessController::class)
    ->where('token', '[A-Za-z0-9]{32,64}')
    ->name('birthday.animation.access');

Route::get('/cupon-cumpleanos/{token}', [BirthdayCouponRedemptionController::class, 'show'])
    ->middleware('birthday.coupon.auth')
    ->where('token', '[A-Za-z0-9]{32,64}')
    ->name('birthday.coupon.show');

Route::post('/cupon-cumpleanos/{token}/usar', [BirthdayCouponRedemptionController::class, 'redeem'])
    ->middleware('birthday.coupon.auth')
    ->where('token', '[A-Za-z0-9]{32,64}')
    ->name('birthday.coupon.redeem');

Route::get('/dpto-tecnologia-sistemas', [PresentationHubController::class, 'index']);
Route::post('/dpto-tecnologia-sistemas/auth', [PresentationHubController::class, 'authenticate']);
Route::post('/dpto-tecnologia-sistemas/heartbeat', [PresentationHubController::class, 'heartbeat']);
Route::get('/dpto-tecnologia-sistemas/logout', [PresentationHubController::class, 'logout']);

Route::get('/scrum-desarrollo-apps', ScrumPresentationController::class)
    ->middleware(EnsurePresentationHubAccess::class);
Route::get('/avances-tecnologicos', TechnologyAdvancesPresentationController::class)
    ->middleware(EnsurePresentationHubAccess::class);
Route::get('/agencias-tdev', AgenciasTdevPresentationController::class)
    ->middleware(EnsurePresentationHubAccess::class);

Route::get('/carta-bienvenida-agencia', function () {
    // Doc en PDF
    $pdf = Pdf::loadView('documents.carta-bienvenida-agencia');

    return $pdf->download('carta-bienvenida-agencia.pdf');
})->name('carta-bienvenida-agencia');

Route::get('/carta-bienvenida-ejecutivo', function () {
    // Doc en PDF
    $pdf = Pdf::loadView('documents.carta-bienvenida-ejecutivo');

    return $pdf->download('carta-bienvenida-ejecutivo.pdf');
})->name('carta-bienvenida-ejecutivo');

Route::get('/carta-bienvenida-agente', function () {
    // Doc en PDF
    $pdf = Pdf::loadView('documents.carta-bienvenida-agente');

    return $pdf->download('carta-bienvenida-agente.pdf');
})->name('carta-bienvenida-agente');

/*
|--------------------------------------------------------------------------
| Propuesta Económica — microservicio de cotización
|--------------------------------------------------------------------------
|
| El navegador nunca llama al microservicio: la clave vive en el backend.
| `cotizar` devuelve el cálculo y la URL del PDF; `pdf` lo sirve inline solo a
| quien puede verlo. Con TUDR_QUOTE_ENABLED=false responden 503 y el portal
| sigue generando la propuesta como siempre.
|
*/

Route::middleware(['auth', 'throttle:30,1'])->group(function () {
    // POST /api/propuestas/cotizar
    // Body validado por QuoteProposalRequest (titular, afiliados[nombre, edad], planes, cobertura).
    Route::post('/api/propuestas/cotizar', [\App\Http\Controllers\QuoteProposalController::class, 'cotizar'])
        ->name('propuestas.cotizar');

    // GET /propuestas/{control}/pdf
    Route::get('/propuestas/{control}/pdf', [\App\Http\Controllers\QuoteProposalController::class, 'pdf'])
        ->name('propuestas.pdf');
});

/*
|--------------------------------------------------------------------------
| Monitor en vivo: latido del navegador
|--------------------------------------------------------------------------
|
| Cada pestaña abierta (paneles internos y PWA) late cada 15 s con su
| latencia y estado. Responde 204 y escribe solo en Redis (o en la caché en
| desarrollo). Lo lee Negocios → Monitor en vivo.
|
*/

Route::post('/lp/s', \App\Http\Controllers\LivePresencePingController::class)
    ->middleware(['auth', 'throttle:120,1'])
    ->name('live-presence.ping');

/*
| Bitácora del panel de Telemedicina: fallos que solo ve el navegador del médico
| (petición caída, sesión vencida, error de JavaScript). Dirección neutra para
| que los bloqueadores de publicidad no la filtren. Responde 204.
*/
Route::post('/tm/b', \App\Http\Controllers\TelemedicinePanelClientEventController::class)
    ->middleware(['auth', 'throttle:30,1'])
    ->name('telemedicine.panel-log.client');

/**
 * Dirección anterior: los bloqueadores de publicidad filtran URLs con «ping» o
 * «presence», por eso el latido ahora va a /lp/s. Se conserva para pestañas
 * abiertas con el script viejo; se puede retirar tras unos días.
 */
Route::post('/live-presence/ping', \App\Http\Controllers\LivePresencePingController::class)
    ->middleware(['auth', 'throttle:120,1'])
    ->name('live-presence.ping-legacy');

/*
| Pantalla grande del monitor en vivo: solo lectura, protegida por token
| (LIVE_MONITOR_TV_TOKEN). Sin token configurado responde 404.
*/
Route::get('/monitor/tv/{token}', \App\Livewire\LiveMonitorTv::class)
    ->where('token', '[A-Za-z0-9]{32,128}')
    ->middleware('throttle:30,1')
    ->name('live-monitor.tv');

/*
| «Reportar a Sistemas» desde la página de error: abre un ticket de incidente
| para los desarrolladores. El contexto del error viaja cifrado desde la página.
*/
Route::post('/soporte/incidencias', \App\Http\Controllers\ErrorReportController::class)
    ->middleware(['auth', 'throttle:5,1'])
    ->name('error-report.store');

/** Ficha clínica: descarga del PDF (enlace firmado, solo para quien lo generó). */
Route::get('ficha-clinica/pdf/{file}', App\Http\Controllers\ClinicalRecordPdfController::class)
    ->middleware(['web', 'auth', 'signed'])
    ->where('file', '[0-9a-z\-]+\.pdf')
    ->name('clinical-record.pdf');

/** Atención WhatsApp: archivo que envió el cliente. Solo quien atiende la bandeja del área del caso. */
Route::get('crm/archivos/{attachment}', App\Http\Controllers\CrmHandoffAttachmentController::class)
    ->middleware(['auth', 'throttle:120,1'])
    ->whereNumber('attachment')
    ->name('crm.attachments.show');

/** Atención WhatsApp: archivo que el analista le envió al cliente. Misma regla de acceso que los del cliente. */
Route::get('crm/enviados/{message}', App\Http\Controllers\CrmSentFileController::class)
    ->middleware(['auth', 'throttle:120,1'])
    ->whereNumber('message')
    ->name('crm.sent-files.show');
