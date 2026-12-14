<x-filament-panels::page>
    {{-- Estilos propios: el panel usa el tema compilado de admin y estas clases no existirían sin recompilar. --}}
    <style>
        .fi-mg-summary { display: grid; gap: 0.75rem; grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr)); }
        .fi-mg-card { border-radius: 0.75rem; padding: 0.875rem 1rem; background: #fff; box-shadow: 0 0 0 1px rgb(3 7 18 / 0.06); }
        .dark .fi-mg-card { background: rgb(17 24 39); box-shadow: 0 0 0 1px rgb(255 255 255 / 0.1); }
        .fi-mg-card dt { font-size: 0.75rem; color: rgb(107 114 128); }
        .dark .fi-mg-card dt { color: rgb(156 163 175); }
        .fi-mg-card dd { margin-top: 0.25rem; font-size: 1.375rem; font-weight: 600; color: rgb(3 7 18); font-variant-numeric: tabular-nums; }
        .dark .fi-mg-card dd { color: #fff; }
        .fi-mg-card--low dd { color: rgb(220 38 38); }
        .fi-mg-card--out dd { color: rgb(75 85 99); }
        .dark .fi-mg-card--low dd { color: rgb(248 113 113); }
        .dark .fi-mg-card--out dd { color: rgb(209 213 219); }
        .fi-mg-alert { border-radius: 0.75rem; padding: 0.75rem 1rem; font-size: 0.875rem; }
        .fi-mg-alert--warn { background: rgb(255 251 235); color: rgb(146 64 14); box-shadow: 0 0 0 1px rgb(253 230 138); }
        .dark .fi-mg-alert--warn { background: rgb(245 158 11 / 0.1); color: rgb(253 230 138); box-shadow: 0 0 0 1px rgb(245 158 11 / 0.3); }
        .fi-mg-alert--error { background: rgb(255 241 242); color: rgb(159 18 57); box-shadow: 0 0 0 1px rgb(254 205 211); }
        .dark .fi-mg-alert--error { background: rgb(244 63 94 / 0.1); color: rgb(254 205 211); box-shadow: 0 0 0 1px rgb(244 63 94 / 0.3); }
        /* «Ver» abriendo la bitácora: el ojo se cambia por un spinner y el botón no acepta otro clic. */
        .tdg-logbook-open.tdg-opening { pointer-events: none; opacity: 0.85; }
        .tdg-logbook-open.tdg-opening > svg { display: none; }
        .tdg-logbook-open.tdg-opening::before { content: ''; width: 1rem; height: 1rem; flex-shrink: 0; border-radius: 9999px; border: 2px solid currentColor; border-right-color: transparent; animation: tdg-logbook-spin 0.7s linear infinite; }
        @keyframes tdg-logbook-spin { to { transform: rotate(360deg); } }
    </style>

    {{-- Al volver atrás (historial o SPA), ningún «Ver» se queda girando. --}}
    <script>
        if (! window.tdgLogbookResetBound) {
            window.tdgLogbookResetBound = true;
            const reset = () => document.querySelectorAll('.tdg-opening').forEach((el) => { el.classList.remove('tdg-opening'); el.removeAttribute('aria-busy'); });
            document.addEventListener('livewire:navigated', reset);
            window.addEventListener('pageshow', reset);
        }
    </script>

    <div class="flex flex-col gap-4" wire:loading.class="opacity-60" wire:target="refreshInventory,mountAction,branch">
        @include('filament.operations.pages.partials.farmadoc-branch-picker', [
            'label' => 'Sucursal',
            'hint' => 'Solo aparecen las sucursales que Farmadoc habilitó para IntegraCorp.',
        ])

        @if ($notice = $this->getNotice())
            <div class="fi-mg-alert fi-mg-alert--warn" role="status">{{ $notice }}</div>
        @endif

        @if ($this->currentBranch() === null)
            {{-- Sin sucursal elegida: el selector de arriba dice qué hacer. --}}
        @elseif ($error = $this->getError())
            <div class="fi-mg-alert fi-mg-alert--error" role="alert">{{ $error }}</div>
        @else
            @php($summary = $this->getSummary())
            <dl class="fi-mg-summary">
                <div class="fi-mg-card">
                    <dt>Productos</dt>
                    <dd>{{ number_format($summary['products'], 0, ',', '.') }}</dd>
                </div>
                <div class="fi-mg-card">
                    <dt>Unidades en existencia</dt>
                    <dd>{{ $this->formatQuantity($summary['units']) }}</dd>
                </div>
                <div class="fi-mg-card fi-mg-card--low">
                    <dt>Bajo stock</dt>
                    <dd>{{ number_format($summary['low'], 0, ',', '.') }}</dd>
                </div>
                <div class="fi-mg-card fi-mg-card--out">
                    <dt>Sin existencia</dt>
                    <dd>{{ number_format($summary['out'], 0, ',', '.') }}</dd>
                </div>
            </dl>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
