<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Un evento de la bitácora de una afiliación (individual o corporativa). Solo se agrega: no
 * se edita ni se borra (lo escribe {@see \App\Support\AffiliationLog\AffiliationLogger}).
 *
 * @property int $id
 * @property string $affiliation_type
 * @property int $affiliation_id
 * @property int|null $affiliate_id
 * @property string|null $affiliate_name
 * @property string $category
 * @property string $event
 * @property string $title
 * @property array<string, mixed>|null $details
 * @property int|null $user_id
 * @property string|null $user_name
 * @property string|null $panel
 * @property string $source
 * @property string|null $dedupe_key
 * @property \Illuminate\Support\Carbon $occurred_at
 */
class AffiliationLogEntry extends Model
{
    public const TYPE_INDIVIDUAL = 'individual';

    public const TYPE_CORPORATE = 'corporate';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** Categorías de la bitácora, en el orden de los filtros. */
    public const CATEGORIES = [
        'datos' => 'Datos de la afiliación',
        'afiliados' => 'Afiliados',
        'pagos' => 'Pagos',
        'cobranza' => 'Cobranza',
        'vouchers' => 'Vouchers',
        'documentos' => 'Documentos',
        'estatus' => 'Estatus',
        'observaciones' => 'Observaciones',
        'renovacion' => 'Renovación',
    ];

    /** Color del distintivo de cada categoría. */
    public const CATEGORY_COLORS = [
        'datos' => 'gray',
        'afiliados' => 'info',
        'pagos' => 'success',
        'cobranza' => 'warning',
        'vouchers' => 'primary',
        'documentos' => 'gray',
        'estatus' => 'danger',
        'observaciones' => 'gray',
        'renovacion' => 'info',
    ];

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
            'affiliation_id' => 'integer',
            'affiliate_id' => 'integer',
            'user_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('La bitácora de afiliaciones no se edita.'));
        static::deleting(fn (): never => throw new LogicException('La bitácora de afiliaciones no se borra.'));
    }

    /**
     * @param  Builder<AffiliationLogEntry>  $query
     * @return Builder<AffiliationLogEntry>
     */
    public function scopeForAffiliation(Builder $query, string $type, int $id): Builder
    {
        return $query->where('affiliation_type', $type)->where('affiliation_id', $id);
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst($this->category);
    }
}
