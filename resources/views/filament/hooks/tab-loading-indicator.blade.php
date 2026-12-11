{{-- Spinner en la pestaña pulsada mientras carga (ver App\Support\Filament\TabLoadingIndicator). --}}
<style>
    .fi-tabs-item[data-tab-loading] {
        cursor: progress;
    }

    .fi-tabs-item[data-tab-loading] > .fi-icon {
        display: none;
    }

    .fi-tabs-item[data-tab-loading]::before {
        content: '';
        flex-shrink: 0;
        width: 1.25rem;
        height: 1.25rem;
        border-radius: 9999px;
        border: 2px solid var(--primary-200, #bfdbfe);
        border-top-color: var(--primary-600, #2563eb);
        animation: tdg-tab-loading-spin 0.7s linear infinite;
    }

    .dark .fi-tabs-item[data-tab-loading]::before {
        border-color: rgb(255 255 255 / 0.15);
        border-top-color: var(--primary-400, #60a5fa);
    }

    @keyframes tdg-tab-loading-spin {
        to {
            transform: rotate(360deg);
        }
    }
</style>

<script>
    (() => {
        if (window.__tdgTabLoadingIndicator) {
            return;
        }

        window.__tdgTabLoadingIndicator = true;

        const clear = () => document.querySelectorAll('[data-tab-loading]').forEach((tab) => {
            tab.removeAttribute('data-tab-loading');
            tab.removeAttribute('aria-busy');
        });

        const register = () => Livewire.hook('commit', ({ succeed, fail }) => {
            succeed(() => setTimeout(clear, 0));
            fail(clear);
        });

        if (window.Livewire) {
            register();
        } else {
            document.addEventListener('livewire:init', register, { once: true });
        }

        document.addEventListener('livewire:navigated', clear);
    })();
</script>
