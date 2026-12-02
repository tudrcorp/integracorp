<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use App\Models\CrmHandoffEnvelope;
use App\Models\CrmTag;
use App\Models\User;
use App\Support\Filament\UserNavigationAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etiquetas de Atención WhatsApp. El catálogo es global (sirve en las tres bandejas) y solo lo
 * administra el SUPERADMIN. Cualquier analista que pueda abrir un caso le pone o le quita etiquetas;
 * el resto del equipo las ve igual. La etiqueta queda en el caso: si el cliente vuelve, el caso nuevo
 * empieza sin etiquetas y el viejo las conserva.
 */
final class CrmInboxTags
{
    public const MAX_PER_CASE = 5;

    public const NAME_MAX = 40;

    /**
     * Paleta fija. Todos los tonos llevan texto blanco con contraste AA, en modo claro y oscuro.
     *
     * @var array<string, array{label: string, hex: string}>
     */
    public const COLORS = [
        'gray' => ['label' => 'Gris', 'hex' => '#4b5563'],
        'red' => ['label' => 'Rojo', 'hex' => '#dc2626'],
        'orange' => ['label' => 'Naranja', 'hex' => '#c2410c'],
        'amber' => ['label' => 'Ámbar', 'hex' => '#b45309'],
        'green' => ['label' => 'Verde', 'hex' => '#15803d'],
        'teal' => ['label' => 'Turquesa', 'hex' => '#0f766e'],
        'sky' => ['label' => 'Celeste', 'hex' => '#0369a1'],
        'blue' => ['label' => 'Azul', 'hex' => '#2563eb'],
        'violet' => ['label' => 'Violeta', 'hex' => '#7c3aed'],
        'pink' => ['label' => 'Rosa', 'hex' => '#db2777'],
    ];

    private static ?bool $ready = null;

    /**
     * Mientras la migración no se aplique, la bandeja funciona igual, sin etiquetas.
     */
    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('crm_tags') && Schema::hasTable('crm_handoff_envelope_tag');
    }

    public static function forgetReady(): void
    {
        self::$ready = null;
    }

    public static function canManage(?User $user): bool
    {
        return $user instanceof User && UserNavigationAccess::isSuperAdmin($user);
    }

    public static function hex(?string $color): string
    {
        return self::COLORS[$color ?? '']['hex'] ?? self::COLORS['gray']['hex'];
    }

    public static function color(?string $color): string
    {
        return isset(self::COLORS[$color ?? '']) ? (string) $color : 'gray';
    }

    /**
     * Nombre limpio: sin espacios de más y dentro del largo permitido.
     */
    public static function name(?string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));

        return mb_substr($name, 0, self::NAME_MAX);
    }

    /**
     * Otra etiqueta ya usa ese nombre (sin distinguir mayúsculas ni acentos, como la base).
     */
    public static function nameTaken(string $name, ?int $ignoreId = null): bool
    {
        return CrmTag::query()
            ->where('name', $name)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }

    /**
     * Catálogo completo, ordenado por nombre.
     *
     * @return list<array{id: int, name: string, color: string, hex: string}>
     */
    public static function catalog(): array
    {
        if (! self::ready()) {
            return [];
        }

        return CrmTag::query()
            ->orderBy('name')
            ->get(['id', 'name', 'color'])
            ->map(fn (CrmTag $tag): array => self::item((int) $tag->id, (string) $tag->name, (string) $tag->color))
            ->all();
    }

    /**
     * Etiquetas de varios casos en una sola consulta.
     *
     * @param  list<int>  $envelopeIds
     * @return array<int, list<array{id: int, name: string, color: string, hex: string}>>
     */
    public static function forEnvelopes(array $envelopeIds): array
    {
        $envelopeIds = array_values(array_unique(array_filter(array_map('intval', $envelopeIds), fn (int $id): bool => $id > 0)));

        if ($envelopeIds === [] || ! self::ready()) {
            return [];
        }

        $map = [];

        DB::table('crm_handoff_envelope_tag as pivot')
            ->join('crm_tags as tags', 'tags.id', '=', 'pivot.crm_tag_id')
            ->whereIn('pivot.crm_handoff_envelope_id', $envelopeIds)
            ->orderBy('tags.name')
            ->get(['pivot.crm_handoff_envelope_id as envelope_id', 'tags.id', 'tags.name', 'tags.color'])
            ->each(function (object $row) use (&$map): void {
                $map[(int) $row->envelope_id][] = self::item((int) $row->id, (string) $row->name, (string) $row->color);
            });

        return $map;
    }

    /**
     * Pone la etiqueta si el caso no la tiene, o se la quita si ya la tiene.
     *
     * @return array{ok: true, attached: bool, name: string}|array{ok: false, reason: 'missing'|'limit'|'closed'}
     */
    public static function toggle(CrmHandoffEnvelope $envelope, int $tagId, ?int $userId): array
    {
        if (! self::ready()) {
            return ['ok' => false, 'reason' => 'missing'];
        }

        return DB::transaction(function () use ($envelope, $tagId, $userId): array {
            $locked = CrmHandoffEnvelope::query()->whereKey($envelope->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->closed_at !== null || $locked->released_at !== null) {
                return ['ok' => false, 'reason' => 'closed'];
            }

            $tag = CrmTag::query()->find($tagId);

            if ($tag === null) {
                return ['ok' => false, 'reason' => 'missing'];
            }

            $pivot = DB::table('crm_handoff_envelope_tag')->where('crm_handoff_envelope_id', $locked->getKey());

            if ((clone $pivot)->where('crm_tag_id', $tagId)->exists()) {
                (clone $pivot)->where('crm_tag_id', $tagId)->delete();
                $attached = false;
            } else {
                if ((clone $pivot)->count() >= self::MAX_PER_CASE) {
                    return ['ok' => false, 'reason' => 'limit'];
                }

                $locked->tags()->attach($tagId, ['tagged_by' => $userId]);
                $attached = true;
            }

            // Cambia updated_at: la huella de la bandeja cambia y las demás pestañas repintan.
            $locked->touch();

            return ['ok' => true, 'attached' => $attached, 'name' => (string) $tag->name];
        });
    }

    /**
     * Casos que tienen la etiqueta: abiertos y ya cerrados (historial).
     *
     * @return array{open: int, total: int}
     */
    public static function usage(int $tagId): array
    {
        if (! self::ready()) {
            return ['open' => 0, 'total' => 0];
        }

        $row = DB::table('crm_handoff_envelope_tag as pivot')
            ->join('crm_handoff_envelopes as envelopes', 'envelopes.id', '=', 'pivot.crm_handoff_envelope_id')
            ->where('pivot.crm_tag_id', $tagId)
            ->selectRaw('COUNT(*) as total, SUM(CASE WHEN envelopes.closed_at IS NULL AND envelopes.released_at IS NULL THEN 1 ELSE 0 END) as open')
            ->first();

        return ['open' => (int) ($row->open ?? 0), 'total' => (int) ($row->total ?? 0)];
    }

    /**
     * Parte de la huella de la bandeja: cambia al crear, editar o borrar una etiqueta, y al ponerla o
     * quitarla de un caso (aunque dos cambios caigan en el mismo segundo).
     */
    public static function signature(): string
    {
        if (! self::ready()) {
            return '';
        }

        $catalog = DB::table('crm_tags')->selectRaw('COUNT(*) as total, MAX(updated_at) as touched, MAX(id) as last_id')->first();
        $links = DB::table('crm_handoff_envelope_tag')->selectRaw('COUNT(*) as total, SUM(crm_tag_id) as tags, SUM(crm_handoff_envelope_id) as envelopes')->first();

        return implode('|', [
            (string) ($catalog->total ?? 0), (string) ($catalog->touched ?? ''), (string) ($catalog->last_id ?? 0),
            (string) ($links->total ?? 0), (string) ($links->tags ?? 0), (string) ($links->envelopes ?? 0),
        ]);
    }

    /**
     * @return array{id: int, name: string, color: string, hex: string}
     */
    private static function item(int $id, string $name, string $color): array
    {
        $color = self::color($color);

        return ['id' => $id, 'name' => $name, 'color' => $color, 'hex' => self::hex($color)];
    }
}
