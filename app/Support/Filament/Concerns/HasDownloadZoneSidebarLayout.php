<?php

namespace App\Support\Filament\Concerns;

use App\Models\DownloadZone;
use App\Models\DownloadZoneLike;
use App\Models\User;
use App\Support\DownloadZoneDocumentDownloader;
use App\Support\Storefront\StorefrontDownloadZoneCatalog;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Zona de descarga de todos los paneles. En escritorio: carpetas a la izquierda y documentos en tabla.
 * En el teléfono, estilo Instagram: primero se elige la categoría (círculos), luego su cuadrícula de
 * publicaciones de 3 columnas, y cada publicación se abre a pantalla completa con Me gusta, Descargar
 * y Compartir ({@see resources/views/filament/download-zone/mobile-feed.blade.php}).
 */
trait HasDownloadZoneSidebarLayout
{
    public string $documentsView = 'grid';

    /** Categoría elegida en el teléfono (llave de pestaña: zone_ID o todos); vacía = elegir categoría. */
    #[Url(as: 'categoria', except: '')]
    public string $mobileZone = '';

    /** @var array{categories: list<array<string, mixed>>, selected: array<string, mixed>|null, posts: list<array<string, mixed>>}|null */
    private ?array $mobileFeedCache = null;

    public function setDocumentsView(string $view): void
    {
        if (! in_array($view, ['list', 'grid'], true)) {
            return;
        }

        $this->documentsView = $view;
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                View::make('filament.download-zone.mobile-feed')
                    ->viewData(fn (): array => ['feed' => $this->mobileFeed()])
                    ->columnSpanFull(),
                Flex::make([
                    $this->getTabsContentComponent(),
                    EmbeddedTable::make()->grow(),
                ])
                    ->from('md')
                    ->verticallyAlignStart()
                    ->extraAttributes([
                        'class' => 'fi-download-zone-sidebar-layout',
                    ])
                    ->columnSpanFull(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
            ]);
    }

    public function getTabsContentComponent(): Component
    {
        $tabs = $this->getCachedTabs();

        return Tabs::make('Carpetas')
            ->livewireProperty('activeTab')
            ->contained(false)
            ->vertical()
            ->scrollable(false)
            ->extraAttributes([
                'class' => 'fi-download-zone-sidebar',
            ])
            ->tabs($tabs)
            ->hidden(empty($tabs))
            ->grow(false);
    }

    /**
     * Elegir (o soltar, con '') la categoría en el teléfono. También mueve la pestaña de escritorio,
     * para que «Editar orden» actúe sobre la misma categoría.
     */
    public function selectMobileZone(string $key): void
    {
        if ($key === '') {
            $this->mobileZone = '';

            return;
        }

        if (! array_key_exists($key, $this->getCachedTabs())) {
            return;
        }

        $this->mobileZone = $key;
        $this->activeTab = $key;
        $this->mobileFeedCache = null;
    }

    /**
     * @return array{id: int, liked: bool, likes: int}|null
     */
    public function toggleDownloadZoneLike(int $id): ?array
    {
        $user = Auth::user();
        $this->skipRender();

        if (! $user instanceof User || ! $this->downloadZoneQuery()->whereKey($id)->exists()) {
            return null;
        }

        return StorefrontDownloadZoneCatalog::toggleLike($user, $id);
    }

    /**
     * Descarga desde el teléfono, con la misma traza de auditoría que la tabla de Agentes.
     */
    public function downloadMobileDocument(int $id): ?StreamedResponse
    {
        $record = $this->downloadZoneQuery()->whereKey($id)->first();

        if (! $record instanceof DownloadZone) {
            return null;
        }

        return DownloadZoneDocumentDownloader::download($record, Filament::getCurrentOrDefaultPanel()->getId());
    }

    /**
     * @return array{categories: list<array{key: string, label: string, count: int, cover: string|null, icon: mixed}>, selected: array{key: string, label: string, count: int, cover: string|null, icon: mixed}|null, posts: list<array{id: int, description: string, image: string|null, file: string|null, filename: string, is_pdf: bool, liked: bool, likes: int}>}
     */
    public function mobileFeed(): array
    {
        if ($this->mobileFeedCache !== null) {
            return $this->mobileFeedCache;
        }

        $tabs = $this->getCachedTabs();
        $zoneIds = [];

        foreach (array_keys($tabs) as $key) {
            if (str_starts_with((string) $key, 'zone_')) {
                $zoneIds[] = (int) substr((string) $key, 5);
            }
        }

        $counts = $zoneIds === [] ? collect() : $this->downloadZoneQuery()
            ->whereIn('zone_id', $zoneIds)
            ->selectRaw('zone_id, COUNT(*) as aggregate')
            ->groupBy('zone_id')
            ->pluck('aggregate', 'zone_id');

        // Portada de cada categoría: la imagen de su primera publicación.
        $covers = $zoneIds === [] ? collect() : $this->downloadZoneQuery()
            ->whereIn('zone_id', $zoneIds)
            ->whereNotNull('image_icon')
            ->where('image_icon', '!=', '')
            ->orderBy('position')
            ->orderBy('id')
            ->get(['zone_id', 'image_icon'])
            ->unique('zone_id')
            ->mapWithKeys(fn (DownloadZone $record): array => [(int) $record->zone_id => self::publicUrl($record->image_icon)]);

        $categories = [];

        foreach ($tabs as $key => $tab) {
            /** @var Tab $tab */
            $zoneId = str_starts_with((string) $key, 'zone_') ? (int) substr((string) $key, 5) : null;
            $label = (string) $tab->getLabel();

            $categories[] = [
                'key' => (string) $key,
                'label' => $zoneId === null && mb_strtoupper($label) === 'TODOS' ? 'Todos' : $label,
                'count' => $zoneId !== null ? (int) ($counts[$zoneId] ?? 0) : (int) $counts->sum(),
                'cover' => $zoneId !== null ? ($covers[$zoneId] ?? null) : $covers->first(),
                'icon' => $tab->getIcon(),
            ];
        }

        $selected = null;

        foreach ($categories as $category) {
            if ($category['key'] === $this->mobileZone) {
                $selected = $category;
            }
        }

        return $this->mobileFeedCache = [
            'categories' => $categories,
            'selected' => $selected,
            'posts' => $selected !== null ? $this->mobilePosts($selected['key'], $zoneIds) : [],
        ];
    }

    /**
     * @return array<string>
     */
    public function getPageClasses(): array
    {
        return [
            'fi-resource-list-records-page',
            'fi-resource-'.str_replace('/', '-', $this->getResource()::getSlug(Filament::getCurrentOrDefaultPanel())),
            'fi-download-zone-sidebar-page',
        ];
    }

    /**
     * @param  list<int>  $zoneIds  categorías visibles en este panel
     * @return list<array{id: int, description: string, image: string|null, file: string|null, filename: string, is_pdf: bool, liked: bool, likes: int}>
     */
    private function mobilePosts(string $key, array $zoneIds): array
    {
        $query = $this->downloadZoneQuery();

        if (str_starts_with($key, 'zone_')) {
            $query->where('zone_id', (int) substr($key, 5));
        } else {
            $query->whereIn('zone_id', $zoneIds)->orderBy('zone_id');
        }

        $records = $query->orderBy('position')->orderBy('id')->limit(500)->get(['id', 'zone_id', 'description', 'document', 'image_icon']);
        $ids = $records->modelKeys();

        $likes = $ids === [] ? collect() : DownloadZoneLike::query()
            ->whereIn('download_zone_id', $ids)
            ->selectRaw('download_zone_id, COUNT(*) as aggregate')
            ->groupBy('download_zone_id')
            ->pluck('aggregate', 'download_zone_id');

        $liked = $ids === [] || Auth::id() === null ? [] : array_flip(DownloadZoneLike::query()
            ->where('user_id', Auth::id())
            ->whereIn('download_zone_id', $ids)
            ->pluck('download_zone_id')
            ->all());

        return $records->map(fn (DownloadZone $record): array => [
            'id' => (int) $record->id,
            'description' => (string) $record->description,
            'image' => self::publicUrl($record->image_icon),
            'file' => self::publicUrl($record->document),
            'filename' => basename((string) $record->document),
            'is_pdf' => str_ends_with(mb_strtolower((string) $record->document), '.pdf'),
            'liked' => isset($liked[$record->id]),
            'likes' => (int) ($likes[$record->id] ?? 0),
        ])->values()->all();
    }

    /**
     * Mismos documentos que ve la tabla de este panel.
     *
     * @return \Illuminate\Database\Eloquent\Builder<DownloadZone>
     */
    private function downloadZoneQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return $this->getResource()::getEloquentQuery();
    }

    private static function publicUrl(mixed $path): ?string
    {
        $path = ltrim(trim((string) $path), '/');

        return $path !== '' ? Storage::disk('public')->url($path) : null;
    }
}
