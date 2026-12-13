<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Models\FarmadocInventoryAdjustment;

/**
 * Motivos de ajuste de inventario: los mismos del catálogo de Farmadoc (InventoryAdjustmentReason),
 * sin la anulación de compra, que es interna de Farmadoc. Farmadoc los vuelve a validar.
 */
final class FarmadocInventoryAdjustmentReason
{
    /** @var array<string, array{label: string, direction: string}> */
    private const REASONS = [
        'sobrante_plus' => ['label' => 'Sobrante', 'direction' => FarmadocInventoryAdjustment::DIRECTION_INCREASE],
        'bonificaciones_plus' => ['label' => 'Bonificaciones', 'direction' => FarmadocInventoryAdjustment::DIRECTION_INCREASE],
        'cargo_inventario_plus' => ['label' => 'Cargo de inventario', 'direction' => FarmadocInventoryAdjustment::DIRECTION_INCREASE],
        'error_en_carga_plus' => ['label' => 'Error en carga', 'direction' => FarmadocInventoryAdjustment::DIRECTION_INCREASE],
        'faltante_minus' => ['label' => 'Faltante', 'direction' => FarmadocInventoryAdjustment::DIRECTION_DECREASE],
        'vencido_minus' => ['label' => 'Vencido', 'direction' => FarmadocInventoryAdjustment::DIRECTION_DECREASE],
        'uso_interno_minus' => ['label' => 'Uso interno', 'direction' => FarmadocInventoryAdjustment::DIRECTION_DECREASE],
        'uso_corporativo_minus' => ['label' => 'Uso corporativo', 'direction' => FarmadocInventoryAdjustment::DIRECTION_DECREASE],
        'error_en_carga_minus' => ['label' => 'Error en carga', 'direction' => FarmadocInventoryAdjustment::DIRECTION_DECREASE],
    ];

    /**
     * @return array<string, string> motivo → etiqueta, para un sentido (aumento o disminución)
     */
    public static function options(?string $direction): array
    {
        $options = [];

        foreach (self::REASONS as $reason => $config) {
            if ($config['direction'] === $direction) {
                $options[$reason] = $config['label'];
            }
        }

        return $options;
    }

    public static function direction(?string $reason): ?string
    {
        return self::REASONS[$reason]['direction'] ?? null;
    }

    public static function label(?string $reason): string
    {
        $config = self::REASONS[$reason] ?? null;

        return $config === null ? '—' : $config['label'].($config['direction'] === FarmadocInventoryAdjustment::DIRECTION_INCREASE ? ' (+)' : ' (−)');
    }
}
