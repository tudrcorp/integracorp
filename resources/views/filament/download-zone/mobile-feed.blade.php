{{--
    Zona de descarga en el teléfono, estilo Instagram (todos los paneles):
    1) elegir la categoría (círculos), 2) cuadrícula de 3 columnas, 3) publicación a pantalla completa
    con Me gusta, Descargar y Compartir. En pantallas medianas o grandes se oculta y queda la tabla.
    Estilos en línea para no depender de recompilar los temas de Vite.
--}}
@php
    /** @var array{categories: list<array<string, mixed>>, selected: array<string, mixed>|null, posts: list<array<string, mixed>>} $feed */
    $categories = $feed['categories'];
    $selected = $feed['selected'];
    $posts = $feed['posts'];
@endphp

<div class="tdg-dz" wire:key="tdg-dz-{{ $selected['key'] ?? 'categorias' }}">
    <style>
        @media (min-width: 768px) { .tdg-dz { display: none !important; } }
        @media (max-width: 767.98px) {
            .fi-download-zone-sidebar-page .fi-download-zone-sidebar-layout,
            .fi-download-zone-sidebar-page .fi-download-zone-view-toggle { display: none !important; }
        }
        .tdg-dz { --dz-text: var(--gray-950); --dz-muted: var(--gray-500); --dz-line: var(--gray-200); --dz-card: #fff; margin: 0 -4px; }
        .dark .tdg-dz { --dz-text: #fff; --dz-muted: var(--gray-400); --dz-line: var(--gray-800); --dz-card: var(--gray-900); }
        .tdg-dz * { box-sizing: border-box; }
        .tdg-dz__title { font-size: 18px; font-weight: 700; color: var(--dz-text); margin: 0; }
        .tdg-dz__sub { font-size: 13px; color: var(--dz-muted); margin: 2px 0 0; }
        .tdg-dz__pick { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 18px 8px; margin-top: 18px; }
        .tdg-dz__story { display: flex; flex-direction: column; align-items: center; gap: 6px; background: none; border: 0; padding: 0; cursor: pointer; color: var(--dz-text); -webkit-tap-highlight-color: transparent; min-width: 0; }
        .tdg-dz__ring { width: 78px; height: 78px; border-radius: 50%; padding: 3px; background: linear-gradient(45deg, #f9ce34, #ee2a7b, #6228d7); flex-shrink: 0; transition: transform .15s; }
        .tdg-dz__story:active .tdg-dz__ring { transform: scale(.94); }
        .tdg-dz__ring--off { background: var(--dz-line); }
        .tdg-dz__avatar { width: 100%; height: 100%; border-radius: 50%; border: 3px solid var(--dz-card); background: var(--gray-100); overflow: hidden; display: flex; align-items: center; justify-content: center; color: var(--primary-600); }
        .dark .tdg-dz__avatar { background: var(--gray-800); color: var(--primary-400); }
        .tdg-dz__avatar img { width: 100%; height: 100%; object-fit: cover; }
        .tdg-dz__avatar svg { width: 30px; height: 30px; }
        .tdg-dz__name { font-size: 12px; line-height: 1.2; text-align: center; max-width: 100%; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
        .tdg-dz__count { font-size: 11px; color: var(--dz-muted); margin-top: -4px; }
        .tdg-dz__stories { display: flex; gap: 14px; overflow-x: auto; padding: 4px 4px 12px; scrollbar-width: none; scroll-snap-type: x proximity; }
        .tdg-dz__stories::-webkit-scrollbar { display: none; }
        .tdg-dz__stories .tdg-dz__story { width: 70px; flex-shrink: 0; scroll-snap-align: start; }
        .tdg-dz__stories .tdg-dz__ring { width: 64px; height: 64px; }
        .tdg-dz__stories .tdg-dz__avatar svg { width: 24px; height: 24px; }
        .tdg-dz__profile { display: flex; align-items: center; gap: 16px; padding: 12px 4px 14px; border-top: 1px solid var(--dz-line); }
        .tdg-dz__profile .tdg-dz__ring { width: 84px; height: 84px; }
        .tdg-dz__back { display: inline-flex; align-items: center; gap: 4px; font-size: 13px; font-weight: 600; color: var(--primary-600); background: none; border: 0; padding: 6px 0; cursor: pointer; }
        .dark .tdg-dz__back { color: var(--primary-400); }
        .tdg-dz__grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 2px; margin: 0 -12px; }
        .tdg-dz__tile { position: relative; aspect-ratio: 1 / 1; background: var(--gray-100); border: 0; padding: 0; overflow: hidden; cursor: pointer; -webkit-tap-highlight-color: transparent; }
        .dark .tdg-dz__tile { background: var(--gray-800); }
        .tdg-dz__tile img { width: 100%; height: 100%; object-fit: cover; display: block; transition: opacity .2s; }
        .tdg-dz__tile:active img { opacity: .75; }
        .tdg-dz__badge { position: absolute; top: 6px; right: 6px; font-size: 9px; font-weight: 800; letter-spacing: .04em; color: #fff; background: rgba(0, 0, 0, .55); border-radius: 4px; padding: 2px 4px; }
        .tdg-dz__tile-fallback { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; padding: 8px; font-size: 11px; text-align: center; color: var(--dz-muted); }
        .tdg-dz__empty { text-align: center; padding: 40px 16px; color: var(--dz-muted); font-size: 14px; }
        .tdg-dz__loading { position: fixed; inset: 0; z-index: 60; display: flex; align-items: center; justify-content: center; background: rgba(0, 0, 0, .15); }
        .tdg-dz__spinner { width: 34px; height: 34px; border-radius: 50%; border: 3px solid rgba(255, 255, 255, .5); border-top-color: #fff; animation: tdg-dz-spin .8s linear infinite; }
        @keyframes tdg-dz-spin { to { transform: rotate(360deg); } }
        .tdg-dz__viewer { position: fixed; inset: 0; z-index: 70; background: #000; color: #fff; display: flex; flex-direction: column; touch-action: pan-y; }
        .tdg-dz__bar { display: flex; align-items: center; gap: 10px; padding: max(12px, env(safe-area-inset-top)) 14px 10px; }
        .tdg-dz__icon-btn { width: 40px; height: 40px; border-radius: 50%; border: 0; background: transparent; color: inherit; display: inline-flex; align-items: center; justify-content: center; cursor: pointer; flex-shrink: 0; }
        .tdg-dz__icon-btn svg { width: 26px; height: 26px; }
        .tdg-dz__icon-btn:disabled { opacity: .5; }
        .tdg-dz__stage { position: relative; flex: 1; min-height: 0; display: flex; align-items: center; justify-content: center; user-select: none; }
        .tdg-dz__stage img { max-width: 100%; max-height: 100%; object-fit: contain; }
        .tdg-dz__heart { position: absolute; font-size: 96px; color: #fff; opacity: 0; transform: scale(.4); transition: opacity .25s, transform .25s; pointer-events: none; text-shadow: 0 4px 20px rgba(0, 0, 0, .4); }
        .tdg-dz__heart.is-on { opacity: .95; transform: scale(1); }
        .tdg-dz__foot { padding: 10px 14px max(16px, env(safe-area-inset-bottom)); }
        .tdg-dz__actions { display: flex; align-items: center; gap: 4px; }
        .tdg-dz__like.is-on { color: #ff3040; }
        .tdg-dz__like.is-on svg { fill: currentColor; }
        .tdg-dz__likes { font-size: 14px; font-weight: 700; margin: 4px 0 2px; }
        .tdg-dz__caption { font-size: 14px; line-height: 1.4; margin: 0; max-height: 4.2em; overflow-y: auto; }
        .tdg-dz__toast { position: fixed; left: 50%; bottom: 96px; transform: translateX(-50%); z-index: 80; background: rgba(38, 38, 38, .95); color: #fff; font-size: 13px; padding: 10px 14px; border-radius: 10px; max-width: 90vw; text-align: center; }
    </style>

    <div wire:loading.flex wire:target="selectMobileZone" class="tdg-dz__loading" role="status" aria-label="Cargando categoría">
        <span class="tdg-dz__spinner"></span>
    </div>

    @if ($selected === null)
        {{-- Paso 1: elegir la categoría --}}
        <h2 class="tdg-dz__title">Elige una categoría</h2>
        <p class="tdg-dz__sub">Toca una categoría para ver sus publicaciones.</p>

        @if ($categories === [])
            <p class="tdg-dz__empty">Todavía no hay categorías en la zona de descarga.</p>
        @else
            <div class="tdg-dz__pick">
                @foreach ($categories as $category)
                    <button type="button" class="tdg-dz__story" wire:key="pick-{{ $category['key'] }}" wire:click="selectMobileZone(@js($category['key']))">
                        <span class="tdg-dz__ring {{ $category['count'] === 0 ? 'tdg-dz__ring--off' : '' }}">
                            <span class="tdg-dz__avatar">
                                @if ($category['cover'])
                                    <img src="{{ $category['cover'] }}" alt="" loading="lazy" decoding="async">
                                @elseif ($category['icon'])
                                    <x-filament::icon :icon="$category['icon']" />
                                @endif
                            </span>
                        </span>
                        <span class="tdg-dz__name">{{ $category['label'] }}</span>
                        <span class="tdg-dz__count">{{ $category['count'] }} {{ $category['count'] === 1 ? 'publicación' : 'publicaciones' }}</span>
                    </button>
                @endforeach
            </div>
        @endif
    @else
        {{-- Paso 2: publicaciones de la categoría --}}
        <div
            x-data="{
                posts: @js($posts),
                open: false,
                index: 0,
                heart: false,
                downloading: false,
                sharing: false,
                toast: '',
                lastTap: 0,
                touchX: null,
                get post() { return this.posts[this.index] ?? null },
                show(i) { this.index = i; this.open = true; document.body.style.overflow = 'hidden' },
                close() { this.open = false; document.body.style.overflow = '' },
                next() { if (this.index < this.posts.length - 1) this.index++ },
                prev() { if (this.index > 0) this.index-- },
                notify(message) { this.toast = message; clearTimeout(this._t); this._t = setTimeout(() => this.toast = '', 2600) },
                touchStart(e) { this.touchX = e.changedTouches[0].clientX },
                touchEnd(e) {
                    if (this.touchX === null) return;
                    const dx = e.changedTouches[0].clientX - this.touchX;
                    this.touchX = null;
                    if (Math.abs(dx) > 50) { dx < 0 ? this.next() : this.prev() }
                },
                tap() {
                    const now = Date.now();
                    if (now - this.lastTap < 300) { this.lastTap = 0; this.like(true); return }
                    this.lastTap = now;
                },
                async like(fromDoubleTap = false) {
                    const post = this.post;
                    if (! post) return;
                    if (fromDoubleTap) { this.heart = true; setTimeout(() => this.heart = false, 650); if (post.liked) return }
                    if (post._busy) return;
                    post._busy = true;
                    const was = post.liked;
                    post.liked = ! was;
                    post.likes = Math.max(0, post.likes + (was ? -1 : 1));
                    try {
                        const result = await $wire.toggleDownloadZoneLike(post.id);
                        if (result && typeof result.liked === 'boolean') { post.liked = result.liked; post.likes = Number(result.likes) }
                        else if (result === null) { post.liked = was; post.likes = Math.max(0, post.likes + (was ? 1 : -1)); this.notify('No se pudo registrar el me gusta.') }
                    } catch (error) {
                        post.liked = was;
                        post.likes = Math.max(0, post.likes + (was ? 1 : -1));
                        this.notify('Sin conexión. Intente de nuevo.');
                    } finally { post._busy = false }
                },
                async download() {
                    if (! this.post || this.downloading) return;
                    this.downloading = true;
                    try { await $wire.downloadMobileDocument(this.post.id) }
                    catch (error) { this.notify('No se pudo descargar. Intente de nuevo.') }
                    finally { this.downloading = false }
                },
                async share() {
                    const post = this.post;
                    if (! post || this.sharing) return;
                    this.sharing = true;
                    try {
                        if (navigator.share && post.file) {
                            try {
                                const response = await fetch(post.file, { credentials: 'same-origin' });
                                if (response.ok) {
                                    const blob = await response.blob();
                                    const file = new File([blob], post.filename || 'documento', { type: blob.type || 'application/octet-stream' });
                                    if (navigator.canShare && navigator.canShare({ files: [file] })) {
                                        await navigator.share({ files: [file], title: post.description, text: post.description });
                                        return;
                                    }
                                }
                            } catch (error) {
                                if (error && error.name === 'AbortError') return;
                            }
                            await navigator.share({ title: post.description, text: post.description, url: post.file });
                            return;
                        }
                        if (post.file && navigator.clipboard) {
                            await navigator.clipboard.writeText(post.file);
                            this.notify('Enlace copiado. Péguelo donde quiera compartirlo.');
                            return;
                        }
                        this.notify('Este teléfono no permite compartir desde aquí. Use «Descargar».');
                    } catch (error) {
                        if (! error || error.name !== 'AbortError') this.notify('No se pudo compartir. Intente con «Descargar».');
                    } finally { this.sharing = false }
                },
            }"
            x-on:keydown.escape.window="open && close()"
            x-on:keydown.arrow-right.window="open && next()"
            x-on:keydown.arrow-left.window="open && prev()"
        >
            <div class="tdg-dz__stories" role="tablist" aria-label="Categorías">
                @foreach ($categories as $category)
                    @php($isActive = $category['key'] === $selected['key'])
                    <button
                        type="button"
                        class="tdg-dz__story"
                        role="tab"
                        aria-selected="{{ $isActive ? 'true' : 'false' }}"
                        wire:key="story-{{ $category['key'] }}"
                        @if (! $isActive) wire:click="selectMobileZone(@js($category['key']))" @endif
                        @if ($isActive) x-init="$el.scrollIntoView({ inline: 'center', block: 'nearest' })" @endif
                    >
                        <span class="tdg-dz__ring {{ $isActive ? '' : 'tdg-dz__ring--off' }}">
                            <span class="tdg-dz__avatar">
                                @if ($category['cover'])
                                    <img src="{{ $category['cover'] }}" alt="" loading="lazy" decoding="async">
                                @elseif ($category['icon'])
                                    <x-filament::icon :icon="$category['icon']" />
                                @endif
                            </span>
                        </span>
                        <span class="tdg-dz__name" style="{{ $isActive ? 'font-weight: 700' : '' }}">{{ $category['label'] }}</span>
                    </button>
                @endforeach
            </div>

            <div class="tdg-dz__profile">
                <span class="tdg-dz__ring">
                    <span class="tdg-dz__avatar">
                        @if ($selected['cover'])
                            <img src="{{ $selected['cover'] }}" alt="" decoding="async">
                        @elseif ($selected['icon'])
                            <x-filament::icon :icon="$selected['icon']" />
                        @endif
                    </span>
                </span>
                <div style="min-width: 0">
                    <h2 class="tdg-dz__title" style="overflow-wrap: anywhere">{{ $selected['label'] }}</h2>
                    <p class="tdg-dz__sub"><strong style="color: var(--dz-text)">{{ count($posts) }}</strong> {{ count($posts) === 1 ? 'publicación' : 'publicaciones' }}</p>
                    <button type="button" class="tdg-dz__back" wire:click="selectMobileZone('')">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M15 18l-6-6 6-6" /></svg>
                        Todas las categorías
                    </button>
                </div>
            </div>

            @if ($posts === [])
                <p class="tdg-dz__empty">Esta categoría todavía no tiene publicaciones.</p>
            @else
                <div class="tdg-dz__grid">
                    @foreach ($posts as $i => $post)
                        <button type="button" class="tdg-dz__tile" wire:key="tile-{{ $post['id'] }}" x-on:click="show({{ $i }})" aria-label="Abrir {{ $post['description'] }}">
                            @if ($post['image'])
                                <img src="{{ $post['image'] }}" alt="" loading="{{ $i < 9 ? 'eager' : 'lazy' }}" decoding="async" onerror="this.remove()">
                            @endif
                            <span class="tdg-dz__tile-fallback" @if ($post['image']) style="z-index: -1" @endif>{{ $post['description'] }}</span>
                            @if ($post['is_pdf'])
                                <span class="tdg-dz__badge">PDF</span>
                            @endif
                        </button>
                    @endforeach
                </div>
            @endif

            {{-- Paso 3: publicación a pantalla completa --}}
            <template x-teleport="body">
                <div x-show="open" x-cloak x-transition.opacity class="tdg-dz__viewer" role="dialog" aria-modal="true" aria-label="Publicación">
                    <div class="tdg-dz__bar">
                        <button type="button" class="tdg-dz__icon-btn" x-on:click="close()" aria-label="Volver a la cuadrícula">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M15 18l-6-6 6-6" /></svg>
                        </button>
                        <div style="min-width: 0; flex: 1">
                            <div style="font-size: 15px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis">{{ $selected['label'] }}</div>
                            <div style="font-size: 12px; opacity: .7" x-text="(index + 1) + ' de ' + posts.length"></div>
                        </div>
                    </div>

                    <div class="tdg-dz__stage" x-on:touchstart.passive="touchStart($event)" x-on:touchend="touchEnd($event)" x-on:click="tap()">
                        <template x-if="post && post.image">
                            <img x-bind:src="post.image" x-bind:alt="post.description" draggable="false">
                        </template>
                        <template x-if="post && ! post.image">
                            <div style="padding: 24px; text-align: center; opacity: .8" x-text="post.description"></div>
                        </template>
                        <span class="tdg-dz__heart" x-bind:class="heart && 'is-on'" aria-hidden="true">♥</span>
                    </div>

                    <div class="tdg-dz__foot">
                        <div class="tdg-dz__actions">
                            <button type="button" class="tdg-dz__icon-btn tdg-dz__like" x-bind:class="post && post.liked && 'is-on'" x-bind:aria-pressed="post && post.liked ? 'true' : 'false'" x-on:click="like()" aria-label="Me gusta">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78L12 21.23l8.84-8.84a5.5 5.5 0 0 0 0-7.78Z" /></svg>
                            </button>
                            <button type="button" class="tdg-dz__icon-btn" x-on:click="share()" x-bind:disabled="sharing" aria-label="Compartir">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M22 2 11 13" /><path d="M22 2 15 22l-4-9-9-4 20-7Z" /></svg>
                            </button>
                            <span style="flex: 1"></span>
                            <button type="button" class="tdg-dz__icon-btn" x-on:click="download()" x-bind:disabled="downloading" aria-label="Descargar">
                                <svg x-show="! downloading" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 3v12" /><path d="m7 10 5 5 5-5" /><path d="M5 21h14" /></svg>
                                <span x-show="downloading" x-cloak class="tdg-dz__spinner" style="width: 22px; height: 22px; border-width: 2px"></span>
                            </button>
                        </div>
                        <p class="tdg-dz__likes" x-text="post ? (post.likes === 1 ? '1 me gusta' : post.likes + ' me gusta') : ''"></p>
                        <p class="tdg-dz__caption" x-text="post ? post.description : ''"></p>
                    </div>

                    <div class="tdg-dz__toast" x-show="toast !== ''" x-cloak x-transition.opacity x-text="toast" role="status"></div>
                </div>
            </template>
        </div>
    @endif
</div>
