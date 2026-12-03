<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\ResolvesFromMixedState;

/**
 * Estatus de pago de una factura de proveedor registrada en cuentas por pagar.
 *
 * Los valores persistidos van sin acentos, en línea con el resto de estatus del
 * sistema (p. ej. «PENDIENTE POR APROBAR» en órdenes de servicio).
 */
enum StatusCuentaPorPagar: string
{
    use ResolvesFromMixedState;

    case PendientePorPagar = 'PENDIENTE POR PAGAR';

    case EnGestion = 'EN GESTION';

    case Pagada = 'PAGADA';

    /** Factura anulada con nota y permiso: no se cobra ni se paga, queda como historial. No usar «CANCELADA»: es un alias histórico de «Pagada». */
    case Anulada = 'ANULADA';

    public static function default(): self
    {
        return self::PendientePorPagar;
    }

    public function label(): string
    {
        return match ($this) {
            self::PendientePorPagar => 'Pendiente por pagar',
            self::EnGestion => 'En gestión',
            self::Pagada => 'Pagada',
            self::Anulada => 'Anulada',
        };
    }

    public function filamentColor(): string
    {
        return match ($this) {
            self::PendientePorPagar => 'danger',
            self::EnGestion => 'warning',
            self::Pagada => 'success',
            self::Anulada => 'gray',
        };
    }

    public function filamentIcon(): string
    {
        return match ($this) {
            self::PendientePorPagar => 'heroicon-m-exclamation-circle',
            self::EnGestion => 'heroicon-m-arrow-path',
            self::Pagada => 'heroicon-m-check-circle',
            self::Anulada => 'heroicon-m-no-symbol',
        };
    }

    /**
     * Una factura pagada exige referencia, fecha y monto del pago.
     */
    public function requiresPaymentDetails(): bool
    {
        return $this === self::Pagada;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $out = [];

        foreach (self::cases() as $case) {
            $out[$case->value] = $case->label();
        }

        return $out;
    }

    /**
     * Estatus que el analista puede elegir a mano en un formulario. «Anulada» solo se pone con la
     * acción «Anular cuenta por pagar» (permiso y nota obligatoria).
     *
     * @return array<string, string>
     */
    public static function selectableOptions(): array
    {
        $options = self::options();
        unset($options[self::Anulada->value]);

        return $options;
    }

    protected static function legacyAliases(string $lower): ?self
    {
        return match ($lower) {
            'pagado', 'cancelada', 'cancelado' => self::Pagada,
            'en gestion', 'en gestión', 'gestionando', 'en proceso' => self::EnGestion,
            'pendiente', 'pendiente por pagar', 'por pagar' => self::PendientePorPagar,
            'anulada', 'anulado' => self::Anulada,
            default => null,
        };
    }
}
