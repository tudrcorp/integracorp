@props([
    /** @var list<string> Grupos fuera del acordeón: abiertos al iniciar sesión y no se cierran al abrir otro. */
    'alwaysOpenGroupLabels' => [\App\Support\Filament\SharedNavigationGroups::USER],
])

@php
    /*
     * Menú lateral en acordeón, igual en todos los paneles:
     * - Al iniciar sesión todos los grupos arrancan cerrados (salvo los de `alwaysOpenGroupLabels`).
     *   Laravel cambia el identificador de sesión en cada inicio de sesión: aquí solo viaja una huella
     *   de ese identificador, nunca el valor.
     * - Dentro de la misma sesión se respeta el grupo que el usuario dejó abierto al cambiar de página.
     * - Al abrir un grupo se cierra el que estaba abierto; un clic sobre el abierto lo cierra.
     * Filament guarda los grupos cerrados de todos los paneles en una sola lista (`collapsedGroups`),
     * así que cada panel solo reemplaza sus propios grupos.
     */
    $sessionFingerprint = substr(hash('sha256', session()->getId().'|sidebar-navigation'), 0, 20);
    $panelId = filament()->getCurrentPanel()?->getId() ?? 'panel';
@endphp

<script>
    (() => {
        const sessionFingerprint = @js($sessionFingerprint);
        const sessionStorageKey = @js('navigationAccordionSession.'.$panelId);
        const alwaysOpenGroupLabels = @js(array_values($alwaysOpenGroupLabels));
        const groupSelector = '.fi-main-sidebar .fi-sidebar-group[data-group-label]';
        const isAccordionGroup = (label) => ! alwaysOpenGroupLabels.includes(label);

        const storageGet = (key) => {
            try {
                return localStorage.getItem(key);
            } catch (error) {
                return null;
            }
        };

        const storageSet = (key, value) => {
            try {
                localStorage.setItem(key, value);
            } catch (error) {
                // Sin almacenamiento (modo privado o bloqueado): el menú funciona igual en la página.
            }
        };

        const panelGroupLabels = () => Array.from(document.querySelectorAll(groupSelector))
            .map((element) => element.dataset.groupLabel)
            .filter(Boolean);

        const storedCollapsedGroups = () => {
            try {
                const parsed = JSON.parse(storageGet('collapsedGroups') ?? 'null');

                return Array.isArray(parsed) ? parsed : [];
            } catch (error) {
                return [];
            }
        };

        /**
         * Grupos cerrados de otros paneles + los de este panel que deben quedar cerrados.
         */
        const mergeCollapsedGroups = (current, panelLabels, collapsedInPanel) => [
            ...current.filter((label) => ! panelLabels.includes(label)),
            ...collapsedInPanel,
        ];

        const paintGroups = (collapsed) => {
            document.querySelectorAll(groupSelector).forEach((group) => {
                const items = group.querySelector('.fi-sidebar-group-items');
                const isCollapsed = collapsed.includes(group.dataset.groupLabel);

                group.classList.toggle('fi-collapsed', isCollapsed);

                if (items) {
                    items.style.display = isCollapsed ? 'none' : '';
                }
            });
        };

        const applyCollapsedGroups = (collapsed) => {
            storageSet('collapsedGroups', JSON.stringify(collapsed));

            const sidebar = window.Alpine?.store?.('sidebar');

            if (sidebar) {
                sidebar.collapsedGroups = collapsed;
            }
        };

        /**
         * Sesión nueva en este panel: todo cerrado menos los grupos siempre abiertos.
         * Misma sesión: se respeta lo que el usuario dejó abierto o cerrado.
         */
        const syncWithSession = () => {
            const panelLabels = panelGroupLabels();

            if (panelLabels.length === 0) {
                return;
            }

            const current = storedCollapsedGroups();
            const isNewSession = storageGet(sessionStorageKey) !== sessionFingerprint;

            if (! isNewSession) {
                return;
            }

            const collapsed = mergeCollapsedGroups(current, panelLabels, panelLabels.filter(isAccordionGroup));

            storageSet(sessionStorageKey, sessionFingerprint);
            paintGroups(collapsed);
            applyCollapsedGroups(collapsed);
        };

        const patchSidebarAccordion = () => {
            const sidebar = window.Alpine?.store?.('sidebar');

            if (! sidebar || sidebar.__navigationAccordionPatched) {
                return;
            }

            sidebar.__navigationAccordionPatched = true;

            const collapsed = storedCollapsedGroups();

            if (! Array.isArray(sidebar.collapsedGroups) || JSON.stringify(sidebar.collapsedGroups) !== JSON.stringify(collapsed)) {
                sidebar.collapsedGroups = collapsed;
            }

            sidebar.toggleCollapsedGroup = function (group) {
                const current = Array.isArray(this.collapsedGroups) ? this.collapsedGroups : [];

                if (! isAccordionGroup(group)) {
                    this.collapsedGroups = current.includes(group)
                        ? current.filter((label) => label !== group)
                        : current.concat(group);

                    return;
                }

                if (current.includes(group)) {
                    const panelLabels = panelGroupLabels();

                    this.collapsedGroups = mergeCollapsedGroups(
                        current,
                        panelLabels,
                        panelLabels.filter((label) => label !== group && isAccordionGroup(label)),
                    );

                    return;
                }

                this.collapsedGroups = current.concat(group);
            };
        };

        syncWithSession();

        document.addEventListener('alpine:init', patchSidebarAccordion);
        document.addEventListener('alpine:initialized', patchSidebarAccordion);
        document.addEventListener('livewire:navigated', patchSidebarAccordion);

        if (window.Alpine?.store?.('sidebar')) {
            patchSidebarAccordion();
        }
    })();
</script>
