<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\OperationCoordinationService;
use App\Models\TelemedicinePatientMedications;
use App\Support\Telemedicine\TelemedicineFarmadocMedicationPicker;

/**
 * Etiqueta de existencia de un medicamento recetado desde el Inventario TDG (Farmadoc), para el
 * primer paso de «Gestionar servicio». Se consulta la sucursal y el producto que eligió el médico,
 * no el inventario local (que no los tiene).
 */
final class FarmadocMedicationAvailability
{
    private const CHIP = 'ms-1 inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset';

    /**
     * Null si el medicamento no se recetó desde el Inventario TDG (se usa la etiqueta local).
     */
    public static function badge(OperationCoordinationService $record, int $medicationId): ?string
    {
        $medication = self::medications($record)[$medicationId] ?? null;

        if (! $medication instanceof TelemedicinePatientMedications) {
            return null;
        }

        $branchName = (string) ($medication->farmadoc_branch_name ?: 'Sucursal '.$medication->farmadoc_branch_id);
        $items = TelemedicineFarmadocMedicationPicker::items($medication->farmadoc_branch_id);
        $requested = max(1, (int) ($medication->quantity ?? 1));

        if ($items === []) {
            return self::chip('gray', 'No se pudo consultar el inventario de la sucursal en Farmadoc.', 'Inventario TDG · '.$branchName.': sin datos');
        }

        $item = filled($medication->farmadoc_inventory_id) ? ($items[(int) $medication->farmadoc_inventory_id] ?? null) : null;

        if ($item === null) {
            return self::chip('rose', 'El médico lo agregó a mano o el producto ya no está en la sucursal. Al entregarlo queda registrado en Fallas de inventario.', 'Inventario TDG · '.$branchName.': no está');
        }

        $units = $item['available'] === 1 ? '1 disponible' : $item['available'].' disponibles';

        if ($item['available'] <= 0) {
            return self::chip('amber', 'Sin existencia en la sucursal. Se entrega igual: al finalizar la orden queda registrado en Fallas de inventario.', 'Inventario TDG · '.$branchName.': sin existencia');
        }

        if ($item['available'] < $requested) {
            return self::chip('amber', 'No alcanza para lo recetado ('.$requested.'). Al entregar se descuenta lo disponible y lo demás queda en Fallas de inventario.', 'Inventario TDG · '.$branchName.': '.$units.' de '.$requested);
        }

        return self::chip('emerald', 'Existencia en la sucursal de Farmadoc desde la que se entrega. Se descuenta al finalizar la orden con el comprobante de entrega.', 'Inventario TDG · '.$branchName.': '.$units);
    }

    private static function chip(string $tone, string $title, string $text): string
    {
        $colors = match ($tone) {
            'emerald' => 'bg-emerald-500/10 text-emerald-700 ring-emerald-600/20 dark:text-emerald-300 dark:ring-emerald-400/30',
            'amber' => 'bg-amber-500/10 text-amber-700 ring-amber-600/25 dark:text-amber-300 dark:ring-amber-400/30',
            'rose' => 'bg-rose-500/10 text-rose-700 ring-rose-600/25 dark:text-rose-300 dark:ring-rose-400/30',
            default => 'bg-gray-500/10 text-gray-700 ring-gray-500/25 dark:text-gray-300 dark:ring-gray-400/30',
        };

        return '<span class="'.self::CHIP.' '.$colors.'" title="'.e($title).'">'.e($text).'</span>';
    }

    /**
     * Medicamentos del servicio recetados desde el Inventario TDG, una consulta por petición.
     *
     * @return array<int, TelemedicinePatientMedications>
     */
    private static function medications(OperationCoordinationService $record): array
    {
        $coordinationId = (int) $record->getKey();

        return once(static fn (): array => TelemedicinePatientMedications::query()
            ->where('operation_coordination_service_id', $coordinationId)
            ->whereNotNull('farmadoc_branch_id')
            ->get(['id', 'quantity', 'farmadoc_branch_id', 'farmadoc_branch_name', 'farmadoc_inventory_id'])
            ->keyBy('id')
            ->all());
    }
}
