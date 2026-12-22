<?php

declare(strict_types=1);

namespace App\Filament\Business\Pages;

use Carbon\Carbon;

use App\Filament\Business\Pages\Concerns\InteractsWithCorporateCalendarShell;
use App\Filament\Business\Pages\Concerns\InteractsWithTdgHybridCalendar;
use App\Filament\Concerns\AuthorizesDepartmentNavigation;
use App\Support\Filament\SharedNavigationGroups;
use App\Support\TdgCalendar\TdgUnifiedCalendar;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class CalendariosTdg extends Page
{
    use AuthorizesDepartmentNavigation;
    use InteractsWithCorporateCalendarShell;
    use InteractsWithTdgHybridCalendar {
        InteractsWithTdgHybridCalendar::calendarDayInteractionsEnabled insteadof InteractsWithCorporateCalendarShell;
        InteractsWithTdgHybridCalendar::getCalendarDaysProperty insteadof InteractsWithCorporateCalendarShell;
        InteractsWithTdgHybridCalendar::getCurrentWeekDaysProperty insteadof InteractsWithCorporateCalendarShell;
        InteractsWithTdgHybridCalendar::closeDayModal as private closeTdgDayModal;
    }

    /** Abierto desde Calendario TDG: al cerrar el editor se vuelve allá. */
    public bool $returnToUnifiedCalendar = false;

    /** Incrustado en Calendario TDG: solo se dibuja la ventana del día, encima del almanaque. */
    public bool $embedded = false;

    public function render(): \Illuminate\Contracts\View\View
    {
        return $this->embedded
            ? view('filament.business.pages.calendarios-tdg-embedded')
            : parent::render();
    }

    /**
     * «Gestionar este día» del Calendario TDG: abre aquí el editor de esta capa, sin salir del almanaque.
     */
    #[\Livewire\Attributes\On('tdgc-open-day')]
    public function openFromUnifiedCalendar(string $layer, string $date): void
    {
        if (! $this->embedded || ! in_array($layer, $this->tdgCalendarWorkspaces(), true) || ! TdgUnifiedCalendar::isValidDate($date)) {
            return;
        }

        $this->openDayModal($date, $layer);
    }

    protected static ?string $navigationLabel = 'Guardia Oficinas';

    protected static ?string $title = 'Guardia Oficinas';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendar;

    /** Lo heredan las subclases de otros paneles. */
    protected static string|UnitEnum|null $navigationGroup = SharedNavigationGroups::USER;

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.business.pages.calendarios-tdg';

    public function mount(): void
    {
        $this->mountCorporateCalendarShell();
        $this->mountTdgHybridCalendar();
        $this->openFromUnifiedCalendarLink();
    }

    /**
     * Arranque para leer el mes desde Calendario TDG ({@see \App\Support\TdgCalendar\TdgUnifiedCalendar}),
     * sin abrir editores ni leer la URL.
     */
    public function bootForUnifiedCalendar(string $month): void
    {
        $this->mountCorporateCalendarShell();
        $this->mountTdgHybridCalendar();
        $this->cursorMonth = $month;
    }

    /**
     * Ya no va en el menú (tampoco Guardias Operaciones, que hereda): se entra desde «Calendario TDG».
     */
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    /**
     * Enlace desde Calendario TDG: `?dia=AAAA-MM-DD&capa=offices|guards` abre el editor de ese día.
     */
    private function openFromUnifiedCalendarLink(): void
    {
        $day = request()->query('dia');

        if (! is_string($day) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1 || ! checkdate((int) substr($day, 5, 2), (int) substr($day, 8, 2), (int) substr($day, 0, 4))) {
            return;
        }

        $date = Carbon::parse($day);
        $this->cursorMonth = $date->copy()->startOfMonth()->toDateString();
        $this->openDayModal($date->toDateString(), (string) request()->query('capa', $this->tdgCalendarWorkspaces()[0]));
        $this->returnToUnifiedCalendar = $this->isDayModalOpen;
    }

    public function closeDayModal(): void
    {
        if ($this->embedded) {
            $date = $this->selectedDate;
            $this->closeTdgDayModal();
            $this->dispatch('tdgc-refresh', date: $date);

            return;
        }

        if ($this->returnToUnifiedCalendar && ($url = TdgUnifiedCalendar::calendarUrl($this->selectedDate)) !== null) {
            $this->isDayModalOpen = false;
            $this->redirect($url, navigate: true);

            return;
        }

        $this->closeTdgDayModal();
    }

    public function corporateCalendarHeading(): string
    {
        return 'Guardia Oficinas';
    }

    /**
     * @return list<'offices'>
     */
    public function tdgCalendarWorkspaces(): array
    {
        return ['offices'];
    }
}
