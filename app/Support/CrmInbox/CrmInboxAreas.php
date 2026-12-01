<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

/**
 * Áreas que n8n puede mandar y en qué panel se leen.
 * Un caso sin área se ve en Negocios para que no quede invisible.
 * Las áreas compartidas («Información general», opción 5 del segundo número) se ven en las tres bandejas:
 * el primer analista que la toma se la queda.
 */
final class CrmInboxAreas
{
    /**
     * @var array<string, string>
     */
    private const LABELS = [
        'comercial' => 'Comercial',
        'administracion' => 'Administración',
        'operaciones' => 'Operaciones',
        'emergencias' => 'Emergencias',
        'viajes' => 'Viajes',
        'corporativo' => 'Corporativo',
        'aliados' => 'Aliados',
        'general' => 'Información general',
    ];

    /**
     * Áreas que aparecen en todas las bandejas.
     *
     * @var list<string>
     */
    private const SHARED = ['general'];

    /**
     * @var array<string, list<string>>
     */
    private const BY_PANEL = [
        'business' => ['comercial', 'corporativo', 'aliados'],
        'operations' => ['operaciones', 'emergencias'],
        'administration' => ['administracion', 'viajes'],
    ];

    /**
     * @return list<string>
     */
    public static function forPanel(string $panel): array
    {
        if (! isset(self::BY_PANEL[$panel])) {
            return [];
        }

        return [...self::BY_PANEL[$panel], ...self::SHARED];
    }

    public static function isShared(?string $area): bool
    {
        return $area !== null && in_array($area, self::SHARED, true);
    }

    /**
     * Bandejas donde se ve un caso del área: todas si el área es compartida.
     *
     * @return list<string>
     */
    public static function panelsFor(?string $area): array
    {
        return self::isShared($area) ? array_keys(self::BY_PANEL) : [self::panelFor($area)];
    }

    /**
     * Departamentos que atienden el área: los tres si el área es compartida.
     *
     * @return list<string>
     */
    public static function departmentsFor(?string $area): array
    {
        return array_map(self::departmentOfPanel(...), self::panelsFor($area));
    }

    public static function departmentOfPanel(string $panel): string
    {
        return match ($panel) {
            'operations' => 'OPERACIONES',
            'administration' => 'ADMINISTRACION',
            default => 'NEGOCIOS',
        };
    }

    public static function label(?string $area): string
    {
        if ($area === null || $area === '') {
            return 'Sin área';
        }

        return self::LABELS[$area] ?? $area;
    }

    public static function panelFor(?string $area): string
    {
        if ($area === null || $area === '') {
            return 'business';
        }

        foreach (self::BY_PANEL as $panel => $areas) {
            if (in_array($area, $areas, true)) {
                return $panel;
            }
        }

        return 'business';
    }

    public static function departmentFor(?string $area): string
    {
        return self::departmentOfPanel(self::panelFor($area));
    }

    /**
     * Áreas a las que se puede pasar un caso que todavía no está en esa área.
     *
     * @return list<array{area: string, label: string}>
     */
    public static function destinations(?string $current): array
    {
        $options = [];

        foreach (self::LABELS as $area => $label) {
            if ($area === $current) {
                continue;
            }

            $options[] = ['area' => $area, 'label' => $label];
        }

        return $options;
    }

    public static function destinationLabel(string $area, ?string $current): ?string
    {
        if ($area === $current || ! isset(self::LABELS[$area])) {
            return null;
        }

        return self::LABELS[$area];
    }
}
