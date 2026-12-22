<?php

declare(strict_types=1);

it('registra la agenda corporativa en el panel business con UI compatible light y dark', function (): void {
    $pagePath = dirname(__DIR__, 2).'/app/Filament/Business/Pages/AgendaCorporativa.php';
    $viewPath = dirname(__DIR__, 2).'/resources/views/filament/business/pages/agenda-corporativa.blade.php';
    $shellPath = dirname(__DIR__, 2).'/resources/views/filament/business/pages/partials/corporate-calendar-shell.blade.php';

    expect(file_exists($pagePath))->toBeTrue()
        ->and(file_exists($viewPath))->toBeTrue()
        ->and(file_exists($shellPath))->toBeTrue();

    $pageContents = file_get_contents($pagePath);
    // El editor del día vive en un parcial desde que se incrusta en Calendario TDG.
    $viewContents = file_get_contents($viewPath).file_get_contents(dirname(__DIR__, 2).'/resources/views/filament/business/pages/partials/agenda-corporativa-activity-modal.blade.php');
    $shellContents = file_get_contents($shellPath);

    expect($pageContents)
        ->toContain('namespace App\\Filament\\Business\\Pages;')
        ->toContain("protected static ?string \$navigationLabel = 'Agenda Corporativa';")
        ->toContain("protected string \$view = 'filament.business.pages.agenda-corporativa';")
        ->toContain('public function previousMonth(): void')
        ->toContain('public function nextMonth(): void')
        ->toContain('public function goToday(): void')
        ->toContain('corporateCalendarHeading(): string')
        ->toContain('shouldShowCorporateAgendaFilters(): bool')
        ->toContain('corporateAgendaFilterDepartment')
        ->toContain('getDepartmentOptionsProperty')
        ->toContain('CorporateAgendaDepartment')
        ->toContain('clearCorporateAgendaFilters')
        ->toContain('calendarVisibleActivitiesBetween')
        ->toContain('getNavigationBadge')
        ->toContain('has_pending_invitation')
        ->toContain('fi-agenda-corporativa-nav-item--has-pending-badge');

    expect($viewContents)->toContain('corporate-calendar-shell');

    expect($shellContents)
        ->toContain('wire:click="previousMonth"')
        ->toContain('wire:click="goToday"')
        ->toContain('wire:click="nextMonth"')
        ->toContain('corporate-agenda-header-filters')
        ->toContain('shouldShowCorporateAgendaFilters')
        ->toContain("\$day['is_past_date']")
        ->toContain('dark:border-white/10')
        ->toContain('dark:bg-slate-900/70');
});
