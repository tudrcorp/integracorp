<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\TelemedicineInventoryShortage;
use App\Models\TelemedicineInventoryShortageEvent;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Bitácora de auditoría de las fallas de inventario: quién hizo qué y cuándo. Cada evento es una fila
 * inmutable en `telemedicine_inventory_shortage_events`. Se escribe dentro de la misma transacción que
 * el cambio: si el cambio se revierte, el evento también.
 */
final class InventoryShortageLogbook
{
    public const EVENT_REVIEWED = 'REVISADA';

    public const EVENT_ADDED_TO_ORDER = 'AGREGADA_A_PEDIDO';

    public const EVENT_LOADED_TO_NEW_ORDER = 'CARGADA_A_PEDIDO_NUEVO';

    public const EVENT_REMOVED_FROM_NEW_ORDER = 'QUITADA_DEL_PEDIDO_NUEVO';

    public const EVENT_SENT_IN_NEW_ORDER = 'ENVIADA_EN_PEDIDO_NUEVO';

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::EVENT_REVIEWED => 'Marcada como revisada',
            self::EVENT_ADDED_TO_ORDER => 'Agregada a un pedido',
            self::EVENT_LOADED_TO_NEW_ORDER => 'Cargada a un pedido nuevo',
            self::EVENT_REMOVED_FROM_NEW_ORDER => 'Quitada del pedido nuevo',
            self::EVENT_SENT_IN_NEW_ORDER => 'Enviada en un pedido nuevo',
        ];
    }

    public static function label(string $event): string
    {
        return self::labels()[$event] ?? $event;
    }

    /**
     * Registra el mismo evento en varias fallas.
     *
     * @param  iterable<TelemedicineInventoryShortage|int>  $shortages
     * @param  string|callable(int): string  $description  texto fijo o uno por falla (recibe el id)
     * @param  array<string, mixed>|callable(int): array<string, mixed>  $payload
     */
    public static function record(iterable $shortages, string $event, string|callable $description, array|callable $payload = [], ?User $user = null): int
    {
        $user ??= Auth::user();
        $now = now();
        $rows = [];

        foreach ($shortages as $shortage) {
            $id = $shortage instanceof TelemedicineInventoryShortage ? (int) $shortage->getKey() : (int) $shortage;

            if ($id <= 0) {
                continue;
            }

            $data = is_callable($payload) ? $payload($id) : $payload;

            $rows[] = [
                'telemedicine_inventory_shortage_id' => $id,
                'event' => mb_substr($event, 0, 40),
                'description' => is_callable($description) ? $description($id) : $description,
                'payload' => $data !== [] ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'user_id' => $user?->getKey(),
                'user_name' => $user !== null ? mb_substr((string) ($user->name ?: $user->email), 0, 255) : 'SISTEMA',
                'created_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            TelemedicineInventoryShortageEvent::query()->insert($chunk);
        }

        return count($rows);
    }
}
