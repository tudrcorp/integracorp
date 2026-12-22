<?php

declare(strict_types=1);

namespace App\Support\TdgCalendar;

use App\Enums\CorporateAgendaSocialPlatform;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Calendario TDG unificado (almanaque): junta en un solo mes las capas de Agenda Corporativa,
 * Marketing, Guardia Oficinas y Guardias Operaciones.
 *
 * No duplica consultas ni reglas: pide a cada pantalla de origen sus días del mes
 * (`bootForUnifiedCalendar()` + `getCalendarDaysProperty()`), con la misma visibilidad, permisos y caché que ya usan, y los
 * fusiona por fecha. Una capa que falla se marca como no disponible y no tumba las demás.
 */
final class TdgUnifiedCalendar
{
    public const LAYER_AGENDA = 'agenda';

    public const LAYER_MARKETING = 'marketing';

    public const LAYER_OFFICES = 'offices';

    public const LAYER_GUARDS = 'guards';

    /** Píldoras visibles por día en el almanaque; el resto se resume como «+N más». */
    public const PILLS_PER_DAY = 3;

    /**
     * @return array<string, array{label: string, short: string}>
     */
    public static function layerDefinitions(): array
    {
        return [
            self::LAYER_AGENDA => ['label' => 'Agenda', 'short' => 'Agenda'],
            self::LAYER_MARKETING => ['label' => 'Marketing', 'short' => 'Marketing'],
            self::LAYER_OFFICES => ['label' => 'Guardia Oficinas', 'short' => 'Oficinas'],
            self::LAYER_GUARDS => ['label' => 'Guardias Operaciones', 'short' => 'Guardias'],
        ];
    }

    /**
     * @param  array{agenda?: class-string|null, offices?: class-string|null, guards?: class-string|null}  $sources  páginas de origen a las que el usuario tiene acceso
     * @return array{days: list<array<string, mixed>>, totals: array<string, int>, failed: list<string>}
     */
    public static function month(Carbon $cursor, array $sources): array
    {
        $month = $cursor->copy()->startOfMonth()->toDateString();
        $failed = [];
        $byLayer = [];

        foreach (['agenda', 'offices', 'guards'] as $key) {
            $class = $sources[$key] ?? null;

            if ($class === null) {
                continue;
            }

            try {
                $page = new $class;
                $page->bootForUnifiedCalendar($month);
                $byLayer[$key] = collect($page->getCalendarDaysProperty())->keyBy('date')->all();
            } catch (Throwable $exception) {
                report($exception);
                Log::warning('Calendario TDG: no se pudo cargar una capa', ['layer' => $key, 'error' => $exception->getMessage()]);
                $failed[] = $key;
            }
        }

        $days = [];
        $totals = array_fill_keys(array_keys(self::layerDefinitions()), 0);
        $day = $cursor->copy()->startOfMonth()->startOfWeek(Carbon::MONDAY);
        $end = $cursor->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);

        while ($day->lessThanOrEqualTo($end)) {
            $date = $day->toDateString();
            $agendaDay = $byLayer['agenda'][$date] ?? null;
            $officesDay = $byLayer['offices'][$date] ?? null;
            $guardsDay = $byLayer['guards'][$date] ?? null;
            $isCurrentMonth = $day->isSameMonth($cursor);

            $layers = [
                self::LAYER_AGENDA => self::agendaLayer($agendaDay),
                self::LAYER_MARKETING => self::marketingLayer($agendaDay),
                self::LAYER_OFFICES => self::peopleLayer($officesDay, 'office_count'),
                self::LAYER_GUARDS => self::peopleLayer($guardsDay, 'guard_count'),
            ];

            if ($isCurrentMonth) {
                foreach ($layers as $key => $layer) {
                    $totals[$key] += $layer['count'] > 0 ? 1 : 0;
                }
            }

            $days[] = [
                'date' => $date,
                'day_number' => (int) $day->format('j'),
                'is_current_month' => $isCurrentMonth,
                'is_today' => $day->isToday(),
                'is_past' => $day->lt(now()->startOfDay()),
                'is_weekend' => $day->isWeekend(),
                'layers' => $layers,
            ];

            $day->addDay();
        }

        return ['days' => $days, 'totals' => $totals, 'failed' => $failed];
    }

    /**
     * Avisos del mes: días desde hoy sin guardia asignada y días con invitaciones de agenda por responder.
     * Una capa que no cargó no genera avisos (su conteo en cero no significa «vacío»).
     *
     * @param  list<array<string, mixed>>  $days  días de {@see month()}
     * @param  list<string>  $available  capas cargadas y visibles para el usuario
     * @return array{unguarded: list<string>, pending_days: list<string>, pending_total: int}
     */
    public static function alerts(array $days, array $available, string $today): array
    {
        $unguarded = [];
        $pendingDays = [];
        $pendingTotal = 0;

        foreach ($days as $day) {
            if (! ($day['is_current_month'] ?? false)) {
                continue;
            }

            if (in_array(self::LAYER_GUARDS, $available, true) && $day['date'] >= $today && (int) ($day['layers'][self::LAYER_GUARDS]['count'] ?? 0) === 0) {
                $unguarded[] = $day['date'];
            }

            $pending = in_array(self::LAYER_AGENDA, $available, true) ? (int) ($day['layers'][self::LAYER_AGENDA]['pending'] ?? 0) : 0;

            if ($pending > 0) {
                $pendingDays[] = $day['date'];
                $pendingTotal += $pending;
            }
        }

        return ['unguarded' => $unguarded, 'pending_days' => $pendingDays, 'pending_total' => $pendingTotal];
    }

    public static function isValidDate(mixed $date): bool
    {
        return is_string($date)
            && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1
            && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }

    /**
     * Calendario TDG del panel actual con ese día seleccionado, o null si el panel no lo tiene.
     * Se arma con el nombre de la ruta (nunca con una URL que venga del navegador).
     */
    public static function calendarUrl(string $date): ?string
    {
        $panel = \Filament\Facades\Filament::getCurrentPanel()?->getId();
        $route = 'filament.'.$panel.'.pages.calendario-tdg';

        if ($panel === null || ! \Illuminate\Support\Facades\Route::has($route) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }

        return route($route, ['mes' => substr($date, 0, 7), 'dia' => $date]);
    }

    /**
     * Píldoras de un día con solo las capas activas, en orden de prioridad.
     *
     * @param  array<string, mixed>  $day
     * @param  list<string>  $activeLayers
     * @return array{pills: list<array{layer: string, label: string}>, more: int}
     */
    public static function pills(array $day, array $activeLayers): array
    {
        $pills = [];

        foreach ([self::LAYER_AGENDA, self::LAYER_MARKETING, self::LAYER_GUARDS, self::LAYER_OFFICES] as $key) {
            if (! in_array($key, $activeLayers, true)) {
                continue;
            }

            $layer = $day['layers'][$key] ?? null;

            if (is_array($layer) && $layer['count'] > 0 && $layer['pill'] !== null) {
                $pills[] = ['layer' => $key, 'label' => $layer['pill']];
            }
        }

        return [
            'pills' => array_slice($pills, 0, self::PILLS_PER_DAY),
            'more' => max(0, count($pills) - self::PILLS_PER_DAY),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $day
     * @return array{count: int, pill: ?string, pending: int, items: list<string>, people: list<array{name: string, initials: string, avatar_url: ?string, detail: string}>}
     */
    private static function agendaLayer(?array $day): array
    {
        $count = (int) ($day['activity_count'] ?? 0);
        $items = array_values(array_filter([
            self::clean($day['task_primary'] ?? null),
            self::clean($day['task_secondary'] ?? null),
        ]));

        return [
            'count' => $count,
            'pill' => $count === 0 ? null : ($count === 1 ? ($items[0] ?? '1 actividad') : $count.' actividades'),
            'pending' => (int) ($day['pending_invitation_count'] ?? 0),
            'items' => $items,
            'people' => self::people($day['avatars'] ?? [], fn (array $avatar): string => match ($avatar['status'] ?? null) {
                'ACCEPTED' => 'Aceptó',
                'REJECTED' => 'Rechazó',
                'PENDING' => 'Pendiente',
                default => '',
            }),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $day
     * @return array{count: int, pill: ?string, pending: int, items: list<string>, people: list<array<string, mixed>>}
     */
    private static function marketingLayer(?array $day): array
    {
        $labels = CorporateAgendaSocialPlatform::options();
        $items = [];

        foreach (is_array($day['social_badges'] ?? null) ? $day['social_badges'] : [] as $badge) {
            $platform = (string) ($badge['platform'] ?? '');
            $media = (int) ($badge['media_count'] ?? 0);

            if ($platform !== '') {
                $items[] = ($labels[$platform] ?? ucfirst($platform)).($media > 0 ? ' · '.$media.' '.($media === 1 ? 'archivo' : 'archivos') : '');
            }
        }

        $count = count($items);

        return [
            'count' => $count,
            'pill' => $count === 0 ? null : 'Publicación: '.implode(', ', array_map(fn (string $item): string => strtok($item, ' ·') ?: $item, $items)),
            'pending' => 0,
            'items' => $items,
            'people' => [],
        ];
    }

    /**
     * Oficinas y guardias: cuántas personas y dónde está cada una.
     *
     * @param  array<string, mixed>|null  $day
     * @return array{count: int, pill: ?string, pending: int, items: list<string>, people: list<array<string, mixed>>}
     */
    private static function peopleLayer(?array $day, string $countKey): array
    {
        $people = self::people($day['avatars'] ?? [], fn (array $avatar): string => implode(', ', array_map('strval', (array) ($avatar['activity_titles'] ?? []))));
        $count = max((int) ($day[$countKey] ?? 0), count($people));
        $isGuard = $countKey === 'guard_count';

        $pill = null;

        if ($count > 0) {
            $pill = $isGuard
                ? 'Guardia · '.($count === 1 ? self::shortName($people[0]['name'] ?? '') : $count.' personas')
                : 'Oficinas · '.$count.' '.($count === 1 ? 'persona' : 'personas');
        }

        return ['count' => $count, 'pill' => $pill, 'pending' => 0, 'items' => [], 'people' => $people];
    }

    /**
     * @param  mixed  $avatars
     * @param  callable(array<string, mixed>): string  $detail
     * @return list<array{name: string, initials: string, avatar_url: ?string, detail: string}>
     */
    private static function people(mixed $avatars, callable $detail): array
    {
        $out = [];

        foreach (is_array($avatars) ? $avatars : [] as $avatar) {
            if (! is_array($avatar) || blank($avatar['name'] ?? null)) {
                continue;
            }

            $out[] = [
                'name' => trim((string) $avatar['name']),
                'initials' => (string) ($avatar['initials'] ?? ''),
                'avatar_url' => filled($avatar['avatar_url'] ?? null) ? (string) $avatar['avatar_url'] : null,
                'detail' => $detail($avatar),
            ];
        }

        return $out;
    }

    private static function clean(mixed $text): ?string
    {
        $text = trim((string) preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}]/u', '', (string) $text));

        return $text === '' ? null : $text;
    }

    private static function shortName(string $name): string
    {
        $parts = preg_split('/\s+/', mb_convert_case(trim($name), MB_CASE_TITLE)) ?: [];

        return count($parts) >= 2 ? mb_substr($parts[0], 0, 1).'. '.$parts[count($parts) - (count($parts) >= 4 ? 2 : 1)] : ($parts[0] ?? '');
    }
}
