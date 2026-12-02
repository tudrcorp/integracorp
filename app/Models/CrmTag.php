<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\CrmInbox\CrmInboxPulse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Etiqueta de Atención WhatsApp. El catálogo lo administra el SUPERADMIN; la usan todas las bandejas.
 */
class CrmTag extends Model
{
    protected $fillable = [
        'name',
        'color',
        'created_by',
        'updated_by',
    ];

    /**
     * Renombrar, recolorear o borrar una etiqueta repinta las bandejas abiertas.
     */
    protected static function booted(): void
    {
        static::saved(fn () => CrmInboxPulse::bump());
        static::deleted(fn () => CrmInboxPulse::bump());
    }

    /**
     * @return BelongsToMany<CrmHandoffEnvelope, $this>
     */
    public function envelopes(): BelongsToMany
    {
        return $this->belongsToMany(CrmHandoffEnvelope::class, 'crm_handoff_envelope_tag')
            ->withPivot('tagged_by')
            ->withTimestamps();
    }
}
