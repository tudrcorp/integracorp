<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RenovationCorporate extends Model
{
    protected $table = 'renovation_corporates';

    protected $fillable = [
        'affiliation_corporate_id',
        'date_renewal',
        'remaining_days',
        'status',
        'annulled_at',
        'annulled_reason',
        'created_by',
        'updated_by',
        'code_affiliation',
        'agent_id',
        'code_agency',
        'owner_code',
        'owner_agent',
        'plan_id',
        'coverage_id',
        'age_range_id',
        'birth_date',
        'age',
        'fee',
        'subtotal_anual',
        'subtotal_quarterly',
        'subtotal_biannual',
        'subtotal_monthly',
        'total_persons',
        'payment_frequency',
        'is_negotiation_candidate',
        'negotiation_notes',
        'previous_plan_id',
        'info_renovation',
    ];

    /**
     * Propuesta que dejó de valer: la afiliación ya no está ACTIVA o su fecha de renovación cambió.
     * No se borra; queda con cuándo y por qué ({@see \App\Support\Renovations\StaleRenovations}).
     */
    public const STATUS_ANNULLED = 'ANULADA';

    /**
     * Propuestas pendientes de verdad: no anuladas y de una afiliación que hoy está ACTIVA.
     * Es lo que muestran las pantallas de renovaciones, el CSV y los indicadores.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePending(Builder $query): Builder
    {
        $status = $query->qualifyColumn('status');

        return $query
            ->where(fn (Builder $inner): Builder => $inner->whereNull($status)->orWhere($status, '!=', self::STATUS_ANNULLED))
            ->whereHas('affiliationCorporate', fn (Builder $affiliation): Builder => $affiliation->where('status', 'ACTIVA'));
    }

    protected function casts(): array
    {
        return [
            'annulled_at' => 'datetime',
            'date_renewal' => 'date',
            'birth_date' => 'date',
            'age' => 'integer',
            'is_negotiation_candidate' => 'boolean',
            'fee' => 'decimal:2',
            'subtotal_anual' => 'decimal:2',
            'subtotal_quarterly' => 'decimal:2',
            'subtotal_biannual' => 'decimal:2',
            'subtotal_monthly' => 'decimal:2',
            'info_renovation' => 'array',
        ];
    }

    public function affiliationCorporate(): BelongsTo
    {
        return $this->belongsTo(AffiliationCorporate::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function previousPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'previous_plan_id');
    }

    public function coverage(): BelongsTo
    {
        return $this->belongsTo(Coverage::class);
    }

    public function ageRange(): BelongsTo
    {
        return $this->belongsTo(AgeRange::class);
    }
}
