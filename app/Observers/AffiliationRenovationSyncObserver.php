<?php

declare(strict_types=1);

namespace App\Observers;

use App\Support\Renovations\StaleRenovations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Al cambiar el estatus o la vigencia de una afiliación (individual o corporativa) ajusta sus
 * propuestas de renovación en el acto: una excluida o dada de baja sale de la cola de Renovaciones
 * y una reactivada vuelve. Escucha el modelo para cubrir todos los caminos (tablas, fichas,
 * exclusión de afiliados, reactivación). Si falla, la corrida diaria lo corrige a las 6:00.
 */
class AffiliationRenovationSyncObserver
{
    public function updated(Model $affiliation): void
    {
        if (! $affiliation->wasChanged('status') && ! $affiliation->wasChanged('effective_date')) {
            return;
        }

        try {
            $actor = Auth::user()?->name;
            StaleRenovations::syncAffiliation($affiliation, $actor !== null && $actor !== '' ? (string) $actor : 'SISTEMA');
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
