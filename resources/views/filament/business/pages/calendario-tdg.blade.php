@php
    $calendar = $this->calendar;
    $headerLinks = $this->headerLinks();
@endphp
<x-filament-panels::page>
<div
    class="tdgc"
    wire:key="tdgc-{{ $calendar['month'] }}-{{ $this->refreshTick }}"
    @keydown.window="onKey($event)"
    x-data="{
        cal: @js($calendar),
        monthNames: ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'],
        order: ['agenda', 'marketing', 'guards', 'offices'],
        active: [],
        selected: null,
        tab: null,
        q: '',
        view: 'month',
        yearOpen: false,
        pickerYear: null,
        pdfOpen: false,
        init() {
            const keys = this.cal.layers.map((l) => l.key);
            let saved = null;
            try { saved = JSON.parse(localStorage.getItem('tdgc-layers') || 'null'); } catch (e) { saved = null; }
            this.active = Array.isArray(saved) ? saved.filter((k) => keys.includes(k)) : keys;
            if (this.active.length === 0) { this.active = keys; }
            try { this.view = localStorage.getItem('tdgc-view') === 'list' ? 'list' : 'month'; } catch (e) { this.view = 'month'; }
            this.pickerYear = this.cal.year;
            const inMonth = this.cal.days.filter((d) => d.is_current_month);
            const focus = inMonth.find((d) => d.date === this.cal.focus);
            const today = inMonth.find((d) => d.date === this.cal.today);
            this.selected = (focus || today || inMonth[0] || this.cal.days[0]).date;
            this.tab = this.firstTabWithData() || this.active[0] || keys[0] || null;
        },
        isOn(key) { return this.active.includes(key); },
        toggle(key) {
            this.active = this.isOn(key) ? this.active.filter((k) => k !== key) : [...this.active, key];
            if (this.active.length === 0) { this.active = [key]; }
            try { localStorage.setItem('tdgc-layers', JSON.stringify(this.active)); } catch (e) {}
            if (! this.isOn(this.tab)) { this.tab = this.firstTabWithData() || this.active[0]; }
        },
        setView(v) { this.view = v; try { localStorage.setItem('tdgc-view', v); } catch (e) {} },
        has(day, key) { return this.isOn(key) && day.layers[key] && day.layers[key].count > 0; },
        eventPills(day) {
            return ['agenda', 'marketing'].filter((k) => this.has(day, k) && day.layers[k].pill).map((k) => ({ key: k, label: day.layers[k].pill }));
        },
        allPills(day) {
            return this.order.filter((k) => this.has(day, k) && day.layers[k].pill).map((k) => ({ key: k, label: day.layers[k].pill }));
        },
        dots(day) { return this.order.filter((k) => this.has(day, k)); },
        guards(day) { return this.has(day, 'guards') ? day.layers.guards.people : []; },
        isUnguarded(day) { return this.isOn('guards') && this.cal.alerts.unguarded.includes(day.date); },
        shortName(name) {
            const p = (name || '').trim().split(/\s+/);
            if (p.length < 2) { return p[0] || ''; }
            const last = p[p.length - (p.length >= 4 ? 2 : 1)];
            return p[0].charAt(0).toUpperCase() + '. ' + last.charAt(0).toUpperCase() + last.slice(1).toLowerCase();
        },
        norm(t) { return (t || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim(); },
        get query() { return this.norm(this.q); },
        matches(day) {
            if (this.query === '') { return true; }
            return this.order.some((k) => this.isOn(k) && day.layers[k] && day.layers[k].people.some((p) => this.norm(p.name).includes(this.query)));
        },
        get matchCount() { return this.cal.days.filter((d) => d.is_current_month && this.matches(d)).length; },
        get listDays() {
            return this.cal.days.filter((d) => d.is_current_month && this.allPills(d).length > 0 && this.matches(d));
        },
        get day() { return this.cal.days.find((d) => d.date === this.selected) || this.cal.days[0]; },
        pick(date, tab) {
            this.selected = date;
            const t = tab && this.isOn(tab) ? tab : this.firstTabWithData();
            if (t) { this.tab = t; }
        },
        shift(step) {
            const i = this.cal.days.findIndex((d) => d.date === this.selected);
            const next = this.cal.days[i + step];
            if (next) { this.pick(next.date, this.tab); }
        },
        firstTabWithData() {
            const d = this.cal.days.find((x) => x.date === this.selected);
            if (! d) { return null; }
            return this.order.find((k) => this.has(d, k)) || null;
        },
        layerLabel(key) { const l = this.cal.layers.find((x) => x.key === key); return l ? l.label : ''; },
        date(value, opts) { return new Date(value + 'T12:00:00').toLocaleDateString('es-VE', opts); },
        dayTitle() { const t = this.date(this.selected, { weekday: 'long', day: 'numeric', month: 'long' }); return t.charAt(0).toUpperCase() + t.slice(1); },
        daySubtitle() {
            const d = this.day;
            if (d.is_today) { return 'Hoy'; }
            if (d.is_past) { return 'Día pasado'; }
            return d.is_weekend ? 'Fin de semana' : 'Día hábil';
        },
        dateList(dates) {
            const shown = dates.slice(0, 4).map((x) => this.date(x, { weekday: 'short', day: 'numeric' }).replace('.', ''));
            const rest = dates.length - shown.length;
            return shown.join(', ') + (rest > 0 ? ' y ' + rest + ' más' : '');
        },
        officeGroups() {
            const groups = {};
            (this.day.layers.offices ? this.day.layers.offices.people : []).forEach((p) => {
                const places = (p.detail || '').split(',').map((x) => x.trim()).filter(Boolean);
                (places.length ? places : ['Sin sede indicada']).forEach((place) => { (groups[place] = groups[place] || []).push(p); });
            });
            return Object.keys(groups).sort().map((place) => ({ place, people: groups[place] }));
        },
        canManage(key) {
            const source = key === 'marketing' ? 'agenda' : key;
            if (! this.cal.links[source]) { return false; }
            return ! ((key === 'agenda' || key === 'marketing') && this.day.is_past);
        },
        manageLabel(key) {
            const empty = ! (this.day.layers[key] && this.day.layers[key].count > 0);
            return { agenda: 'Gestionar agenda del día', marketing: 'Gestionar publicaciones', guards: empty ? 'Asignar guardia' : 'Gestionar guardia', offices: empty ? 'Asignar oficinas' : 'Gestionar oficinas' }[key] || 'Gestionar este día';
        },
        emptyHint(key) {
            if ((key === 'agenda' || key === 'marketing') && this.day.is_past) { return 'Este día ya pasó.'; }
            if (key === 'guards' && this.isUnguarded(this.day)) { return 'Día sin cubrir: asigne la guardia con el botón de abajo.'; }
            return this.canManage(key) ? 'Puede agregarlo con el botón de abajo.' : '';
        },
        manage(key, date) {
            this.$wire.dispatch('tdgc-open-day', { layer: key, date: date || this.selected });
        },
        goMonth(month) { this.yearOpen = false; this.$wire.goToMonth(this.pickerYear, month); },
        goToday() {
            const today = this.cal.days.find((d) => d.date === this.cal.today && d.is_current_month);
            if (today) { this.pick(today.date); } else { this.$wire.goToday(); }
        },
        editorOpen() {
            return Array.from(document.querySelectorAll('.tdgc-editors .fixed.inset-0')).some((el) => getComputedStyle(el).display !== 'none')
                || document.querySelector('.fi-modal.fi-modal-open') !== null;
        },
        onKey(e) {
            if (e.key === 'Escape') { this.yearOpen = false; this.pdfOpen = false; return; }
            if (e.defaultPrevented || e.metaKey || e.ctrlKey || e.altKey) { return; }
            const t = e.target;
            if (t && (t.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName))) { return; }
            if (this.editorOpen()) { return; }
            if (e.key === 'ArrowLeft') { e.preventDefault(); this.shift(-1); }
            else if (e.key === 'ArrowRight') { e.preventDefault(); this.shift(1); }
            else if (e.key === 't' || e.key === 'T') { this.goToday(); }
            else if ((e.key === 'n' || e.key === 'N') && this.cal.links.agenda) { this.manage('agenda', this.cal.today); }
        },
    }"
>
    <div class="tdgc-head">
        <div class="tdgc-head-actions">
            <template x-if="cal.links.agenda">
                <button type="button" class="tdgc-btn tdgc-btn--primary" @click="manage('agenda', cal.today)">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                    Nueva actividad
                </button>
            </template>
            <template x-if="cal.links.guards">
                <button type="button" class="tdgc-btn" @click="manage('guards')">
                    <svg viewBox="0 0 24 24" aria-hidden="true" class="tdgc-ico--guards"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6z"/></svg>
                    Asignar guardia
                </button>
            </template>
            <template x-if="cal.links.offices">
                <button type="button" class="tdgc-btn" @click="manage('offices')">
                    <svg viewBox="0 0 24 24" aria-hidden="true" class="tdgc-ico--offices"><path d="M4 21V5l8-2v18M12 8h8v13M8 8v.01M8 12v.01M8 16v.01M16 12v.01M16 16v.01"/></svg>
                    Asignar oficinas
                </button>
            </template>
            @if ($headerLinks !== [])
                <div class="tdgc-pop-wrap" @click.outside="pdfOpen = false">
                    <button type="button" class="tdgc-btn" @click="pdfOpen = ! pdfOpen; yearOpen = false" :aria-expanded="pdfOpen.toString()">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg>
                        PDF del mes
                        <svg viewBox="0 0 24 24" aria-hidden="true" class="tdgc-ico--sm"><path d="M6 9l6 6 6-6"/></svg>
                    </button>
                    <div class="tdgc-pop tdgc-pop--right" x-show="pdfOpen" x-cloak x-transition.opacity>
                        @foreach ($headerLinks as $link)
                            <a href="{{ $link['url'] }}" wire:navigate class="tdgc-pop-link">{{ $link['label'] }}</a>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>
    </div>

    <section class="tdgc-toolbar" aria-label="Controles del calendario">
        <div class="tdgc-nav">
            <button type="button" class="tdgc-btn tdgc-btn--icon" wire:click="previousMonth" aria-label="Mes anterior">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
            </button>
            <div class="tdgc-pop-wrap" @click.outside="yearOpen = false">
                <button type="button" class="tdgc-month" @click="yearOpen = ! yearOpen; pdfOpen = false; pickerYear = cal.year" :aria-expanded="yearOpen.toString()" aria-label="Elegir mes">
                    <span>{{ $this->monthLabel }}</span>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
                </button>
                <div class="tdgc-pop tdgc-pop--year" x-show="yearOpen" x-cloak x-transition.opacity>
                    <div class="tdgc-year">
                        <button type="button" class="tdgc-btn tdgc-btn--icon tdgc-btn--sm" @click="pickerYear = Math.max(2000, pickerYear - 1)" aria-label="Año anterior">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
                        </button>
                        <strong x-text="pickerYear"></strong>
                        <button type="button" class="tdgc-btn tdgc-btn--icon tdgc-btn--sm" @click="pickerYear = Math.min(2100, pickerYear + 1)" aria-label="Año siguiente">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                        </button>
                    </div>
                    <div class="tdgc-months">
                        <template x-for="(name, index) in monthNames" :key="name">
                            <button
                                type="button"
                                class="tdgc-month-btn"
                                :class="{ 'is-current': pickerYear === cal.year && index + 1 === cal.month_number }"
                                @click="goMonth(index + 1)"
                                x-text="name"
                            ></button>
                        </template>
                    </div>
                </div>
            </div>
            <button type="button" class="tdgc-btn tdgc-btn--icon" wire:click="nextMonth" aria-label="Mes siguiente">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
            </button>
            <button type="button" class="tdgc-btn" @click="goToday()">Hoy</button>
            <span class="tdgc-loading" wire:loading wire:target="previousMonth,nextMonth,goToday,goToMonth">Cargando…</span>
        </div>

        <div class="tdgc-chips" role="group" aria-label="Capas visibles">
            <template x-for="layer in cal.layers" :key="layer.key">
                <button
                    type="button"
                    class="tdgc-chip"
                    :class="'tdgc-chip--' + layer.key + (isOn(layer.key) ? ' is-on' : '')"
                    :aria-pressed="isOn(layer.key).toString()"
                    @click="toggle(layer.key)"
                    :title="layer.failed ? 'Esta capa no se pudo cargar. Intente de nuevo en un momento.' : 'Mostrar u ocultar ' + layer.label"
                >
                    <span class="tdgc-dot"></span>
                    <span x-text="layer.short"></span>
                    <span class="tdgc-chip-count" x-text="layer.failed ? '!' : layer.total"></span>
                </button>
            </template>
        </div>

        <div class="tdgc-tools">
            <label class="tdgc-search">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <span class="tdgc-sr">Buscar persona</span>
                <input type="search" x-model.debounce.250ms="q" placeholder="Buscar persona…" autocomplete="off">
            </label>
            <div class="tdgc-seg" role="tablist" aria-label="Vista">
                <button type="button" role="tab" class="tdgc-seg-btn" :class="{ 'is-active': view === 'month' }" :aria-selected="(view === 'month').toString()" @click="setView('month')">Mes</button>
                <button type="button" role="tab" class="tdgc-seg-btn" :class="{ 'is-active': view === 'list' }" :aria-selected="(view === 'list').toString()" @click="setView('list')">Lista</button>
            </div>
        </div>
    </section>

    <div class="tdgc-alerts" x-show="(isOn('guards') && cal.alerts.unguarded.length > 0) || (isOn('agenda') && cal.alerts.pending_total > 0)">
        <div class="tdgc-alert tdgc-alert--warn" role="status" x-show="isOn('guards') && cal.alerts.unguarded.length > 0">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6z"/><path d="M12 9v4M12 16v.01"/></svg>
            <span class="tdgc-alert-text">
                <strong x-text="cal.alerts.unguarded.length === 1 ? '1 día sin guardia' : cal.alerts.unguarded.length + ' días sin guardia'"></strong>
                <span x-text="': ' + dateList(cal.alerts.unguarded)"></span>
            </span>
            <template x-if="cal.links.guards">
                <button type="button" class="tdgc-btn tdgc-btn--ghost" @click="pick(cal.alerts.unguarded[0], 'guards'); manage('guards', cal.alerts.unguarded[0])">Asignar</button>
            </template>
        </div>
        <div class="tdgc-alert tdgc-alert--info" role="status" x-show="isOn('agenda') && cal.alerts.pending_total > 0">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16v12H4z"/><path d="M4 7l8 6 8-6"/></svg>
            <span class="tdgc-alert-text"><strong x-text="cal.alerts.pending_total === 1 ? '1 invitación por responder' : cal.alerts.pending_total + ' invitaciones por responder'"></strong></span>
            <button type="button" class="tdgc-btn tdgc-btn--ghost" @click="pick(cal.alerts.pending_days[0], 'agenda')">Ver</button>
        </div>
    </div>

    <p class="tdgc-match" x-show="query !== ''" x-cloak>
        <strong x-text="matchCount === 0 ? 'Nadie con ese nombre este mes' : (matchCount === 1 ? 'Aparece en 1 día' : 'Aparece en ' + matchCount + ' días')"></strong>
        <span>· Los demás días se atenúan.</span>
        <button type="button" class="tdgc-link" @click="q = ''">Limpiar búsqueda</button>
    </p>

    <div class="tdgc-body">
        <main class="tdgc-grid-wrap" wire:loading.class="is-loading" wire:target="previousMonth,nextMonth,goToday,goToMonth">
            <div x-show="view === 'month'">
                <div class="tdgc-weekdays" aria-hidden="true">
                    @foreach (['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'] as $weekday)
                        <div>{{ $weekday }}</div>
                    @endforeach
                </div>
                <div class="tdgc-grid" role="grid" aria-label="Días de {{ $this->monthLabel }}">
                    <template x-for="d in cal.days" :key="d.date">
                        <button
                            type="button"
                            class="tdgc-day"
                            :class="{ 'is-out': ! d.is_current_month, 'is-weekend': d.is_weekend, 'is-today': d.is_today, 'is-selected': d.date === selected, 'is-dim': query !== '' && ! matches(d), 'is-match': query !== '' && matches(d) }"
                            @click="pick(d.date)"
                            :aria-label="date(d.date, { weekday: 'long', day: 'numeric', month: 'long' })"
                            :aria-pressed="(d.date === selected).toString()"
                        >
                            <span class="tdgc-day-top">
                                <span class="tdgc-num" x-text="d.day_number"></span>
                                <span class="tdgc-invite" x-show="isOn('agenda') && d.layers.agenda.pending > 0" x-text="d.layers.agenda.pending + ' por responder'"></span>
                            </span>
                            <template x-for="p in eventPills(d).slice(0, 2)" :key="p.key">
                                <span class="tdgc-pill" :class="'tdgc-pill--' + p.key" x-text="p.label"></span>
                            </template>
                            <span class="tdgc-dots" aria-hidden="true">
                                <template x-for="k in dots(d)" :key="k">
                                    <span class="tdgc-dot" :class="'tdgc-dot--' + k"></span>
                                </template>
                            </span>
                            <span class="tdgc-day-foot">
                                <template x-if="guards(d).length > 0">
                                    <span class="tdgc-guard" :title="guards(d).map((p) => p.name).join(', ')">
                                        <span class="tdgc-stack">
                                            <template x-for="(person, i) in guards(d).slice(0, 3)" :key="'g' + i">
                                                <span class="tdgc-mini">
                                                    <template x-if="person.avatar_url"><img :src="person.avatar_url" alt="" loading="lazy"></template>
                                                    <template x-if="! person.avatar_url"><span x-text="person.initials"></span></template>
                                                </span>
                                            </template>
                                        </span>
                                        <span class="tdgc-guard-name" x-text="guards(d).length === 1 ? shortName(guards(d)[0].name) : guards(d).length + ' de guardia'"></span>
                                    </span>
                                </template>
                                <span class="tdgc-noguard" x-show="isUnguarded(d)">Sin guardia</span>
                                <span class="tdgc-office" x-show="has(d, 'offices')" title="Personas en oficina">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 21V5l8-2v18M12 8h8v13"/></svg>
                                    <span x-text="d.layers.offices ? d.layers.offices.count : 0"></span>
                                </span>
                            </span>
                        </button>
                    </template>
                </div>
            </div>
            <div class="tdgc-list" x-show="view === 'list'" x-cloak>
                <template x-for="d in listDays" :key="'l' + d.date">
                    <button type="button" class="tdgc-row" :class="{ 'is-selected': d.date === selected, 'is-today': d.is_today }" @click="pick(d.date)">
                        <span class="tdgc-row-date">
                            <span class="tdgc-row-wd" x-text="date(d.date, { weekday: 'short' }).replace('.', '')"></span>
                            <span class="tdgc-row-num" x-text="d.day_number"></span>
                        </span>
                        <span class="tdgc-row-pills">
                            <template x-for="p in allPills(d)" :key="p.key">
                                <span class="tdgc-pill" :class="'tdgc-pill--' + p.key" x-text="p.label"></span>
                            </template>
                            <span class="tdgc-noguard" x-show="isUnguarded(d)">Sin guardia</span>
                        </span>
                    </button>
                </template>
                <p class="tdgc-empty" x-show="listDays.length === 0">Nada que mostrar este mes con las capas y la búsqueda actuales.</p>
            </div>
        </main>

        <aside class="tdgc-card tdgc-panel" aria-label="Detalle del día">
            <div class="tdgc-panel-head">
                <button type="button" class="tdgc-btn tdgc-btn--icon tdgc-btn--sm" @click="shift(-1)" aria-label="Día anterior">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
                </button>
                <div class="tdgc-panel-titles">
                    <h3 class="tdgc-panel-title" x-text="dayTitle()"></h3>
                    <p class="tdgc-panel-sub" :class="{ 'is-today': day.is_today }" x-text="daySubtitle()"></p>
                </div>
                <button type="button" class="tdgc-btn tdgc-btn--icon tdgc-btn--sm" @click="shift(1)" aria-label="Día siguiente">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </button>
            </div>
            <div class="tdgc-tabs" role="tablist" aria-label="Capas del día">
                <template x-for="layer in cal.layers.filter((l) => isOn(l.key))" :key="layer.key">
                    <button
                        type="button"
                        role="tab"
                        class="tdgc-tab"
                        :class="'tdgc-tab--' + layer.key + (tab === layer.key ? ' is-active' : '')"
                        :aria-selected="(tab === layer.key).toString()"
                        @click="tab = layer.key"
                    >
                        <span class="tdgc-dot" :class="'tdgc-dot--' + layer.key"></span>
                        <span x-text="layer.short"></span>
                        <span class="tdgc-tab-count" x-show="day.layers[layer.key] && day.layers[layer.key].count > 0" x-text="day.layers[layer.key] ? day.layers[layer.key].count : ''"></span>
                    </button>
                </template>
            </div>
            <template x-if="tab && day.layers[tab]">
                <div class="tdgc-panel-body">
                    <template x-if="day.layers[tab].count === 0">
                        <div class="tdgc-empty">
                            <strong x-text="'Sin ' + layerLabel(tab).toLowerCase() + ' este día'"></strong>
                            <span x-show="emptyHint(tab)" x-text="emptyHint(tab)"></span>
                        </div>
                    </template>

                    <template x-if="tab !== 'offices'">
                        <div class="tdgc-stack-col">
                            <template x-for="(item, i) in day.layers[tab].items" :key="'i' + i">
                                <div class="tdgc-item" :class="'tdgc-item--' + tab" x-text="item"></div>
                            </template>
                            <template x-if="tab === 'agenda' && day.layers[tab].count > day.layers[tab].items.length">
                                <p class="tdgc-muted" x-text="'Total del día: ' + day.layers[tab].count + ' actividades'"></p>
                            </template>
                            <template x-if="tab === 'agenda' && day.layers[tab].people.length > 0">
                                <p class="tdgc-section">Participantes</p>
                            </template>
                            <template x-for="(person, i) in day.layers[tab].people" :key="'p' + i">
                                <div class="tdgc-person" :class="{ 'is-match': query !== '' && norm(person.name).includes(query) }">
                                    <template x-if="person.avatar_url">
                                        <img class="tdgc-avatar" :src="person.avatar_url" alt="" loading="lazy">
                                    </template>
                                    <template x-if="! person.avatar_url">
                                        <span class="tdgc-avatar tdgc-avatar--initials" :class="'tdgc-avatar--' + tab" x-text="person.initials"></span>
                                    </template>
                                    <div class="tdgc-person-text">
                                        <div class="tdgc-person-name" x-text="person.name"></div>
                                        <div class="tdgc-muted" x-show="person.detail" x-text="person.detail"></div>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </template>

                    <template x-if="tab === 'offices'">
                        <div class="tdgc-stack-col">
                            <template x-for="group in officeGroups()" :key="group.place">
                                <section class="tdgc-group">
                                    <p class="tdgc-section" x-text="group.place + ' · ' + group.people.length"></p>
                                    <template x-for="(person, i) in group.people" :key="group.place + i">
                                        <div class="tdgc-person" :class="{ 'is-match': query !== '' && norm(person.name).includes(query) }">
                                            <template x-if="person.avatar_url">
                                                <img class="tdgc-avatar" :src="person.avatar_url" alt="" loading="lazy">
                                            </template>
                                            <template x-if="! person.avatar_url">
                                                <span class="tdgc-avatar tdgc-avatar--initials tdgc-avatar--offices" x-text="person.initials"></span>
                                            </template>
                                            <div class="tdgc-person-text">
                                                <div class="tdgc-person-name" x-text="person.name"></div>
                                            </div>
                                        </div>
                                    </template>
                                </section>
                            </template>
                            <template x-if="day.layers.offices.count > day.layers.offices.people.length">
                                <p class="tdgc-muted" x-text="'Y ' + (day.layers.offices.count - day.layers.offices.people.length) + ' más: véalas todas en «Gestionar oficinas».'"></p>
                            </template>
                        </div>
                    </template>
                </div>
            </template>
            <div class="tdgc-panel-foot" x-show="tab">
                <template x-if="tab && canManage(tab)">
                    <button type="button" class="tdgc-btn tdgc-btn--primary tdgc-btn--block" @click="manage(tab)" x-text="manageLabel(tab)"></button>
                </template>
                <template x-if="(tab === 'agenda' || tab === 'marketing') && day.is_past">
                    <p class="tdgc-muted tdgc-center">Los días pasados de la agenda solo se consultan.</p>
                </template>
            </div>
        </aside>
    </div>

    <p class="tdgc-hint">Atajos: ← → cambian de día · T vuelve a hoy · N abre «Nueva actividad». Las capas y la vista elegidas se recuerdan en este equipo.</p>
</div>
<div class="tdgc-editors">
    @foreach ($this->embeddedEditors() as $layer => $editor)
        @livewire($editor, ['embedded' => true], key('tdgc-editor-'.$layer))
    @endforeach
</div>
<style>
    .tdgc{--tdgc-border:#E2E8F0;--tdgc-surface:#FFFFFF;--tdgc-soft:#F7F9FC;--tdgc-ink:#0F172A;--tdgc-muted:#526077;--tdgc-primary:#052F60;--tdgc-primary-hover:#0B4A94;--tdgc-on-primary:#FFFFFF;--ag:#2563EB;--ag-bg:#DBEAFE;--ag-fg:#1E3A8A;--mk:#7C3AED;--mk-bg:#EDE9FE;--mk-fg:#4C1D95;--of:#0F766E;--of-bg:#CCFBF1;--of-fg:#134E4A;--gu:#C2410C;--gu-bg:#FFEDD5;--gu-fg:#7C2D12;--warn-bg:#FEF3C7;--warn-fg:#78350F;--warn-line:#FCD34D;display:flex;flex-direction:column;gap:14px;color:var(--tdgc-ink)}
    .dark .tdgc{--tdgc-border:rgba(148,163,184,.22);--tdgc-surface:#111827;--tdgc-soft:#0F172A;--tdgc-ink:#F1F5F9;--tdgc-muted:#A7B3C4;--tdgc-primary:#3B82F6;--tdgc-primary-hover:#60A5FA;--tdgc-on-primary:#06122A;--ag:#60A5FA;--ag-bg:rgba(37,99,235,.25);--ag-fg:#BFDBFE;--mk:#A78BFA;--mk-bg:rgba(124,58,237,.25);--mk-fg:#DDD6FE;--of:#2DD4BF;--of-bg:rgba(15,118,110,.3);--of-fg:#99F6E4;--gu:#FB923C;--gu-bg:rgba(194,65,12,.3);--gu-fg:#FED7AA;--warn-bg:rgba(180,83,9,.22);--warn-fg:#FCD34D;--warn-line:rgba(252,211,77,.4)}
    [x-cloak]{display:none!important}
    .tdgc-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
    .tdgc-head{display:flex;justify-content:flex-end}
    .tdgc-head-actions,.tdgc-nav,.tdgc-chips,.tdgc-tools{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
    .tdgc-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:42px;padding:0 14px;border-radius:12px;border:1px solid var(--tdgc-border);background:var(--tdgc-surface);color:var(--tdgc-ink);font-size:13px;font-weight:600;cursor:pointer;text-decoration:none;white-space:nowrap;transition:background .15s}
    .tdgc-btn:hover{background:var(--tdgc-soft)}
    .tdgc-btn:focus-visible,.tdgc-day:focus-visible,.tdgc-chip:focus-visible,.tdgc-tab:focus-visible,.tdgc-row:focus-visible,.tdgc-month:focus-visible,.tdgc-seg-btn:focus-visible{outline:2px solid var(--tdgc-primary);outline-offset:2px}
    .tdgc-btn svg,.tdgc-month svg,.tdgc-search svg,.tdgc-alert svg,.tdgc-office svg{width:17px;height:17px;flex:none;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
    .tdgc-btn svg.tdgc-ico--sm{width:13px;height:13px}
    .tdgc-ico--guards{color:var(--gu)}.tdgc-ico--offices{color:var(--of)}
    .tdgc-btn--icon{width:42px;padding:0}
    .tdgc-btn--sm{min-height:36px;width:36px;border-radius:10px}
    .tdgc-btn--primary{background:var(--tdgc-primary);border-color:var(--tdgc-primary);color:var(--tdgc-on-primary)}
    .tdgc-btn--primary:hover{background:var(--tdgc-primary-hover)}
    .tdgc-btn--ghost{min-height:34px;background:transparent;border-color:currentColor;color:inherit}
    .tdgc-btn--ghost:hover{background:rgba(127,127,127,.12)}
    .tdgc-btn--block{width:100%;box-sizing:border-box}
    .tdgc-loading{font-size:12px;color:var(--tdgc-muted)}
    .tdgc-toolbar{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;background:var(--tdgc-surface);border:1px solid var(--tdgc-border);border-radius:16px;padding:10px 12px}
    .tdgc-month{all:unset;box-sizing:border-box;display:inline-flex;align-items:center;justify-content:center;gap:6px;min-width:190px;min-height:42px;padding:0 10px;border-radius:12px;font-size:19px;font-weight:800;cursor:pointer;color:var(--tdgc-ink)}
    .tdgc-month:hover{background:var(--tdgc-soft)}
    .tdgc-month svg{width:15px;height:15px;color:var(--tdgc-muted)}
    .tdgc-pop-wrap{position:relative}
    .tdgc-pop{position:absolute;top:calc(100% + 8px);z-index:30;background:var(--tdgc-surface);border:1px solid var(--tdgc-border);border-radius:14px;box-shadow:0 12px 32px rgba(15,23,42,.18);padding:6px}
    .tdgc-pop--right{right:0;min-width:220px;display:flex;flex-direction:column}
    .tdgc-pop--year{left:0;width:280px;padding:12px}
    .tdgc-pop-link{padding:11px 12px;border-radius:10px;font-size:14px;font-weight:600;color:var(--tdgc-ink);text-decoration:none}
    .tdgc-pop-link:hover{background:var(--tdgc-soft)}
    .tdgc-year{display:flex;align-items:center;justify-content:space-between;margin-bottom:10px}
    .tdgc-months{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px}
    .tdgc-month-btn{min-height:40px;border-radius:10px;border:1px solid var(--tdgc-border);background:var(--tdgc-surface);color:var(--tdgc-ink);font-size:13px;font-weight:600;cursor:pointer}
    .tdgc-month-btn:hover{background:var(--tdgc-soft)}
    .tdgc-month-btn.is-current{background:var(--tdgc-primary);border-color:var(--tdgc-primary);color:var(--tdgc-on-primary)}
    .tdgc-chip{display:inline-flex;align-items:center;gap:8px;min-height:38px;padding:0 13px;border-radius:999px;border:1px solid var(--tdgc-border);background:var(--tdgc-surface);color:var(--tdgc-muted);font-size:13px;font-weight:600;cursor:pointer}
    .tdgc-chip-count{font-weight:800}
    .tdgc-dot{width:9px;height:9px;flex:none;border-radius:999px;background:var(--tdgc-border)}
    .tdgc-chip--agenda.is-on{background:var(--ag-bg);border-color:transparent;color:var(--ag-fg)}.tdgc-chip--agenda.is-on .tdgc-dot,.tdgc-dot--agenda{background:var(--ag)}
    .tdgc-chip--marketing.is-on{background:var(--mk-bg);border-color:transparent;color:var(--mk-fg)}.tdgc-chip--marketing.is-on .tdgc-dot,.tdgc-dot--marketing{background:var(--mk)}
    .tdgc-chip--offices.is-on{background:var(--of-bg);border-color:transparent;color:var(--of-fg)}.tdgc-chip--offices.is-on .tdgc-dot,.tdgc-dot--offices{background:var(--of)}
    .tdgc-chip--guards.is-on{background:var(--gu-bg);border-color:transparent;color:var(--gu-fg)}.tdgc-chip--guards.is-on .tdgc-dot,.tdgc-dot--guards{background:var(--gu)}
    .tdgc-search{display:flex;align-items:center;gap:8px;min-height:42px;width:220px;max-width:100%;box-sizing:border-box;padding:0 12px;border:1px solid var(--tdgc-border);border-radius:12px;background:var(--tdgc-soft);color:var(--tdgc-muted)}
    .tdgc-search input{all:unset;flex:1;min-width:0;font-size:14px;color:var(--tdgc-ink)}
    .tdgc-search:focus-within{outline:2px solid var(--tdgc-primary);outline-offset:1px}
    .tdgc-seg{display:flex;gap:4px;padding:4px;border-radius:12px;background:var(--tdgc-soft);border:1px solid var(--tdgc-border)}
    .tdgc-seg-btn{min-height:34px;padding:0 14px;border:0;border-radius:9px;background:transparent;color:var(--tdgc-muted);font-size:13px;font-weight:600;cursor:pointer}
    .tdgc-seg-btn.is-active{background:var(--tdgc-surface);color:var(--tdgc-ink);box-shadow:0 1px 3px rgba(15,23,42,.14)}
    .tdgc-alerts{display:flex;flex-wrap:wrap;gap:10px}
    .tdgc-alert{flex:1 1 320px;display:flex;align-items:center;gap:12px;padding:10px 14px;border-radius:14px;font-size:14px}
    .tdgc-alert--warn{background:var(--warn-bg);color:var(--warn-fg);border:1px solid var(--warn-line)}
    .tdgc-alert--info{background:var(--ag-bg);color:var(--ag-fg)}
    .tdgc-alert-text{flex:1;min-width:0}
    .tdgc-match{margin:0;font-size:14px;color:var(--tdgc-muted)}
    .tdgc-match strong{color:var(--tdgc-ink)}
    .tdgc-link{all:unset;cursor:pointer;color:var(--tdgc-primary);font-weight:700;margin-left:4px}
    .tdgc-body{display:flex;flex-wrap:wrap;gap:16px;align-items:flex-start}
    .tdgc-card{background:var(--tdgc-surface);border:1px solid var(--tdgc-border);border-radius:16px}
    .tdgc-muted{margin:0;font-size:12px;color:var(--tdgc-muted)}
    .tdgc-center{text-align:center}
    .tdgc-grid-wrap{flex:999 1 620px;min-width:0;background:var(--tdgc-surface);border:1px solid var(--tdgc-border);border-radius:16px;overflow:hidden;transition:opacity .15s}
    .tdgc-grid-wrap.is-loading{opacity:.55;pointer-events:none}
    .tdgc-weekdays,.tdgc-grid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr))}
    .tdgc-weekdays{background:var(--tdgc-soft);border-bottom:1px solid var(--tdgc-border)}
    .tdgc-weekdays div{padding:10px;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:var(--tdgc-muted)}
    .tdgc-day{all:unset;box-sizing:border-box;min-width:0;min-height:120px;padding:8px;display:flex;flex-direction:column;gap:5px;border-right:1px solid var(--tdgc-border);border-bottom:1px solid var(--tdgc-border);background:var(--tdgc-surface);cursor:pointer;transition:background .12s,opacity .12s}
    .tdgc-day:nth-child(7n){border-right:0}
    .tdgc-day:hover{background:var(--tdgc-soft)}
    .tdgc-day.is-weekend{background:var(--tdgc-soft)}
    .tdgc-day.is-out{opacity:.5}
    .tdgc-day.is-dim{opacity:.3}
    .tdgc-day.is-match{box-shadow:inset 0 0 0 2px var(--gu)}
    .tdgc-day.is-selected{box-shadow:inset 0 0 0 2px var(--tdgc-primary)}
    .tdgc-day-top{display:flex;align-items:center;justify-content:space-between;gap:4px;min-width:0}
    .tdgc-num{width:28px;height:28px;flex:none;border-radius:999px;display:inline-flex;align-items:center;justify-content:center;font-size:13px;font-weight:700}
    .tdgc-day.is-today .tdgc-num{background:var(--tdgc-primary);color:var(--tdgc-on-primary)}
    .tdgc-invite{font-size:10px;font-weight:700;color:var(--warn-fg);background:var(--warn-bg);padding:2px 6px;border-radius:999px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
    .tdgc-pill{display:block;font-size:11.5px;line-height:16px;padding:3px 7px;border-radius:7px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
    .tdgc-pill--agenda{background:var(--ag-bg);color:var(--ag-fg)}.tdgc-pill--marketing{background:var(--mk-bg);color:var(--mk-fg)}.tdgc-pill--offices{background:var(--of-bg);color:var(--of-fg)}.tdgc-pill--guards{background:var(--gu-bg);color:var(--gu-fg)}
    .tdgc-dots{display:none;gap:3px;justify-content:center}
    .tdgc-dots .tdgc-dot{width:6px;height:6px}
    .tdgc-day-foot{margin-top:auto;display:flex;align-items:center;gap:6px;min-height:22px;min-width:0}
    .tdgc-guard{display:inline-flex;align-items:center;gap:5px;min-width:0;font-size:11px;font-weight:700;color:var(--gu-fg)}
    .tdgc-stack{display:inline-flex;flex:none}
    .tdgc-mini{width:20px;height:20px;margin-right:-5px;border-radius:999px;border:2px solid var(--tdgc-surface);background:var(--gu);color:#FFFFFF;display:inline-flex;align-items:center;justify-content:center;font-size:8px;font-weight:800;overflow:hidden}
    .tdgc-mini:last-child{margin-right:0}
    .tdgc-mini img{width:100%;height:100%;object-fit:cover}
    .tdgc-guard-name{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
    .tdgc-noguard{font-size:11px;font-weight:700;color:var(--gu-fg);border:1px dashed var(--gu);border-radius:6px;padding:1px 6px;white-space:nowrap}
    .tdgc-office{display:inline-flex;align-items:center;gap:3px;margin-left:auto;flex:none;font-size:11px;font-weight:700;color:var(--of-fg);background:var(--of-bg);padding:2px 7px;border-radius:999px}
    .tdgc-office svg{width:12px;height:12px}
    .tdgc-list{display:flex;flex-direction:column}
    .tdgc-row{all:unset;box-sizing:border-box;display:flex;align-items:flex-start;gap:16px;padding:12px 16px;border-bottom:1px solid var(--tdgc-border);cursor:pointer}
    .tdgc-row:hover,.tdgc-row.is-selected{background:var(--tdgc-soft)}
    .tdgc-row.is-selected{box-shadow:inset 3px 0 0 var(--tdgc-primary)}
    .tdgc-row-date{width:56px;flex:none;display:flex;flex-direction:column}
    .tdgc-row-wd{font-size:11px;font-weight:700;text-transform:uppercase;color:var(--tdgc-muted)}
    .tdgc-row-num{font-size:22px;font-weight:800}
    .tdgc-row.is-today .tdgc-row-num{color:var(--tdgc-primary)}
    .tdgc-row-pills{display:flex;flex-wrap:wrap;gap:6px;padding-top:4px;min-width:0}
    .tdgc-row-pills .tdgc-pill{font-size:12.5px;line-height:18px;padding:3px 9px;white-space:normal}
    .tdgc-panel{flex:1 1 300px;max-width:380px;min-width:0;display:flex;flex-direction:column;position:sticky;top:12px}
    .tdgc-panel-head{display:flex;align-items:center;gap:8px;padding:14px 14px 0}
    .tdgc-panel-titles{flex:1;min-width:0;text-align:center}
    .tdgc-panel-title{margin:0;font-size:17px;font-weight:800}
    .tdgc-panel-sub{margin:2px 0 0;font-size:12px;font-weight:600;color:var(--tdgc-muted)}
    .tdgc-panel-sub.is-today{color:#15803D}
    .dark .tdgc-panel-sub.is-today{color:#86EFAC}
    .tdgc-tabs{display:flex;flex-wrap:wrap;gap:4px;background:var(--tdgc-soft);border-radius:12px;padding:4px;margin:12px 14px 0}
    .tdgc-tab{flex:1 1 70px;min-height:36px;border:0;border-radius:9px;background:transparent;color:var(--tdgc-muted);font-size:12px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:6px}
    .tdgc-tab .tdgc-dot{width:7px;height:7px}
    .tdgc-tab.is-active{background:var(--tdgc-surface);color:var(--tdgc-ink);box-shadow:0 1px 3px rgba(15,23,42,.14)}
    .tdgc-tab-count{font-size:11px;font-weight:800;padding:0 6px;border-radius:999px;background:var(--tdgc-border)}
    .tdgc-panel-body{padding:12px 14px;min-height:220px;max-height:520px;overflow-y:auto}
    .tdgc-stack-col{display:flex;flex-direction:column;gap:8px}
    .tdgc-group{display:flex;flex-direction:column;gap:4px;margin-bottom:6px}
    .tdgc-section{margin:6px 0 0;font-size:11px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;color:var(--tdgc-muted)}
    .tdgc-group .tdgc-section{color:var(--of-fg)}
    .tdgc-empty{display:flex;flex-direction:column;gap:4px;align-items:center;margin:0 0 8px;padding:22px 14px;text-align:center;font-size:13px;color:var(--tdgc-muted);border:1px dashed var(--tdgc-border);border-radius:12px}
    .tdgc-empty strong{color:var(--tdgc-ink)}
    .tdgc-item{font-size:13px;font-weight:600;padding:10px 12px;border:1px solid var(--tdgc-border);border-left-width:4px;border-radius:12px}
    .tdgc-item--agenda{border-left-color:var(--ag)}.tdgc-item--marketing{border-left-color:var(--mk)}
    .tdgc-person{display:flex;align-items:center;gap:10px;padding:5px 6px;border-radius:10px}
    .tdgc-person.is-match{background:var(--gu-bg)}
    .tdgc-avatar{width:34px;height:34px;flex:none;border-radius:999px;object-fit:cover}
    .tdgc-avatar--initials{display:inline-flex;align-items:center;justify-content:center;font-size:12px;font-weight:700;color:#FFFFFF;background:#64748B}
    .tdgc-avatar--agenda{background:#2563EB}.tdgc-avatar--offices{background:#0F766E}.tdgc-avatar--guards{background:#C2410C}.tdgc-avatar--marketing{background:#7C3AED}
    .tdgc-person-text{min-width:0}
    .tdgc-person-name{font-size:13px;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .tdgc-panel-foot{padding:12px 14px 14px;border-top:1px solid var(--tdgc-border);display:flex;flex-direction:column;gap:8px}
    .tdgc-hint{margin:0;font-size:12px;color:var(--tdgc-muted)}
    @media (max-width: 1023px){.tdgc-panel{position:static;max-width:none}}
    @media (max-width: 640px){
        .tdgc-head{justify-content:stretch}.tdgc-head-actions>*{flex:1 1 auto}
        .tdgc-month{min-width:0;font-size:17px}
        .tdgc-search{flex:1 1 100%;width:auto}
        .tdgc-day{min-height:58px;padding:4px 2px;align-items:center;gap:3px}
        .tdgc-day .tdgc-pill,.tdgc-day .tdgc-invite,.tdgc-day-foot{display:none}
        .tdgc-dots{display:flex}
        .tdgc-day.is-selected{box-shadow:inset 0 0 0 2px var(--tdgc-primary)}
        .tdgc-weekdays div{padding:8px 0;text-align:center}
        .tdgc-hint{display:none}
    }
    @media (prefers-reduced-motion: reduce){.tdgc-day,.tdgc-btn,.tdgc-grid-wrap{transition:none}}
</style>
</x-filament-panels::page>
