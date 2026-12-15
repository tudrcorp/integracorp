<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Filament\Operations\Resources\TelemedicinePatients\Actions\RegisterTpaRetailServicesAction;
use App\Models\ObservationCase;
use App\Models\OperationCoordinationService;
use App\Models\OperationServiceOrder;
use App\Models\Supplier;
use App\Models\TelemedicineCase;
use App\Models\TelemedicineInventoryShortage;
use App\Models\TelemedicineListLaboratory;
use App\Models\TelemedicineListSpecialist;
use App\Models\TelemedicineListStudy;
use App\Models\TelemedicinePatient;
use App\Models\TelemedicinePatientLab;
use App\Models\TelemedicinePatientMedications;
use App\Models\TelemedicinePatientSpecialty;
use App\Models\TelemedicinePatientStudy;
use App\Models\User;
use App\Support\BcvOfficialRate;
use App\Support\Filament\Operations\OperationsSupplierScope;
use App\Support\Telemedicine\TelemedicineCaseFactory;
use App\Support\Telemedicine\TelemedicineCaseIdentity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registro de servicios TPA/RETAIL desde la ficha del paciente en Operaciones.
 *
 * Cada servicio (principal o categoría de ítems) es una coordinación con su
 * proveedor asignado: natural, jurídico o aliado corporativo. El proveedor
 * queda **asignado**, no gestionado: la coordinación nace PENDIENTE y sigue el
 * camino normal de Coordinación de Servicios, con el proveedor ya propuesto.
 *
 * Si el retail incluye TELEMEDICINA o AMD y su proveedor es un equipo médico
 * (TDG o un proveedor de gestión con médicos), el caso se asigna a ese equipo y
 * lo atiende el médico de guardia desde el panel de Telemedicina. Si no, el caso
 * queda en estatus RETAIL, solo para Operaciones.
 *
 * Retail no consume cupo clínico: nada pasa por {@see \App\Support\ClinicalEntitlements\ClinicalUsageLedger}.
 *
 * Retail se cobra siempre: todos sus ítems nacen NO CUBIERTO y se gestionan con cotización y luego
 * orden de servicio, nunca con orden directa ({@see self::isRetailCoordination()}).
 *
 * Todo ocurre en una transacción: si un paso falla no queda nada a medias.
 */
final class RetailServiceRegistration
{
    public const SERVICIE = 'TPA/RETAIL';

    public const CASE_STATUS = 'RETAIL';

    public const TEAM_CASE_STATUS = 'ASIGNADO';

    public const CASE_REASON = 'SERVICIOS TPA/RETAIL';

    public const COVERED = 'CUBIERTO';

    public const NOT_COVERED = 'NO CUBIERTO';

    /** Órdenes que ya no se gestionan: no piden revisión aunque les falte cotización. */
    public const CLOSED_ORDER_STATUSES = ['CANCELADA', 'CANCELADO', 'CADUCADA', 'ANULADA', 'ANULADO'];

    /** Los medicamentos salen del Inventario TDG (Farmadoc). */
    public const MEDICATIONS_FROM_TDG = 'tdg';

    /** Los surte otro proveedor: no se vinculan al Inventario TDG ni dejan fallas de inventario. */
    public const MEDICATIONS_FROM_PROVIDER = 'provider';

    public const MAX_ITEMS_PER_CATEGORY = 50;

    /** Prefijo de la clave del ítem de gestión de cada categoría (`lab:12`…). */
    private const ITEM_KEY_PREFIX = ['labs' => 'lab', 'studies' => 'study', 'specialists' => 'specialty', 'medications' => 'medication'];

    /**
     * Categorías con ítems. `specific_service` es el tipo de servicio de la coordinación.
     *
     * @return array<string, array{label: string, specific_service: string, model: class-string, column: string, catalog: class-string|null}>
     */
    public static function categories(): array
    {
        return [
            'labs' => [
                'label' => 'Laboratorios',
                'specific_service' => 'LABORATORIOS',
                'model' => TelemedicinePatientLab::class,
                'column' => 'laboratory',
                'catalog' => TelemedicineListLaboratory::class,
            ],
            'studies' => [
                'label' => 'Estudios',
                'specific_service' => 'IMAGENOLOGIA',
                'model' => TelemedicinePatientStudy::class,
                'column' => 'study',
                'catalog' => TelemedicineListStudy::class,
            ],
            'specialists' => [
                'label' => 'Consultas con especialista',
                'specific_service' => 'ESPECIALISTA',
                'model' => TelemedicinePatientSpecialty::class,
                'column' => 'specialty',
                'catalog' => TelemedicineListSpecialist::class,
            ],
            'medications' => [
                'label' => 'Medicamentos',
                'specific_service' => 'MEDICAMENTOS',
                'model' => TelemedicinePatientMedications::class,
                'column' => 'medicine',
                'catalog' => null,
            ],
        ];
    }

    /**
     * Servicios principales (sin catálogo de ítems).
     *
     * @return list<string>
     */
    public static function mainServices(): array
    {
        return RegisterTpaRetailServicesAction::standaloneSpecificServices();
    }

    /**
     * Clave estable del campo de proveedor de un servicio principal
     * (los nombres llevan espacios y paréntesis).
     */
    public static function serviceFieldKey(string $service): string
    {
        return Str::slug($service, '_');
    }

    /**
     * @param  class-string  $catalog
     * @return array<string, string>
     */
    public static function catalogOptions(string $catalog): array
    {
        return $catalog::query()
            ->orderBy('name')
            ->pluck('name')
            ->map(fn (mixed $name): string => trim((string) $name))
            ->filter()
            ->unique()
            ->mapWithKeys(fn (string $name): array => [$name => $name])
            ->all();
    }

    /**
     * Coordinación nacida del registro TPA/RETAIL. Sus ítems se gestionan siempre como NO CUBIERTO
     * (cotización → orden), aunque el plan del paciente cubra algo parecido: el retail lo paga el
     * cliente aparte. No incluye el Registro directo de servicios médicos, que tiene su propia cobertura.
     *
     * @param  OperationCoordinationService|array<string, mixed>|null  $coordination
     */
    public static function isRetailCoordination(OperationCoordinationService|array|null $coordination): bool
    {
        $service = is_array($coordination) ? ($coordination['servicie'] ?? null) : $coordination?->servicie;

        return mb_strtoupper(trim((string) $service)) === self::SERVICIE;
    }

    /**
     * Orden RETAIL vigente sin cotización de origen: se creó por el camino directo (antes de exigir
     * cotización) y el servicio quedó sin cobrar. Operaciones debe revisarla: si corresponde, anularla
     * por error y rehacerla con cotización. Usa las relaciones ya cargadas (sin consultas extra en tablas).
     */
    public static function isRetailOrderWithoutQuote(OperationServiceOrder $order): bool
    {
        return self::isRetailCoordination($order->operationCoordinationService)
            && $order->approvedOperationQuote === null
            && ! in_array(mb_strtoupper(trim((string) $order->status)), self::CLOSED_ORDER_STATUSES, true);
    }

    /**
     * Mismo criterio que {@see isRetailOrderWithoutQuote()} como filtro de consulta.
     *
     * @param  Builder<OperationServiceOrder>  $query
     * @return Builder<OperationServiceOrder>
     */
    public static function scopeRetailOrdersWithoutQuote(Builder $query): Builder
    {
        return $query
            ->whereHas('operationCoordinationService', fn (Builder $coordination): Builder => $coordination->where('servicie', self::SERVICIE))
            ->whereDoesntHave('approvedOperationQuote')
            ->whereNotIn('status', self::CLOSED_ORDER_STATUSES);
    }

    /**
     * Valida y limpia lo que llega del formulario. Los mensajes van tal cual al analista.
     *
     * @param  array<string, mixed>  $data
     * @return array{services: list<array{name: string, field: string, provider: array<string, mixed>, pricing: array{unit_cost: float, percentage: float}|null}>, categories: array<string, array{rows: list<array<string, mixed>>, provider: array<string, mixed>}>, team: array{key: string, supplier_id: int|null, managed_by: string, label: string}|null, reason: string|null, quote: array{invoice: array{snapshot: array<string, string|null>, missing: list<string>}|null, bcv_rate: float|null, skip_reason: string|null}|null}
     *
     * @throws RetailServiceRegistrationException
     */
    public static function normalize(array $data, ?TelemedicinePatient $patient = null): array
    {
        $services = [];
        $selectedServices = collect(is_array($data['services'] ?? null) ? $data['services'] : [])
            ->map(fn (mixed $service): string => trim((string) $service))
            ->filter()
            ->unique()
            ->values();

        foreach ($selectedServices as $service) {
            if (! in_array($service, self::mainServices(), true)) {
                throw RetailServiceRegistrationException::field('services', "El servicio «{$service}» no está permitido.");
            }

            $field = 'service_providers.'.self::serviceFieldKey($service);
            $provider = self::provider(data_get($data, $field), $service, $field, $service);
            $pricesField = 'service_prices.'.self::serviceFieldKey($service);

            $services[] = [
                'name' => $service,
                'field' => $field,
                'provider' => $provider,
                'pricing' => RetailServiceQuote::isQuotableProvider($provider)
                    ? RetailServiceQuote::pricing(data_get($data, $pricesField.'.unit_cost'), data_get($data, $pricesField.'.profit_percentage'), $pricesField.'.unit_cost', RetailMainServiceCatalog::label($service))
                    : null,
            ];
        }

        $categories = [];

        foreach (self::categories() as $key => $config) {
            $rows = $key === 'medications'
                ? self::medicationRows($data['medications'] ?? [], $data['medications_branch_id'] ?? null, self::medicationsSource($data['medications_source'] ?? null))
                : self::catalogRows($data[$key] ?? [], $key);

            if ($rows === []) {
                continue;
            }

            if (count($rows) > self::MAX_ITEMS_PER_CATEGORY) {
                throw RetailServiceRegistrationException::field($key, "{$config['label']}: máximo ".self::MAX_ITEMS_PER_CATEGORY.' ítems por registro.');
            }

            $field = $key.'_provider';
            $provider = self::provider($data[$field] ?? null, $config['specific_service'], $field, $config['label']);

            // Con proveedor jurídico se cotiza: cada ítem del catálogo lleva su costo y su utilidad.
            if ($key !== 'medications' && RetailServiceQuote::isQuotableProvider($provider)) {
                $rows = array_map(fn (array $row): array => [
                    ...$row,
                    ...RetailServiceQuote::pricing($row['unit_cost'], $row['percentage'], $key, $config['label'].' «'.$row['name'].'»'),
                ], $rows);
            }

            $categories[$key] = [
                'rows' => $rows,
                'provider' => $provider,
                'source' => $key === 'medications' ? self::medicationsSource($data['medications_source'] ?? null) : null,
            ];
        }

        if ($services === [] && $categories === []) {
            throw RetailServiceRegistrationException::field('services', 'Seleccione al menos un servicio principal, laboratorio, estudio, consulta con especialista o medicamento.');
        }

        $team = null;

        foreach ($services as $service) {
            $serviceTeam = $service['provider']['team'];

            if ($serviceTeam === null) {
                continue;
            }

            if ($team !== null && $team['key'] !== $serviceTeam['key']) {
                throw RetailServiceRegistrationException::field(
                    $service['field'],
                    'Telemedicina y AMD deben quedar con el mismo equipo médico: el caso solo puede estar en la bandeja de un equipo.',
                );
            }

            $team = $serviceTeam;
        }

        $reason = Str::squish((string) ($data['reason'] ?? ''));

        if ($team !== null && mb_strlen($reason) < 5) {
            throw RetailServiceRegistrationException::field('reason', 'Escriba el motivo de la atención: es lo primero que lee el médico de guardia.');
        }

        $quote = self::quoteConfig($services, $categories, $data, $patient);

        return [
            'services' => $services,
            'categories' => $categories,
            'team' => $team,
            'reason' => $reason !== '' ? Str::limit($reason, 2000, '') : null,
            'quote' => $quote,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{case: TelemedicineCase, coordination_ids: list<int>, team: array{key: string, supplier_id: int|null, managed_by: string, label: string}|null, quotes: list<array{id: int, label: string, service: string, total: float, total_ves: float, invoice: bool, payer: string|null, missing: list<string>}>, unquoted: list<array{service: string, reason: string}>, shortages: int}
     *
     * @throws RetailServiceRegistrationException
     */
    public static function register(TelemedicinePatient $patient, array $data, User $actor): array
    {
        $input = self::normalize($data, $patient);

        return DB::transaction(function () use ($patient, $input, $actor): array {
            $patient = OperationsSupplierScope::applyToQuery(TelemedicinePatient::query(), 'supplier_id')
                ->whereKey($patient->getKey())
                ->lockForUpdate()
                ->first();

            if (! $patient instanceof TelemedicinePatient) {
                throw new RetailServiceRegistrationException('El paciente no existe o no está en su alcance.');
            }

            $case = self::createCase($patient, $input, $actor);
            $coordinationIds = [];
            $trace = [];
            $quotes = [];
            $unquoted = [];
            $shortages = 0;

            foreach ($input['services'] as $service) {
                $coordination = self::createCoordination($patient, $case, $service['name'], $service['provider'], $input['reason'], $actor);
                $coordinationIds[] = $coordination->id;

                $item = TelemedicinePatientSpecialty::query()->create([
                    'telemedicine_patient_id' => $patient->id,
                    'telemedicine_case_id' => $case->id,
                    'type' => self::NOT_COVERED,
                    'specialty' => $service['name'],
                    'assigned_by' => (string) $actor->id,
                    'status' => 'PENDIENTE',
                    'operation_coordination_service_id' => $coordination->id,
                ]);

                $trace[] = '- '.$service['name'].' → '.self::providerTraceLabel($service['provider']);

                // La cotización de un servicio principal lleva su nombre como tipo, igual que en «Gestionar servicio».
                $quotes[] = self::createQuote(
                    $coordination,
                    RetailMainServiceCatalog::label($service['name']),
                    $service['name'],
                    $service['provider'],
                    $service['pricing'] !== null ? [['key' => 'specialty:'.$item->getKey(), 'quantity' => 1, ...$service['pricing']]] : [],
                    $input['quote'],
                    $actor,
                    $trace,
                    $unquoted,
                );
            }

            foreach ($input['categories'] as $key => $category) {
                $config = self::categories()[$key];
                $coordination = self::createCoordination($patient, $case, $config['specific_service'], $category['provider'], $input['reason'], $actor);
                $coordinationIds[] = $coordination->id;

                $medications = [];
                $lines = [];

                foreach ($category['rows'] as $row) {
                    if ($key === 'medications') {
                        $medication = self::createMedication($patient, $case, $coordination, $row);
                        $medications[] = ['row' => $row, 'medication' => $medication];
                        $lines[] = ['key' => 'medication:'.$medication->getKey(), 'quantity' => $row['quantity'], 'unit_cost' => $row['unit_cost'], 'percentage' => $row['percentage']];
                    } else {
                        $item = self::createCatalogItem($config, $patient, $case, $coordination, $row, $actor);
                        $lines[] = ['key' => self::ITEM_KEY_PREFIX[$key].':'.$item->getKey(), 'quantity' => 1, 'unit_cost' => $row['unit_cost'], 'percentage' => $row['percentage']];
                    }
                }

                $fromInventory = collect($category['rows'])->pluck('farmadoc.branch_name')->filter()->unique()->first();
                $trace[] = '- '.$config['label'].' ('.collect($category['rows'])->pluck('name')->implode(', ').')'
                    .($fromInventory !== null ? ' [Inventario TDG: '.$fromInventory.']' : '')
                    .($key === 'medications' && ($category['source'] ?? null) === self::MEDICATIONS_FROM_PROVIDER ? ' [Surtidos por otro proveedor: no salen del Inventario TDG]' : '')
                    .' → '.self::providerTraceLabel($category['provider']);

                if ($key === 'medications') {
                    $shortages = RetailMedicationQuote::recordShortages($patient, $case, $coordination, array_values(array_filter(array_map(
                        fn (array $entry): ?array => $entry['row']['shortage'] !== null ? ['medication' => $entry['medication'], ...$entry['row']['shortage']] : null,
                        $medications,
                    ))), $actor);

                    if ($shortages > 0) {
                        $trace[] = '- Fallas de inventario registradas: '.$shortages.'.';
                    }
                }

                $quotes[] = self::createQuote($coordination, $config['label'], $config['specific_service'], $category['provider'], $lines, $input['quote'], $actor, $trace, $unquoted);
            }

            ObservationCase::query()->create([
                'telemedicine_case_id' => $case->id,
                'description' => self::bitacoraText($input, $trace, $actor),
                'created_by' => (string) $actor->id,
            ]);

            return [
                'case' => $case,
                'coordination_ids' => $coordinationIds,
                'team' => $input['team'],
                'quotes' => array_values(array_filter($quotes)),
                'unquoted' => $unquoted,
                'shortages' => $shortages,
            ];
        });
    }

    /**
     * @param  array{team: array{supplier_id: int|null, managed_by: string}|null, reason: string|null}  $input
     */
    private static function createCase(TelemedicinePatient $patient, array $input, User $actor): TelemedicineCase
    {
        $team = $input['team'];
        $reason = self::CASE_REASON.($input['reason'] !== null ? ': '.$input['reason'] : '');

        $assignment = $team === null
            ? ['status' => self::CASE_STATUS, 'managed_by' => $patient->managed_by]
            : [
                'status' => self::TEAM_CASE_STATUS,
                'telemedicine_doctor_id' => null,
                'assigned_to_medical_team' => true,
                'medical_team_supplier_id' => $team['supplier_id'],
                'managed_by' => $team['managed_by'],
                'belongs_to' => null,
            ];

        return TelemedicineCaseFactory::createForPatient($patient, [
            ...$assignment,
            'reason' => Str::limit($reason, 2000, ''),
            'assigned_by' => $actor->name,
            'supplier_id' => OperationsSupplierScope::resolveFromPatient($patient),
        ]);
    }

    /**
     * @param  array{type: string, supplier_id: int|null, doctor_nurse_id: int|null, corporate_ally_id: int|null, name: string, team: array{supplier_id: int|null, managed_by: string, label: string}|null}  $provider
     */
    private static function createCoordination(
        TelemedicinePatient $patient,
        TelemedicineCase $case,
        string $specificService,
        array $provider,
        ?string $reason,
        User $actor,
    ): OperationCoordinationService {
        $identity = TelemedicineCaseIdentity::coordinationIdentity([], $patient);

        return OperationCoordinationService::query()->create([
            'telemedicine_patient_id' => $patient->id,
            'telemedicine_case_id' => $case->id,
            'date_solicitud' => now(),
            'date_service' => now(),
            'business_line_id' => $patient->business_line_id,
            'business_unit_id' => $patient->business_unit_id,
            'reference_number' => (string) $case->code,
            'status' => 'PENDIENTE',
            'patient' => $identity['patient'],
            'ci_patient' => $identity['ci_patient'] ?? '...',
            'birth_date_patient' => $identity['birth_date_patient'],
            'relationship_patient' => $identity['relationship_patient'],
            'age_patient' => $identity['age_patient'],
            'contractor' => $patient->afilliation_id === null ? 'CORPORATIVO' : 'INDIVIDUAL',
            'state_id' => $patient->state_id,
            'city_id' => $patient->city_id,
            'address' => $patient->address,
            'phone_holder' => $patient->phone,
            'symptoms_diagnosis' => $reason ?? 'SERVICIO TPA/RETAIL',
            'servicie' => self::SERVICIE,
            'specific_service' => $specificService,
            'supplier_service' => Str::limit($provider['name'], 250, ''),
            'assigned_provider_type' => $provider['type'],
            'assigned_supplier_id' => $provider['supplier_id'],
            'assigned_doctor_nurse_id' => $provider['doctor_nurse_id'],
            'assigned_corporate_ally_id' => $provider['corporate_ally_id'],
            'type_negotiation' => '...',
            'status_negotiation' => '...',
            'neto' => 0.00,
            'porcen_tdec' => 0,
            'quote_price' => 0.00,
            'negotiation' => '...',
            'porcen_discount' => 0,
            'price_discount' => 0.00,
            'quote_number' => '...',
            'approved_number' => '...',
            'service_order_number' => 0,
            'bill_number' => '...',
            'bill_price' => 0.00,
            'bill_date' => now()->format('d/m/Y'),
            'incidence' => 0,
            'negotiation_description' => '...',
            'qc_description' => '...',
            'created_by' => $actor->name,
            'updated_by' => $actor->name,
            ...self::management($patient, $provider['team'] ?? null, $actor),
        ]);
    }

    /**
     * Quién gestiona la coordinación en Operaciones.
     *
     * Sin equipo médico, la gestión del paciente, como siempre. Con equipo
     * (solo Telemedicina y AMD), la del equipo, igual que una coordinación del
     * flujo médico toma la del médico: así la columna «Gestionado por» coincide
     * con el caso. Si el equipo es de un proveedor, además queda asignada por TDG
     * a ese proveedor ({@see AssignCoordinationServiceToSupplier}) para que sus
     * analistas la vean en su portal aunque el servicio sea no cubierto.
     *
     * @param  array{supplier_id: int|null, managed_by: string, label: string}|null  $team
     * @return array<string, mixed>
     */
    private static function management(TelemedicinePatient $patient, ?array $team, User $actor): array
    {
        if ($team === null) {
            return [
                'observations' => '...',
                'managed_by' => $patient->managed_by,
                'supplier_id' => OperationsSupplierScope::resolveFromPatient($patient),
            ];
        }

        if ($team['supplier_id'] === null) {
            return [
                'observations' => '...',
                'managed_by' => $team['managed_by'],
                'supplier_id' => null,
            ];
        }

        $supplier = Supplier::query()->findOrFail($team['supplier_id']);

        return [
            'observations' => AssignCoordinationServiceToSupplier::buildBitacoraDescription(
                $supplier,
                'Registro TPA/RETAIL: servicio asignado al '.$team['label'].'.',
            ),
            'managed_by' => $team['managed_by'],
            'supplier_id' => $supplier->id,
            'assigned_to_supplier_by_tdg' => true,
            'assigned_to_supplier_by_tdg_at' => now(),
            'assigned_to_supplier_by_tdg_by' => $actor->name,
        ];
    }

    /**
     * @param  array{model: class-string, column: string}  $config
     * @param  array{name: string, coverage: string}  $row
     */
    private static function createCatalogItem(
        array $config,
        TelemedicinePatient $patient,
        TelemedicineCase $case,
        OperationCoordinationService $coordination,
        array $row,
        User $actor,
    ): Model {
        return $config['model']::query()->create([
            'telemedicine_patient_id' => $patient->id,
            'telemedicine_case_id' => $case->id,
            $config['column'] => $row['name'],
            'type' => $row['coverage'],
            'assigned_by' => (string) $actor->id,
            'status' => 'PENDIENTE',
            'operation_coordination_service_id' => $coordination->id,
        ]);
    }

    /**
     * Sin médico particular (lo indica el equipo del caso, o nadie si el retail no
     * lleva telemedicina ni AMD) y sin inventario Diagnomóvil. Registrar no descuenta ni
     * reserva: el producto del Inventario TDG queda guardado para la orden de servicio.
     *
     * @param  array{name: string, quantity: int, duration: int|null, indications: string, farmadoc?: array{branch_id: int, branch_name: string, inventory_id: int, product_id: int|null}|null}  $row
     */
    private static function createMedication(
        TelemedicinePatient $patient,
        TelemedicineCase $case,
        OperationCoordinationService $coordination,
        array $row,
    ): TelemedicinePatientMedications {
        return TelemedicinePatientMedications::query()->create([
            'telemedicine_patient_id' => $patient->id,
            'telemedicine_case_id' => $case->id,
            'telemedicine_doctor_id' => null,
            'medicine' => $row['name'],
            'indications' => $row['indications'],
            'quantity' => $row['quantity'],
            'duration' => $row['duration'],
            'is_covered' => false,
            'operation_inventory_id' => null,
            'status' => 'PENDIENTE',
            'operation_coordination_service_id' => $coordination->id,
            'farmadoc_branch_id' => $row['farmadoc']['branch_id'] ?? null,
            'farmadoc_branch_name' => $row['farmadoc']['branch_name'] ?? null,
            'farmadoc_inventory_id' => $row['farmadoc']['inventory_id'] ?? null,
            'farmadoc_product_id' => $row['farmadoc']['product_id'] ?? null,
        ]);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RetailServiceRegistrationException
     */
    private static function provider(mixed $key, string $specificService, string $field, string $label): array
    {
        if (! filled($key)) {
            throw RetailServiceRegistrationException::field($field, "Seleccione el proveedor de «{$label}».");
        }

        $provider = RetailServiceProviderCatalog::resolve($key, $specificService);

        if ($provider === null) {
            throw RetailServiceRegistrationException::field($field, "El proveedor elegido para «{$label}» ya no está disponible. Elija otro.");
        }

        return $provider;
    }

    /**
     * Cada fila es una tarjeta (`name`, `unit_cost`, `profit_percentage`) o, en registros anteriores,
     * solo el nombre. El precio se valida en {@see normalize()} cuando el proveedor cotiza.
     *
     * @return list<array{name: string, coverage: string, unit_cost: mixed, percentage: mixed}>
     */
    private static function catalogRows(mixed $values, string $category): array
    {
        $config = self::categories()[$category];
        $allowed = self::catalogOptions($config['catalog']);
        $rows = [];

        foreach (is_array($values) ? $values : [] as $value) {
            $row = is_array($value) ? $value : ['name' => $value];
            $name = is_scalar($row['name'] ?? null) ? trim((string) $row['name']) : '';

            if ($name === '') {
                continue;
            }

            if (! array_key_exists($name, $allowed)) {
                throw RetailServiceRegistrationException::field($category, "{$config['label']}: «{$name}» no existe en el catálogo.");
            }

            if (isset($rows[$name])) {
                throw RetailServiceRegistrationException::field($category, "{$config['label']}: «{$name}» está repetido.");
            }

            // Retail lo paga el cliente aparte: nunca hereda la cobertura del plan (siempre cotización → orden).
            $rows[$name] = [
                'name' => $name,
                'coverage' => self::NOT_COVERED,
                'unit_cost' => $row['unit_cost'] ?? null,
                'percentage' => $row['profit_percentage'] ?? null,
            ];
        }

        return array_values($rows);
    }

    /**
     * Datos comunes de las cotizaciones automáticas: tasa BCV del día y, si algún servicio lleva
     * factura, a nombre de quién sale. Null si ningún servicio tiene proveedor jurídico.
     *
     * @param  list<array{provider: array<string, mixed>}>  $services
     * @param  array<string, array{provider: array<string, mixed>}>  $categories
     * @param  array<string, mixed>  $data
     * @return array{invoice: array{snapshot: array<string, string|null>, missing: list<string>}|null, bcv_rate: float|null, skip_reason: string|null}|null
     *
     * @throws RetailServiceRegistrationException
     */
    private static function quoteConfig(array $services, array $categories, array $data, ?TelemedicinePatient $patient): ?array
    {
        $quotable = collect($services)->contains(fn (array $service): bool => RetailServiceQuote::isQuotableProvider($service['provider']));
        $invoiceable = false;

        foreach ($categories as $key => $category) {
            if (RetailServiceQuote::isQuotableProvider($category['provider'])) {
                $quotable = true;
                $invoiceable = $invoiceable || RetailServiceQuote::supportsInvoice(self::categories()[$key]['specific_service']);
            }
        }

        if (! $quotable) {
            return null;
        }

        $bcvRate = BcvOfficialRate::cached();
        $bcvRate = $bcvRate !== null && $bcvRate > 0 ? $bcvRate : null;

        return [
            'invoice' => $invoiceable ? RetailServiceQuote::invoice($patient ?? new TelemedicinePatient, $data) : null,
            'bcv_rate' => $bcvRate,
            'skip_reason' => $bcvRate === null ? 'No se pudo obtener la tasa BCV del día: cree la cotización desde «Gestionar servicio» en unos minutos.' : null,
        ];
    }

    /**
     * Origen de los medicamentos; vacío = Inventario TDG (como antes de existir la opción).
     */
    private static function medicationsSource(mixed $source): string
    {
        if ($source === null || $source === '' || $source === self::MEDICATIONS_FROM_TDG) {
            return self::MEDICATIONS_FROM_TDG;
        }

        if ($source === self::MEDICATIONS_FROM_PROVIDER) {
            return self::MEDICATIONS_FROM_PROVIDER;
        }

        throw RetailServiceRegistrationException::field('medications_source', 'Medicamentos: elija de dónde salen (Inventario TDG u otro proveedor).');
    }

    /**
     * Cada fila trae un producto del Inventario TDG (`fd:…`, verificado contra la sucursal elegida) o
     * un nombre escrito a mano ({@see RetailFarmadocMedications}).
     *
     * Precio: costo unitario en USD (en blanco = el de Farmadoc; obligatorio si no hay referencia) y
     * % de utilidad del analista, como al cotizar. Falla de inventario: lo escrito a mano, lo que está
     * en cero y lo que no alcanza en la sucursal.
     *
     * @return list<array{name: string, quantity: int, duration: int|null, indications: string, farmadoc: array{branch_id: int, branch_name: string, inventory_id: int, product_id: int|null}|null, unit_cost: float|null, percentage: float|null, shortage: array{reason: string, existence: int|null, branch_name: string|null}|null}>
     */
    private static function medicationRows(mixed $rows, mixed $branchId = null, string $source = self::MEDICATIONS_FROM_TDG): array
    {
        $fromProvider = $source === self::MEDICATIONS_FROM_PROVIDER;

        $clean = [];
        $seen = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $value = data_get($row, 'name');
            $name = Str::squish(is_scalar($value) ? RetailFarmadocMedications::name($value) : '');

            if ($name === '') {
                continue;
            }

            $name = Str::limit(mb_strtoupper($name), 250, '');
            $farmadoc = null;

            if (($pick = RetailFarmadocMedications::pick($value)) !== null && $fromProvider) {
                throw RetailServiceRegistrationException::field('medications', 'Medicamentos: «'.$name.'» es del Inventario TDG. Con «Otro proveedor» escriba el medicamento y elija «➕ Agregar».');
            }

            if ($pick !== null) {
                $branch = RetailFarmadocMedications::branch($branchId);

                if ($branch === null) {
                    throw RetailServiceRegistrationException::field('medications_branch_id', 'Medicamentos: elija la sucursal del Inventario TDG de la que sale «'.$name.'».');
                }

                if (! RetailFarmadocMedications::belongsToBranch($branch['id'], $pick['inventory_id'])) {
                    throw RetailServiceRegistrationException::field('medications', 'Medicamentos: «'.$name.'» no está en el inventario de '.$branch['name'].'. Vuelva a elegirlo.');
                }

                $farmadoc = [
                    'branch_id' => $branch['id'],
                    'branch_name' => Str::limit($branch['name'], 255, ''),
                    'inventory_id' => $pick['inventory_id'],
                    'product_id' => $pick['product_id'],
                ];
            }

            $quantity = filter_var(data_get($row, 'quantity'), FILTER_VALIDATE_INT);
            $durationRaw = data_get($row, 'duration');
            $duration = filled($durationRaw) ? filter_var($durationRaw, FILTER_VALIDATE_INT) : null;
            $indications = trim((string) data_get($row, 'indications'));

            if ($quantity === false || $quantity < 1 || $quantity > QuoteLinePricing::MAX_QUANTITY) {
                throw RetailServiceRegistrationException::field('medications', "Medicamentos: indique una cantidad válida para «{$name}».");
            }

            if ($duration === false || ($duration !== null && ($duration < 1 || $duration > 3650))) {
                throw RetailServiceRegistrationException::field('medications', "Medicamentos: la duración de «{$name}» debe estar entre 1 y 3650 días.");
            }

            if (mb_strlen($indications) < 3) {
                throw RetailServiceRegistrationException::field('medications', "Medicamentos: escriba las indicaciones de «{$name}».");
            }

            if (isset($seen[$name])) {
                throw RetailServiceRegistrationException::field('medications', "Medicamentos: «{$name}» está repetido.");
            }

            $item = $farmadoc !== null ? RetailFarmadocMedications::item($farmadoc['branch_id'], $value) : null;
            $costRaw = data_get($row, 'unit_cost');

            if (filled($costRaw) && (! is_numeric($costRaw) || (float) $costRaw <= 0 || (float) $costRaw > 1000000)) {
                throw RetailServiceRegistrationException::field('medications', "Medicamentos: el costo unitario de «{$name}» debe ser un monto en USD mayor que 0.");
            }

            $unitCost = filled($costRaw) ? round((float) $costRaw, 2) : ($item['price'] ?? null);

            if ($unitCost === null) {
                throw RetailServiceRegistrationException::field('medications', $fromProvider
                    ? "Medicamentos: escriba el costo unitario en USD de «{$name}» que cobra el proveedor."
                    : "Medicamentos: escriba el costo unitario en USD de «{$name}»: Farmadoc no tiene un precio de referencia.");
            }

            $percentageRaw = data_get($row, 'profit_percentage');

            if (! is_numeric($percentageRaw) || (float) $percentageRaw < 0 || (float) $percentageRaw > QuoteLinePricing::MAX_PERCENTAGE) {
                throw RetailServiceRegistrationException::field('medications', "Medicamentos: indique el % de utilidad de «{$name}» (entre 0 y ".QuoteLinePricing::MAX_PERCENTAGE.').');
            }

            $shortage = match (true) {
                $fromProvider => null,
                $farmadoc === null => ['reason' => TelemedicineInventoryShortage::REASON_NOT_IN_INVENTORY, 'existence' => null, 'branch_name' => RetailFarmadocMedications::branch($branchId)['name'] ?? null],
                $item === null => null,
                $item['available'] <= 0 => ['reason' => TelemedicineInventoryShortage::REASON_OUT_OF_STOCK, 'existence' => 0, 'branch_name' => $farmadoc['branch_name']],
                $quantity > $item['available'] => ['reason' => TelemedicineInventoryShortage::REASON_INSUFFICIENT_STOCK, 'existence' => $item['available'], 'branch_name' => $farmadoc['branch_name']],
                default => null,
            };

            $seen[$name] = true;
            $clean[] = [
                'name' => $name,
                'quantity' => $quantity,
                'duration' => $duration,
                'indications' => Str::limit($indications, 2000, ''),
                'farmadoc' => $farmadoc,
                'unit_cost' => $unitCost,
                'percentage' => round((float) $percentageRaw, 2),
                'shortage' => $shortage,
            ];
        }

        return $clean;
    }

    /**
     * Cotización pendiente de una coordinación del registro, si su proveedor es jurídico y hay tasa
     * BCV. Si no se puede, explica por qué en `$unquoted` y en la bitácora.
     *
     * @param  list<array{key: string, quantity: int, unit_cost: float|null, percentage: float|null}>  $lines
     * @param  array<string, mixed>  $provider
     * @param  array{invoice: array{snapshot: array<string, string|null>, missing: list<string>}|null, bcv_rate: float|null, skip_reason: string|null}|null  $config
     * @param  list<string>  $trace
     * @param  list<array{service: string, reason: string}>  $unquoted
     * @return array{id: int, label: string, service: string, total: float, total_ves: float, invoice: bool, payer: string|null, missing: list<string>}|null
     */
    private static function createQuote(
        OperationCoordinationService $coordination,
        string $serviceLabel,
        string $quoteType,
        array $provider,
        array $lines,
        ?array $config,
        User $actor,
        array &$trace,
        array &$unquoted,
    ): ?array {
        if (! RetailServiceQuote::isQuotableProvider($provider)) {
            $unquoted[] = [
                'service' => $serviceLabel,
                'reason' => 'el proveedor es '.mb_strtolower(RetailServiceProviderCatalog::typeLabel($provider['type'])).' y la cotización automática necesita un proveedor jurídico (empresa).',
            ];
            $trace[] = '- Sin cotización automática de '.$serviceLabel.': el proveedor no es jurídico; se cotiza desde «Gestionar servicio».';

            return null;
        }

        if ($config === null || $config['bcv_rate'] === null || $lines === []) {
            $reason = $config['skip_reason'] ?? 'no se pudo crear la cotización automática.';
            $unquoted[] = ['service' => $serviceLabel, 'reason' => lcfirst($reason)];
            $trace[] = '- Sin cotización automática de '.$serviceLabel.': '.$reason;

            return null;
        }

        $invoice = RetailServiceQuote::supportsInvoice($quoteType) ? $config['invoice'] : null;

        $quote = RetailServiceQuote::create(
            $coordination,
            array_map(fn (array $line): array => [
                'key' => $line['key'],
                'quantity' => $line['quantity'],
                'unit_cost' => (float) $line['unit_cost'],
                'percentage' => (float) $line['percentage'],
            ], $lines),
            $quoteType,
            (int) $provider['supplier_id'],
            $invoice['snapshot'] ?? null,
            $config['bcv_rate'],
            $actor,
        );

        $label = ServiceOrderFlowTrace::quoteLabel($quote);
        $payer = $invoice !== null ? (string) ($invoice['snapshot']['invoice_payer_name'] ?? '') : null;
        $trace[] = '- Cotización '.$label.' de '.$serviceLabel.' creada por '.number_format((float) $quote->total, 2, ',', '.').' USD (tasa BCV '.number_format($config['bcv_rate'], 2, ',', '.').'), pendiente por aprobar. '
            .($payer !== null ? 'Factura a nombre de '.$payer.'.' : 'Sin factura automática.');

        return [
            'id' => (int) $quote->getKey(),
            'label' => $label,
            'service' => $serviceLabel,
            'total' => (float) $quote->total,
            'total_ves' => (float) $quote->costo_bolivares,
            'invoice' => $invoice !== null,
            'payer' => $payer,
            'missing' => $invoice['missing'] ?? [],
        ];
    }

    /**
     * @param  array{type: string, name: string, team: array{label: string}|null}  $provider
     */
    private static function providerTraceLabel(array $provider): string
    {
        $label = RetailServiceProviderCatalog::typeLabel($provider['type']).': '.$provider['name'];

        return $provider['team'] !== null ? $label.' (asignado al '.$provider['team']['label'].')' : $label;
    }

    /**
     * @param  array{team: array{label: string}|null, reason: string|null}  $input
     * @param  list<string>  $trace
     */
    private static function bitacoraText(array $input, array $trace, User $actor): string
    {
        $destination = $input['team'] !== null
            ? 'Caso asignado al '.$input['team']['label'].': lo toma el médico de guardia en Telemedicina.'
            : 'Caso solo de Operaciones (sin telemedicina ni AMD con equipo médico).';

        return 'REGISTRO DE SERVICIOS TPA/RETAIL por '.$actor->name.' el '.now()->format('d/m/Y h:i a').".\n"
            .($input['reason'] !== null ? 'Motivo: '.$input['reason']."\n" : '')
            .implode("\n", $trace)."\n"
            .$destination."\n"
            .'Sin consumo de cupo clínico.';
    }
}
