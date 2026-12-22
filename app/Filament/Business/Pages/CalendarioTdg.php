<?php

declare(strict_types=1);

namespace App\Filament\Business\Pages;

use App\Support\Filament\SharedNavigationGroups;
use App\Support\TdgCalendar\TdgUnifiedCalendar;
use BackedEnum;
use Carbon\Carbon;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Throwable;
use UnitEnum;

/**
 * Calendario TDG (almanaque): Agenda Corporativa, Marketing, Guardia Oficinas y Guardias Operaciones
 * en un solo mes con capas. Los datos salen de las pantallas de origen ({@see TdgUnifiedCalendar}),
 * y cada capa solo aparece si el usuario puede abrir su pantalla. Elegir día, prender capas y ver el
 * detalle ocurre en el navegador; solo cambiar de mes consulta al servidor. La gestión abre el editor
 * de ese día en su pantalla de origen (mismos permisos, réplica, avisos y PDF de siempre).
 */
class CalendarioTdg extends Page
{
    protected static ?string $navigationLabel = 'Calendario TDG';

    protected static ?string $title = 'Calendario TDG';

    protected static ?string $slug = 'calendario-tdg';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = SharedNavigationGroups::USER;

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.business.pages.calendario-tdg';

    /** @var class-string<AgendaCorporativa> */
    protected static string $agendaPage = AgendaCorporativa::class;

    /** @var class-string<CalendariosTdg> */
    protected static string $officesPage = CalendariosTdg::class;

    /** @var class-string<GuardiasOperaciones> */
    protected static string $guardsPage = GuardiasOperaciones::class;

    public string $cursorMonth = '';

    /** Día a dejar seleccionado al volver de un editor (`?dia=` o al cerrar un editor incrustado). */
    public ?string $focusDate = null;

    /** Sube al cerrar un editor: el almanaque se vuelve a dibujar con los datos nuevos. */
    public int $refreshTick = 0;

    public static function canAccess(): bool
    {
        return Auth::check() && static::sourcePages() !== [];
    }

    public static function getNavigationBadge(): ?string
    {
        return static::canOpen(static::$agendaPage) ? static::$agendaPage::getNavigationBadge() : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return static::canOpen(static::$agendaPage) ? static::$agendaPage::getNavigationBadgeColor() : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return static::getNavigationBadge() !== null ? 'Invitaciones de agenda pendientes' : null;
    }

    /**
     * Pantallas de origen que este usuario puede abrir.
     *
     * @return array{agenda?: class-string, offices?: class-string, guards?: class-string}
     */
    public static function sourcePages(): array
    {
        return array_filter([
            'agenda' => static::canOpen(static::$agendaPage) ? static::$agendaPage : null,
            'offices' => static::canOpen(static::$officesPage) ? static::$officesPage : null,
            'guards' => static::canOpen(static::$guardsPage) ? static::$guardsPage : null,
        ]);
    }

    public function mount(): void
    {
        $month = request()->query('mes');
        $this->cursorMonth = is_string($month) && preg_match('/^\d{4}-\d{2}$/', $month) === 1
            ? Carbon::createFromFormat('Y-m-d', $month.'-01')->toDateString()
            : now()->startOfMonth()->toDateString();

        $day = request()->query('dia');

        if (is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 && checkdate((int) substr($day, 5, 2), (int) substr($day, 8, 2), (int) substr($day, 0, 4))) {
            $this->focusDate = $day;
            $this->cursorMonth = Carbon::parse($day)->startOfMonth()->toDateString();
        }
    }

    /**
     * Un editor incrustado se cerró: se recargan los datos del mes y se deja ese día seleccionado.
     */
    #[On('tdgc-refresh')]
    public function refreshFromEditor(?string $date = null): void
    {
        if (TdgUnifiedCalendar::isValidDate($date)) {
            $this->focusDate = $date;
            $this->cursorMonth = Carbon::parse($date)->startOfMonth()->toDateString();
        }

        $this->refreshTick++;
        unset($this->calendar);
    }

    /**
     * Editores incrustados (uno por capa a la que el usuario tiene acceso), en el orden de la vista.
     *
     * @return array<string, class-string>
     */
    public function embeddedEditors(): array
    {
        return static::sourcePages();
    }

    public function previousMonth(): void
    {
        $this->cursorMonth = $this->cursor()->subMonth()->toDateString();
    }

    public function nextMonth(): void
    {
        $this->cursorMonth = $this->cursor()->addMonth()->toDateString();
    }

    public function goToday(): void
    {
        $this->cursorMonth = now()->startOfMonth()->toDateString();
    }

    public function goToMonth(int $year, int $month): void
    {
        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            return;
        }

        $this->cursorMonth = Carbon::create($year, $month, 1)->toDateString();
    }

    public function getMonthLabelProperty(): string
    {
        return mb_convert_case((string) $this->cursor()->translatedFormat('F Y'), MB_CASE_TITLE);
    }

    /**
     * Todo lo que el navegador necesita para el mes: días, capas disponibles y enlaces de gestión.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function calendar(): array
    {
        $sources = static::sourcePages();
        $month = TdgUnifiedCalendar::month($this->cursor(), $sources);
        $definitions = TdgUnifiedCalendar::layerDefinitions();
        $available = [];

        foreach ($definitions as $key => $definition) {
            $source = $key === TdgUnifiedCalendar::LAYER_MARKETING ? 'agenda' : $key;

            if (isset($sources[$source])) {
                $available[] = [
                    'key' => $key,
                    'label' => $definition['label'],
                    'short' => $definition['short'],
                    'total' => $month['totals'][$key] ?? 0,
                    'failed' => in_array($source, $month['failed'], true),
                ];
            }
        }

        $loaded = array_column(array_filter($available, fn (array $layer): bool => ! $layer['failed']), 'key');

        return [
            'month' => $this->cursor()->format('Y-m'),
            'year' => (int) $this->cursor()->format('Y'),
            'month_number' => (int) $this->cursor()->format('n'),
            'today' => now()->toDateString(),
            'alerts' => TdgUnifiedCalendar::alerts($month['days'], $loaded, now()->toDateString()),
            'focus' => $this->focusDate !== null && str_starts_with($this->focusDate, $this->cursor()->format('Y-m')) ? $this->focusDate : null,
            'days' => $month['days'],
            'layers' => $available,
            'links' => [
                'agenda' => isset($sources['agenda']) ? $sources['agenda']::getUrl() : null,
                'offices' => isset($sources['offices']) ? $sources['offices']::getUrl() : null,
                'guards' => isset($sources['guards']) ? $sources['guards']::getUrl() : null,
            ],
        ];
    }

    /**
     * Enlaces a las pantallas completas, para lo que no está en el editor del día (PDF del mes).
     *
     * @return list<array{label: string, url: string}>
     */
    public function headerLinks(): array
    {
        $sources = static::sourcePages();
        $links = [];

        if (isset($sources['guards'])) {
            $links[] = ['label' => 'PDF de guardias', 'url' => $sources['guards']::getUrl()];
        }

        if (isset($sources['offices'])) {
            $links[] = ['label' => 'PDF de oficinas', 'url' => $sources['offices']::getUrl()];
        }

        return $links;
    }

    private function cursor(): Carbon
    {
        try {
            return Carbon::parse($this->cursorMonth ?: now()->toDateString())->startOfMonth();
        } catch (Throwable) {
            return now()->startOfMonth();
        }
    }

    /**
     * @param  class-string  $page
     */
    private static function canOpen(string $page): bool
    {
        try {
            return $page::canAccess();
        } catch (Throwable) {
            return false;
        }
    }
}
