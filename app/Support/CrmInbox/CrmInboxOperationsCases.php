<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use App\Filament\Operations\Resources\OperationCoordinationServices\OperationCoordinationServiceResource;
use App\Filament\Operations\Resources\OperationServiceOrders\OperationServiceOrderResource;
use App\Filament\Operations\Resources\TelemedicineCases\TelemedicineCaseResource;
use App\Models\Affiliate;
use App\Models\AffiliateCorporate;
use App\Models\OperationCoordinationService;
use App\Models\OperationServiceOrder;
use App\Models\TelemedicineCase;
use App\Models\TelemedicineDoctor;
use App\Models\TelemedicinePatient;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Casos que el cliente del chat tiene abiertos en Operaciones, para que el analista llegue a ellos
 * en un clic: coordinaciones (pendientes y en gestión), órdenes de servicio en gestión y casos de
 * telemedicina asignados o en seguimiento. Solo datos operativos: nada clínico.
 *
 * El cliente se reconoce por el teléfono del chat y por su cédula (la de su ficha o la que escribió).
 * Cada consulta parte de los estados abiertos (columna con índice) y trae a lo sumo LIMIT filas.
 */
final class CrmInboxOperationsCases
{
    public const LIMIT = 10;

    /** @var list<string> */
    public const COORDINATION_OPEN = ['PENDIENTE', 'EN GESTION'];

    /** @var list<string> */
    public const ORDER_OPEN = ['EN GESTION'];

    /** @var list<string> */
    public const CASE_OPEN = ['ASIGNADO', 'EN SEGUIMIENTO'];

    /**
     * @param  array{kind: string, id: int, affiliation_id: ?int, name: string}|null  $match  ficha encontrada por la bandeja
     * @return array{groups: list<array{key: string, label: string, total: int, items: list<array<string, mixed>>}>, pending: int, managing: int, total: int, can_open: bool}
     */
    public static function forClient(string $phone, ?array $match, ?string $detectedDocument, ?User $viewer, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $empty = ['groups' => [], 'pending' => 0, 'managing' => 0, 'total' => 0, 'can_open' => false];

        try {
            $phones = CrmInboxDirectory::variants($phone);
            $documents = self::documents($match, $detectedDocument);

            if ($phones === [] && $documents === []) {
                return $empty;
            }

            $patientIds = $documents !== []
                ? TelemedicinePatient::query()->whereIn('nro_identificacion', $documents)->limit(20)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()
                : [];

            $canOpen = self::canOpenOperations($viewer);

            $coordinations = self::coordinations($phones, $documents, $patientIds, $canOpen, $now);
            $orders = self::orders($phones, $documents, $patientIds, $canOpen, $now);
            $cases = self::cases($phones, $patientIds, $canOpen, $now);

            $groups = array_values(array_filter([$coordinations, $orders, $cases], fn (array $group): bool => $group['total'] > 0));
            $pending = $coordinations['pending'];
            $managing = $coordinations['managing'] + $orders['total'] + $cases['total'];

            foreach ($groups as &$group) {
                unset($group['pending'], $group['managing']);
            }

            return [
                'groups' => $groups,
                'pending' => $pending,
                'managing' => $managing,
                'total' => $pending + $managing,
                'can_open' => $canOpen,
            ];
        } catch (Throwable $exception) {
            Log::warning('Bandeja: no se pudieron cargar los casos de Operaciones del cliente', ['error' => $exception->getMessage()]);

            return $empty;
        }
    }

    /**
     * Cédulas del cliente en las formas en que pueden estar guardadas.
     *
     * @param  array{kind: string, id: int, affiliation_id: ?int, name: string}|null  $match
     * @return list<string>
     */
    private static function documents(?array $match, ?string $detectedDocument): array
    {
        $raw = [];

        if ($match !== null) {
            $raw[] = match ($match['kind']) {
                'afiliado' => Affiliate::query()->whereKey($match['id'])->value('nro_identificacion'),
                'afiliado_corporativo' => AffiliateCorporate::query()->whereKey($match['id'])->value('nro_identificacion'),
                default => null,
            };
        }

        $raw[] = $detectedDocument;
        $variants = [];

        foreach ($raw as $document) {
            if (is_scalar($document) && trim((string) $document) !== '') {
                array_push($variants, ...CrmInboxDirectory::documentVariants((string) $document));
            }
        }

        return array_values(array_unique($variants));
    }

    /**
     * @param  list<string>  $phones
     * @param  list<string>  $documents
     * @param  list<int>  $patientIds
     * @return array{key: string, label: string, total: int, pending: int, managing: int, items: list<array<string, mixed>>}
     */
    private static function coordinations(array $phones, array $documents, array $patientIds, bool $canOpen, Carbon $now): array
    {
        $query = OperationCoordinationService::query()
            ->whereIn('status', self::COORDINATION_OPEN)
            ->where(fn (Builder $query) => self::belongsToClient($query, $phones, $documents, $patientIds));

        $counts = (clone $query)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $rows = $query->orderByDesc('id')->limit(self::LIMIT)
            ->get(['id', 'reference_number', 'status', 'patient', 'date_solicitud', 'created_at', 'managed_by']);

        $names = self::userNames($rows->pluck('managed_by')->all());

        $items = $rows->map(fn (OperationCoordinationService $row): array => [
            'key' => 'coord-'.$row->id,
            'code' => filled($row->reference_number) ? (string) $row->reference_number : 'Coordinación #'.$row->id,
            'title' => self::title((string) $row->patient),
            'status' => (string) $row->status,
            'tone' => $row->status === 'PENDIENTE' ? 'warn' : 'info',
            'since' => self::since($row->date_solicitud ?? $row->created_at, $now),
            'owner' => $row->managed_by !== null ? ($names[(int) $row->managed_by] ?? null) : null,
            'url' => $canOpen ? OperationCoordinationServiceResource::getUrl('view', ['record' => $row->id], panel: 'operations') : null,
        ])->values()->all();

        $pending = (int) ($counts['PENDIENTE'] ?? 0);
        $managing = (int) ($counts['EN GESTION'] ?? 0);

        return ['key' => 'coordinations', 'label' => 'Coordinaciones', 'total' => $pending + $managing, 'pending' => $pending, 'managing' => $managing, 'items' => $items];
    }

    /**
     * Órdenes en gestión de cualquier coordinación del cliente (aunque la coordinación ya esté finalizada).
     *
     * @param  list<string>  $phones
     * @param  list<string>  $documents
     * @param  list<int>  $patientIds
     * @return array{key: string, label: string, total: int, pending: int, managing: int, items: list<array<string, mixed>>}
     */
    private static function orders(array $phones, array $documents, array $patientIds, bool $canOpen, Carbon $now): array
    {
        $query = OperationServiceOrder::query()
            ->whereIn('status', self::ORDER_OPEN)
            ->whereIn('operation_coordination_service_id', OperationCoordinationService::query()
                ->select('id')
                ->where(fn (Builder $query) => self::belongsToClient($query, $phones, $documents, $patientIds)));

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')->limit(self::LIMIT)
            ->get(['id', 'order_number', 'service_type', 'status', 'created_at', 'operation_coordination_service_id']);

        $patients = OperationCoordinationService::query()
            ->whereIn('id', $rows->pluck('operation_coordination_service_id')->filter()->unique()->all())
            ->pluck('patient', 'id');

        $items = $rows->map(fn (OperationServiceOrder $row): array => [
            'key' => 'order-'.$row->id,
            'code' => filled($row->order_number) ? 'OS '.$row->order_number : 'Orden #'.$row->id,
            'title' => trim(implode(' · ', array_filter([
                self::serviceLabel((string) $row->service_type),
                self::title((string) ($patients[$row->operation_coordination_service_id] ?? '')),
            ]))),
            'status' => (string) $row->status,
            'tone' => 'info',
            'since' => self::since($row->created_at, $now),
            'owner' => null,
            'url' => $canOpen ? OperationServiceOrderResource::getUrl('view', ['record' => $row->id], panel: 'operations') : null,
        ])->values()->all();

        return ['key' => 'orders', 'label' => 'Órdenes de servicio', 'total' => $total, 'pending' => 0, 'managing' => $total, 'items' => $items];
    }

    /**
     * @param  list<string>  $phones
     * @param  list<int>  $patientIds
     * @return array{key: string, label: string, total: int, pending: int, managing: int, items: list<array<string, mixed>>}
     */
    private static function cases(array $phones, array $patientIds, bool $canOpen, Carbon $now): array
    {
        $query = TelemedicineCase::query()
            ->whereIn('status', self::CASE_OPEN)
            ->where(function (Builder $query) use ($phones, $patientIds): void {
                $query->whereRaw('1 = 0');

                if ($phones !== []) {
                    $query->orWhereIn('patient_phone', $phones)->orWhereIn('patient_phone_2', $phones);
                }

                if ($patientIds !== []) {
                    $query->orWhereIn('telemedicine_patient_id', $patientIds);
                }
            });

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')->limit(self::LIMIT)
            ->get(['id', 'code', 'status', 'patient_name', 'created_at', 'telemedicine_doctor_id']);

        $doctors = TelemedicineDoctor::query()
            ->whereIn('id', $rows->pluck('telemedicine_doctor_id')->filter()->unique()->all())
            ->pluck('full_name', 'id');

        $items = $rows->map(fn (TelemedicineCase $row): array => [
            'key' => 'case-'.$row->id,
            'code' => filled($row->code) ? (string) $row->code : 'Caso #'.$row->id,
            'title' => self::title((string) $row->patient_name),
            'status' => (string) $row->status,
            'tone' => $row->status === 'ASIGNADO' ? 'warn' : 'info',
            'since' => self::since($row->created_at, $now),
            'owner' => $row->telemedicine_doctor_id !== null ? (self::title((string) ($doctors[$row->telemedicine_doctor_id] ?? '')) ?: null) : null,
            'url' => $canOpen ? TelemedicineCaseResource::getUrl('view', ['record' => $row->id], panel: 'operations') : null,
        ])->values()->all();

        return ['key' => 'cases', 'label' => 'Casos de telemedicina', 'total' => $total, 'pending' => 0, 'managing' => $total, 'items' => $items];
    }

    /**
     * @param  list<string>  $phones
     * @param  list<string>  $documents
     * @param  list<int>  $patientIds
     */
    private static function belongsToClient(Builder $query, array $phones, array $documents, array $patientIds): void
    {
        $query->whereRaw('1 = 0');

        if ($phones !== []) {
            $query->orWhereIn('phone_holder', $phones);
        }

        if ($documents !== []) {
            $query->orWhereIn('ci_patient', $documents);
        }

        if ($patientIds !== []) {
            $query->orWhereIn('telemedicine_patient_id', $patientIds);
        }
    }

    private static function canOpenOperations(?User $viewer): bool
    {
        if (! $viewer instanceof User) {
            return false;
        }

        try {
            return $viewer->canAccessPanel(Filament::getPanel('operations'));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return array<int, string>
     */
    private static function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (mixed $id): int => (int) $id, $ids))));

        return $ids === [] ? [] : User::query()->whereIn('id', $ids)->pluck('name', 'id')->map(fn (mixed $name): string => (string) $name)->all();
    }

    private static function title(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        return $text === '' ? '' : mb_convert_case(mb_strtolower($text), MB_CASE_TITLE);
    }

    private static function serviceLabel(string $type): string
    {
        return match (mb_strtoupper(trim($type))) {
            'IMAGENOLOGIA' => 'Imagenología',
            'LABORATORIOS' => 'Laboratorio',
            'MEDICAMENTOS' => 'Medicamentos',
            'ESPECIALISTA' => 'Especialista',
            '' => '',
            default => self::title($type),
        };
    }

    private static function since(mixed $date, Carbon $now): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        try {
            $date = $date instanceof Carbon ? $date : Carbon::parse((string) $date);
        } catch (Throwable) {
            return null;
        }

        $days = (int) $date->copy()->startOfDay()->diffInDays($now->copy()->startOfDay());

        return match (true) {
            $days <= 0 => 'Desde hoy',
            $days === 1 => 'Desde ayer',
            default => 'Hace '.$days.' días',
        };
    }
}
