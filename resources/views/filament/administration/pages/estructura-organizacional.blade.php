<x-filament-panels::page>
    @if ($this->demo)
        @include('filament.shared.org-structure.partials.chart', ['config' => $this->demoConfig()])
    @elseif ($this->draftId !== null)
        @include('filament.shared.org-structure.partials.chart', ['config' => $this->editorConfig()])
    @else
        @php
            $list = $this->listData();
            $chartUrl = \App\Filament\Business\Pages\Organigrama::getUrl();
            $maxDrafts = \App\Support\OrgStructure\OrgStructureDrafts::MAX_OPEN_DRAFTS;
            $inReview = \App\Enums\OrgStructureVersionStatus::InReview;
            $returned = \App\Enums\OrgStructureVersionStatus::Returned;
        @endphp

        <div class="oe">
            <section class="oe-card oe-current" aria-label="Organigrama vigente">
                @if ($list['current'] !== null)
                    <div class="oe-current-main">
                        <div class="oe-row">
                            <span class="oe-pill oe-pill-ok">Vigente</span>
                            <span class="oe-muted">desde {{ $list['current']->published_at?->format('d/m/Y') ?? '—' }}</span>
                        </div>
                        <h2 class="oe-title">{{ $list['current']->name }}</h2>
                        <div class="oe-stats">
                            <div class="oe-stat"><strong>{{ number_format($list['currentStats']['positions'] ?? 0, 0, ',', '.') }}</strong><span>puestos</span></div>
                            <div class="oe-stat"><strong>{{ number_format($list['currentStats']['people'] ?? 0, 0, ',', '.') }}</strong><span>personas</span></div>
                            <div class="oe-stat {{ ($list['currentStats']['vacancies'] ?? 0) > 0 ? 'oe-stat-warn' : '' }}"><strong>{{ number_format($list['currentStats']['vacancies'] ?? 0, 0, ',', '.') }}</strong><span>por asignar</span></div>
                            <div class="oe-stat {{ ($list['currentStats']['unassigned'] ?? 0) > 0 ? 'oe-stat-bad' : '' }}"><strong>{{ number_format($list['currentStats']['unassigned'] ?? 0, 0, ',', '.') }}</strong><span>sin puesto</span></div>
                        </div>
                        <div class="oe-row">
                            <x-filament::button tag="a" :href="$chartUrl" wire:navigate color="gray" icon="heroicon-o-eye">Ver organigrama</x-filament::button>
                        </div>
                    </div>
                    <div class="oe-current-side">
                        <h3 class="oe-label">Últimos movimientos</h3>
                        @forelse ($list['events'] as $event)
                            <div class="oe-event">
                                <span class="oe-muted oe-num">{{ $event->created_at?->format('d/m H:i') }}</span>
                                <span>{{ $event->summary }} <span class="oe-muted">· {{ $event->user_name }}</span></span>
                            </div>
                        @empty
                            <p class="oe-muted" style="margin: 0;">Sin movimientos desde que se publicó.</p>
                        @endforelse
                    </div>
                @else
                    <div class="oe-empty">
                        <x-heroicon-o-rectangle-group class="oe-empty-icon" />
                        <h2 class="oe-title">Todavía no hay un organigrama publicado</h2>
                        <p class="oe-muted" style="margin: 0; max-width: 56ch;">
                            @if ($list['canEdit'])
                                Pulse «Nuevo organigrama»: el lienzo se abre con un solo cuadro para el puesto principal y las personas de RRHH a mano para ubicarlas.
                            @else
                                Quien tenga el permiso de edición puede crear la primera versión.
                            @endif
                        </p>
                    </div>
                @endif
            </section>

            <section class="oe-section" aria-label="Borradores en curso">
                <div class="oe-section-head">
                    <h2 class="oe-h2">Borradores en curso</h2>
                    <span class="oe-muted">{{ $list['open']->count() }} de {{ $maxDrafts }} permitidos · nada cambia hasta publicarlo</span>
                </div>
                <div class="oe-card oe-list">
                    @forelse ($list['open'] as $draft)
                        <div class="oe-item" wire:key="draft-{{ $draft->id }}">
                            <div class="oe-item-main">
                                <div class="oe-row">
                                    <strong class="oe-item-name">{{ $draft->name }}</strong>
                                    <x-filament::badge :color="$draft->status->color()">{{ $draft->status->label() }}</x-filament::badge>
                                </div>
                                <span class="oe-muted">
                                    {{ $draft->basedOn ? 'Sobre «'.$draft->basedOn->name.'»' : 'Carga inicial desde RRHH' }}
                                    · {{ $draft->creator?->name ?? '—' }}
                                    · editado {{ $draft->updated_at?->diffForHumans() }}
                                    @if ($draft->status === $inReview && $draft->submitter)
                                        · enviado por {{ $draft->submitter->name }}
                                    @endif
                                </span>
                                @if ($draft->status === $returned && $draft->review_notes)
                                    <span class="oe-note">Nota de revisión: {{ $draft->review_notes }}</span>
                                @endif
                            </div>
                            <div class="oe-row">
                                <x-filament::button tag="a" :href="static::getUrl(['borrador' => $draft->id])" wire:navigate icon="heroicon-o-arrow-right" icon-position="after">
                                    {{ match (true) { $draft->status === $inReview && $list['canReview'] => 'Revisar', $draft->status === $returned => 'Corregir', default => 'Abrir' } }}
                                </x-filament::button>
                                {{ ($this->discardDraftAction)(['draft' => $draft->id]) }}
                            </div>
                        </div>
                    @empty
                        <div class="oe-item oe-muted">
                            No hay borradores abiertos.
                            @if ($list['canEdit'])
                                {{ $list['current'] !== null ? 'Pulse «Nuevo borrador» para reorganizar el vigente sin tocarlo.' : 'Pulse «Nuevo organigrama» para empezar.' }}
                            @endif
                        </div>
                    @endforelse
                </div>
            </section>

            @if ($list['closed']->isNotEmpty())
                <section class="oe-section" aria-label="Historial">
                    <div class="oe-section-head">
                        <h2 class="oe-h2">Historial</h2>
                        <span class="oe-muted">Versiones anteriores y borradores descartados</span>
                    </div>
                    <div class="oe-card oe-table-wrap">
                        <table class="oe-table">
                            <thead>
                                <tr>
                                    <th scope="col">Versión</th>
                                    <th scope="col">Estado</th>
                                    <th scope="col">Fechas</th>
                                    <th scope="col"><span class="sr-only">Acciones</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($list['closed'] as $version)
                                    <tr wire:key="closed-{{ $version->id }}">
                                        <td class="oe-strong">{{ $version->name }}</td>
                                        <td><x-filament::badge :color="$version->status->color()">{{ $version->status->label() }}</x-filament::badge></td>
                                        <td class="oe-muted">
                                            {{ $version->published_at ? 'publicada '.$version->published_at->format('d/m/Y') : 'creada por '.($version->creator?->name ?? '—') }}
                                            @if ($version->archived_at)
                                                · archivada {{ $version->archived_at->format('d/m/Y') }}
                                            @endif
                                        </td>
                                        <td class="oe-actions">
                                            @if ($version->status->isHistorical())
                                                <x-filament::button tag="a" size="sm" color="gray" :href="\App\Filament\Business\Pages\Organigrama::getUrl(['version' => $version->id])" wire:navigate>Ver</x-filament::button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif
        </div>

        <style>
            .oe{--oe-line:#E2E8F0;--oe-surface:#FFFFFF;--oe-soft:#F7F9FC;--oe-ink:#0F172A;--oe-muted:#526077;display:flex;flex-direction:column;gap:22px;color:var(--oe-ink)}
            .dark .oe{--oe-line:rgba(148,163,184,.22);--oe-surface:#111827;--oe-soft:#0F172A;--oe-ink:#F1F5F9;--oe-muted:#A7B3C4}
            .oe-card{background:var(--oe-surface);border:1px solid var(--oe-line);border-radius:18px}
            .oe-current{display:flex;flex-wrap:wrap;gap:22px;padding:22px}
            .oe-current-main{flex:1 1 360px;min-width:0;display:flex;flex-direction:column;gap:14px}
            .oe-current-side{flex:1 1 300px;min-width:0;display:flex;flex-direction:column;gap:10px;padding-left:22px;border-left:1px solid var(--oe-line)}
            .oe-row{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
            .oe-title{margin:0;font-size:22px;font-weight:800;line-height:1.25}
            .oe-h2{margin:0;font-size:18px;font-weight:800}
            .oe-label{margin:0;font-size:12px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;color:var(--oe-muted)}
            .oe-muted{color:var(--oe-muted);font-size:13px}
            .oe-num{font-variant-numeric:tabular-nums;flex:none;width:84px}
            .oe-pill{font-size:12px;font-weight:800;padding:4px 10px;border-radius:999px;text-transform:uppercase;letter-spacing:.03em}
            .oe-pill-ok{background:#DCFCE7;color:#14532D}
            .dark .oe-pill-ok{background:rgba(22,163,74,.22);color:#BBF7D0}
            .oe-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}
            .oe-stat{display:flex;flex-direction:column;gap:2px;padding:12px;border-radius:14px;background:var(--oe-soft)}
            .oe-stat strong{font-size:24px;font-weight:800;line-height:1.1}
            .oe-stat span{font-size:12px;font-weight:600;color:var(--oe-muted)}
            .oe-stat-warn{background:#FFFBEB}.oe-stat-warn strong,.oe-stat-warn span{color:#92400E}
            .oe-stat-bad{background:#FEF2F2}.oe-stat-bad strong,.oe-stat-bad span{color:#991B1B}
            .dark .oe-stat-warn{background:rgba(180,83,9,.2)}.dark .oe-stat-warn strong,.dark .oe-stat-warn span{color:#FCD34D}
            .dark .oe-stat-bad{background:rgba(185,28,28,.2)}.dark .oe-stat-bad strong,.dark .oe-stat-bad span{color:#FCA5A5}
            .oe-event{display:flex;gap:12px;font-size:13px;line-height:18px}
            .oe-empty{display:flex;flex-direction:column;align-items:flex-start;gap:10px}
            .oe-empty-icon{width:40px;height:40px;color:var(--oe-muted)}
            .oe-section{display:flex;flex-direction:column;gap:10px}
            .oe-section-head{display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:8px}
            .oe-list{overflow:hidden}
            .oe-item{display:flex;flex-wrap:wrap;align-items:center;gap:12px 16px;padding:16px 18px;border-top:1px solid var(--oe-line)}
            .oe-item:first-child{border-top:0}
            .oe-item-main{flex:1 1 320px;min-width:0;display:flex;flex-direction:column;gap:4px}
            .oe-item-name{font-size:15px}
            .oe-note{font-size:13px;color:#92400E}
            .dark .oe-note{color:#FCD34D}
            .oe-table-wrap{overflow-x:auto}
            .oe-table{width:100%;min-width:560px;border-collapse:collapse;font-size:14px}
            .oe-table th{padding:12px 18px;text-align:left;font-size:12px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;color:var(--oe-muted)}
            .oe-table td{padding:10px 18px;border-top:1px solid var(--oe-line);vertical-align:middle}
            .oe-strong{font-weight:700}
            .oe-actions{text-align:right;white-space:nowrap}
            @media (max-width: 767px){.oe-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.oe-current-side{padding-left:0;border-left:0;border-top:1px solid var(--oe-line);padding-top:16px}}
        </style>
    @endif
</x-filament-panels::page>
