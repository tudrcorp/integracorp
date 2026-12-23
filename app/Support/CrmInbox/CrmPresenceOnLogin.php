<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use App\Models\CrmAnalystPresence;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Un analista que quedó en «Ausente» un día anterior vuelve a «Disponible» al iniciar sesión: un «Ausente»
 * olvidado lo dejaba sin avisos de casos nuevos sin que se diera cuenta. El «Ausente» de hoy se respeta.
 */
final class CrmPresenceOnLogin
{
    public const SOURCE = 'inicio';

    public static function onLogin(Login $event): void
    {
        $user = $event->user;

        if (! $user instanceof User || ! CrmIncomingAlerts::receives($user)) {
            return;
        }

        try {
            self::reset((int) $user->getKey());
        } catch (Throwable $exception) {
            Log::warning('Atención WhatsApp: no se pudo revisar el estado al iniciar sesión', ['user_id' => $user->getKey(), 'error' => $exception->getMessage()]);
        }
    }

    /**
     * @return bool true si lo pasó a «Disponible».
     */
    public static function reset(int $userId, ?Carbon $now = null): bool
    {
        if (! Schema::hasTable('crm_analyst_presence')) {
            return false;
        }

        $row = CrmAnalystPresence::query()->where('user_id', $userId)->first(['status', 'status_at']);

        if ($row === null || $row->status !== CrmInboxPresence::AWAY) {
            return false;
        }

        $now ??= Carbon::now();
        $today = $now->copy()->timezone('America/Caracas')->startOfDay();

        if ($row->status_at !== null && $row->status_at->greaterThanOrEqualTo($today)) {
            return false;
        }

        return CrmInboxPresence::set($userId, CrmInboxPresence::AVAILABLE, self::SOURCE);
    }
}
