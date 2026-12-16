<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

/**
 * Productos no catalogados del Pedido de Medicamentos: el analista los escribe a mano porque no existen
 * en Farmadoc. Nombre, principio activo y código son texto libre; basta con uno de los tres. Son solo
 * informativos: viajan a Farmadoc en el mismo pedido, pero no entran al traslado (Farmadoc los gestiona
 * aparte). Las mismas reglas valen en farmasysdoc (MeneGrandeManualItems).
 */
final class FarmadocManualOrderItems
{
    public const FIELDS = ['name', 'active_ingredient', 'code'];

    public const TEXT_MAX = 255;

    /**
     * Una línea limpia, o null si no describe nada o la cantidad no es válida.
     *
     * @param  array<string, mixed>  $line
     * @return array{name: string|null, active_ingredient: string|null, code: string|null, quantity: int}|null
     */
    public static function line(array $line): ?array
    {
        $clean = ['name' => null, 'active_ingredient' => null, 'code' => null, 'quantity' => 0];

        foreach (self::FIELDS as $field) {
            $clean[$field] = self::text($line[$field] ?? null);
        }

        $quantity = FarmadocMeneGrandeCatalog::quantity($line['quantity'] ?? null);

        if ($quantity === null || ! self::hasDescription($clean)) {
            return null;
        }

        $clean['quantity'] = $quantity;

        return $clean;
    }

    /**
     * Líneas válidas, en orden, sin las que no describen nada.
     *
     * @return list<array{name: string|null, active_ingredient: string|null, code: string|null, quantity: int}>
     */
    public static function clean(mixed $lines): array
    {
        $clean = [];

        foreach (is_array($lines) ? $lines : [] as $line) {
            if (is_array($line) && ($valid = self::line($line)) !== null) {
                $clean[] = $valid;
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public static function hasDescription(array $line): bool
    {
        foreach (self::FIELDS as $field) {
            if (self::text($line[$field] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Llave para reconocer la misma línea escrita dos veces (sin distinguir mayúsculas ni espacios).
     *
     * @param  array<string, mixed>  $line
     */
    public static function identity(array $line): string
    {
        return implode('|', array_map(fn (string $field): string => mb_strtolower((string) self::text($line[$field] ?? null)), self::FIELDS));
    }

    /**
     * «Nombre · P.A.: principio activo · Cód.: código».
     *
     * @param  array<string, mixed>  $line
     */
    public static function label(array $line): string
    {
        $parts = array_filter([
            self::text($line['name'] ?? null),
            ($ingredient = self::text($line['active_ingredient'] ?? null)) !== null ? 'P.A.: '.$ingredient : null,
            ($code = self::text($line['code'] ?? null)) !== null ? 'Cód.: '.$code : null,
        ]);

        return $parts === [] ? 'Producto sin descripción' : implode(' · ', $parts);
    }

    /**
     * Título corto de la línea: el nombre o, si no lo tiene, el principio activo o el código.
     *
     * @param  array<string, mixed>  $line
     */
    public static function title(array $line): string
    {
        foreach (self::FIELDS as $field) {
            if (($value = self::text($line[$field] ?? null)) !== null) {
                return $value;
            }
        }

        return 'Producto sin descripción';
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) preg_replace('/\s+/u', ' ', (string) $value));

        return $value === '' ? null : mb_substr($value, 0, self::TEXT_MAX);
    }
}
