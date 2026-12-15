<?php

declare(strict_types=1);

use App\Filament\Business\Resources\DownloadZones\Pages\ListDownloadZones as BusinessListDownloadZones;
use App\Filament\Operations\Resources\DownloadZones\Pages\ListDownloadZones as OperationsListDownloadZones;
use App\Models\DownloadZone;
use App\Models\DownloadZoneLike;
use App\Models\User;
use App\Models\Zone;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    DB::beginTransaction();
    $this->user = User::factory()->create([
        'email' => 'qa.dz.'.uniqid().'@tudrencasa.com',
        'status' => 'ACTIVO',
        'departament' => ['SUPERADMIN', 'NEGOCIOS', 'OPERACIONES'],
    ]);
    $this->actingAs($this->user);
    $this->zone = Zone::query()->create(['zone' => 'QA Instagram '.uniqid(), 'code' => 'QA-'.uniqid(), 'position' => 9999]);
    $this->posts = collect([
        ['description' => 'Banner Navidad', 'document' => 'download-zone/qa-banner.png', 'image_icon' => 'download-zone/qa-banner.png'],
        ['description' => 'Brochure planes <b>2027</b>', 'document' => 'download-zone/qa-brochure.pdf', 'image_icon' => 'download-zone/qa-brochure.png'],
    ])->map(fn (array $data, int $i): DownloadZone => DownloadZone::query()->create([...$data, 'zone_id' => $this->zone->id, 'position' => $i + 1, 'status' => 'ACTIVO']));
});

afterEach(fn () => DB::rollBack());

it('en el teléfono primero pide la categoría y luego muestra su cuadrícula tipo Instagram', function (): void {
    Filament::setCurrentPanel('business');
    $key = 'zone_'.$this->zone->id;

    $page = Livewire::test(BusinessListDownloadZones::class)
        ->assertSee('Elige una categoría')
        ->assertSee($this->zone->zone)
        ->assertSee('2 publicaciones')
        ->assertDontSee('Todas las categorías');

    $feed = $page->instance()->mobileFeed();
    $category = collect($feed['categories'])->firstWhere('key', $key);

    expect($feed['selected'])->toBeNull()
        ->and($feed['posts'])->toBe([])
        ->and($category['count'])->toBe(2)
        ->and($category['cover'])->toBe(Storage::disk('public')->url('download-zone/qa-banner.png'));

    $page->call('selectMobileZone', $key)
        ->assertSet('mobileZone', $key)
        ->assertSet('activeTab', $key)
        ->assertSee('Todas las categorías')
        ->assertSee('Banner Navidad')
        ->assertSee('PDF')
        ->assertDontSee('<b>2027</b>', false);

    $posts = $page->instance()->mobileFeed()['posts'];

    expect(array_column($posts, 'description'))->toBe(['Banner Navidad', 'Brochure planes <b>2027</b>'])
        ->and($posts[1])->toMatchArray(['is_pdf' => true, 'filename' => 'qa-brochure.pdf', 'liked' => false, 'likes' => 0])
        ->and($posts[0]['is_pdf'])->toBeFalse();

    $page->call('selectMobileZone', '')->assertSet('mobileZone', '')->assertSee('Elige una categoría');
});

it('ignora categorías que no existen en el panel', function (): void {
    Filament::setCurrentPanel('business');

    Livewire::test(BusinessListDownloadZones::class)
        ->call('selectMobileZone', 'zone_999999999')
        ->assertSet('mobileZone', '')
        ->call('selectMobileZone', "zone_1' OR 1=1")
        ->assertSet('mobileZone', '');
});

it('da y quita me gusta solo a documentos del panel', function (): void {
    Filament::setCurrentPanel('operations');
    $post = $this->posts[0];

    $page = Livewire::test(OperationsListDownloadZones::class);

    expect($page->instance()->toggleDownloadZoneLike($post->id))->toBe(['id' => $post->id, 'liked' => true, 'likes' => 1])
        ->and(DownloadZoneLike::query()->where('download_zone_id', $post->id)->where('user_id', $this->user->id)->exists())->toBeTrue()
        ->and($page->instance()->toggleDownloadZoneLike($post->id))->toBe(['id' => $post->id, 'liked' => false, 'likes' => 0])
        ->and($page->instance()->toggleDownloadZoneLike(999999999))->toBeNull();
});

it('descarga el documento y avisa si el archivo no existe', function (): void {
    Filament::setCurrentPanel('operations');
    Storage::fake('public');
    Storage::disk('public')->put('download-zone/qa-brochure.pdf', '%PDF-1.4 prueba');

    Livewire::test(OperationsListDownloadZones::class)
        ->call('downloadMobileDocument', $this->posts[1]->id)
        ->assertFileDownloaded('qa-brochure.pdf');

    Livewire::test(OperationsListDownloadZones::class)
        ->call('downloadMobileDocument', $this->posts[0]->id)
        ->assertNotified('Archivo no disponible');

    expect(Livewire::test(OperationsListDownloadZones::class)->instance()->downloadMobileDocument(999999999))->toBeNull();
});

it('todas las páginas de zona de descarga usan el diseño móvil compartido', function (string $panel): void {
    $source = file_get_contents(dirname(__DIR__, 2)."/app/Filament/{$panel}/Resources/DownloadZones/Pages/ListDownloadZones.php");
    $trait = file_get_contents(dirname(__DIR__, 2).'/app/Support/Filament/Concerns/HasDownloadZoneSidebarLayout.php');

    expect($source)->toContain('use HasDownloadZoneSidebarLayout;')
        ->and($trait)->toContain("View::make('filament.download-zone.mobile-feed')");
})->with(['Business', 'Agents', 'Master', 'General', 'Operations', 'Administration', 'Marketing']);
