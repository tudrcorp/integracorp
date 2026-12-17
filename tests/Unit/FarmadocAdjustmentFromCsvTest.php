<?php

declare(strict_types=1);

use App\Filament\Operations\Resources\FarmadocInventoryAdjustments\Pages\ListFarmadocInventoryAdjustments;
use App\Models\FarmadocInventoryAdjustment;
use App\Models\User;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentImport;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Filament\Facades\Filament;
use Livewire\Livewire;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    DB::beginTransaction();
    // Nada de tocar la copia real del inventario ni de hablar con Farmadoc.
    Cache::setDefaultDriver('array');
    Cache::store('array')->flush();
    Storage::fake(config('filesystems.default'));
    Http::swap(new HttpFactory(app('events')));
    config([
        'services.farmadoc.base_url' => 'https://farmadoc.example.test',
        'services.farmadoc.mene_grande_token' => 'token-de-prueba',
    ]);
    $this->dir = sys_get_temp_dir().'/farmadoc-csv-'.uniqid();
    mkdir($this->dir);
    $this->csv = function (string $content): string {
        $path = $this->dir.'/'.uniqid().'.csv';
        file_put_contents($path, $content);

        return $path;
    };
    $this->rows = [
        ['inventory_id' => 1, 'product_id' => 11, 'code' => '7591585271785', 'name' => 'NIFEDIPINA 10MG', 'quantity' => 10, 'cost_price' => 1.5],
        ['inventory_id' => 2, 'product_id' => 12, 'code' => '0730170649005', 'name' => 'DOMPERIDONA 10MG', 'quantity' => 5, 'cost_price' => 0.8],
        ['inventory_id' => 3, 'product_id' => 13, 'code' => '7592616375014', 'name' => 'MELOXICAM 15MG', 'quantity' => 4, 'cost_price' => 0.9],
        ['inventory_id' => 4, 'product_id' => 14, 'code' => '7590000000001', 'name' => 'SIN COSTO', 'quantity' => 0, 'cost_price' => 0],
    ];
});

afterEach(function (): void {
    DB::rollBack();
    array_map('unlink', glob($this->dir.'/*') ?: []);
    @rmdir($this->dir);
});

function fakeFarmadoc(array $rows, ?Closure $onAdjustment = null): void
{
    Http::fake(function (Request $request) use ($rows, $onAdjustment) {
        $url = $request->url();

        if (str_contains($url, '/api/external/visible-branches')) {
            return Http::response(['origin' => ['name' => 'Prueba'], 'data' => [
                ['id' => 72, 'name' => 'INVENT INTERNO - MAPFRE TDG', 'inventory' => true, 'adjustments' => true],
                ['id' => 73, 'name' => 'SIN AJUSTES', 'inventory' => true, 'adjustments' => false],
            ]]);
        }

        if (str_contains($url, '/api/external/inventory/mene-grande')) {
            return Http::response(['branch' => ['id' => 72, 'name' => 'INVENT INTERNO - MAPFRE TDG'], 'data' => $rows]);
        }

        if (str_contains($url, '/api/external/inventory-adjustments') && $request->method() === 'POST') {
            return $onAdjustment !== null ? $onAdjustment($request) : Http::response(['message' => 'no'], 500);
        }

        return Http::response(null, 404);
    });
}

it('lee el csv con punto y coma o coma, ignora ceros y rechaza cantidades raras y códigos en notación científica', function (): void {
    $ok = FarmadocInventoryAdjustmentImport::parseCsv(($this->csv)("\xEF\xBB\xBFCódigo;Cantidad;Descripción\n7591585271785;10;Nifedipina\n730170649005.0;0;Domperidona\n\n"));

    expect($ok['errors'])->toBe([])
        ->and($ok['lines'])->toHaveCount(1)
        ->and($ok['lines'][0])->toMatchArray(['code' => '7591585271785', 'quantity' => 10, 'description' => 'Nifedipina'])
        ->and($ok['skipped'][0])->toMatchArray(['code' => '730170649005', 'reason' => 'Cantidad en cero']);

    $bad = FarmadocInventoryAdjustmentImport::parseCsv(($this->csv)("codigo,cantidad\n7.59159E+12,3\n7591585271785,35 U\n7591585271785,-2\n,4\n7591585271785,100001\n"));

    expect($bad['lines'])->toBe([])
        ->and($bad['errors'])->toHaveCount(5)
        ->and($bad['errors'][0])->toContain('notación científica')
        ->and($bad['errors'][1])->toContain('«35 U» no es un número entero')
        ->and($bad['errors'][3])->toContain('no tiene código');

    expect(FarmadocInventoryAdjustmentImport::parseCsv(($this->csv)("producto;existencia\nX;1\n"))['errors'][0])->toContain('Falta la columna «codigo»')
        ->and(FarmadocInventoryAdjustmentImport::parseCsv($this->dir.'/no-existe.csv')['errors'][0])->toContain('No se puede leer');
});

it('cruza por código (también sin el cero inicial) y detiene repetidos, faltantes y productos sin costo', function (): void {
    $lines = FarmadocInventoryAdjustmentImport::parseCsv(($this->csv)("codigo;cantidad\n7591585271785;10\n730170649005;2\n7592616375014;4\n7592616375014;1\n9999999999999;3\n7590000000001;6\n"))['lines'];

    $plan = FarmadocInventoryAdjustmentImport::plan($lines, $this->rows, mergeDuplicates: false);

    expect(array_column($plan['items'], 'product_id'))->toBe([11, 12, 13, 14])
        ->and($plan['items'][0])->toMatchArray(['quantity' => 10, 'stock_before' => 10.0, 'stock_after' => 20.0])
        ->and($plan['items'][1]['name'])->toBe('DOMPERIDONA 10MG')
        ->and($plan['missing'][0])->toMatchArray(['code' => '9999999999999', 'quantity' => 3])
        ->and($plan['duplicates'])->toHaveCount(1)
        ->and($plan['duplicates'][0])->toContain('MELOXICAM 15MG')
        ->and($plan['needs_cost'])->toHaveCount(1)
        ->and($plan['needs_cost'][0])->toContain('SIN COSTO');

    $merged = FarmadocInventoryAdjustmentImport::plan($lines, $this->rows, mergeDuplicates: true);

    expect($merged['duplicates'])->toBe([])
        ->and($merged['items'][2])->toMatchArray(['quantity' => 5, 'stock_after' => 9.0, 'lines' => [4, 5]]);

    $ambiguous = FarmadocInventoryAdjustmentImport::plan($lines, [...$this->rows, ['product_id' => 99, 'code' => '7591585271785', 'name' => 'OTRO', 'quantity' => 1]], mergeDuplicates: true);

    expect($ambiguous['ambiguous'])->toHaveCount(1)
        ->and($ambiguous['ambiguous'][0])->toContain('2 productos');
});

it('solo muestra la vista previa sin --apply y no envía nada a Farmadoc', function (): void {
    fakeFarmadoc($this->rows);
    $file = ($this->csv)("codigo;cantidad\n7591585271785;10\n730170649005;2\n");

    $this->artisan('farmadoc:adjustment-from-csv', ['file' => $file, '--branch' => 72, '--notes' => 'Carga de prueba'])
        ->expectsOutputToContain('Resumen: 2 productos, 12 unidades a sumar')
        ->expectsOutputToContain('Vista previa: no se envió nada')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    expect(FarmadocInventoryAdjustment::query()->where('notes', 'like', 'Carga de prueba%')->exists())->toBeFalse();
});

it('no aplica si hay códigos faltantes, repetidos o la sucursal no admite ajustes', function (): void {
    fakeFarmadoc($this->rows);
    $file = ($this->csv)("codigo;cantidad\n7591585271785;10\n7592616375014;1\n7592616375014;1\n9999999999999;3\n");

    $this->artisan('farmadoc:adjustment-from-csv', ['file' => $file, '--branch' => 72, '--notes' => 'Carga de prueba', '--apply' => true, '--user' => User::query()->value('email')])
        ->expectsOutputToContain('No se puede aplicar todavía')
        ->expectsOutputToContain('son el mismo producto «MELOXICAM 15MG»')
        ->expectsOutputToContain('--skip-missing')
        ->assertFailed();

    $this->artisan('farmadoc:adjustment-from-csv', ['file' => $file, '--branch' => 73, '--notes' => 'Carga de prueba'])
        ->expectsOutputToContain('no la tiene habilitada para ajustes')
        ->assertFailed();

    $this->artisan('farmadoc:adjustment-from-csv', ['file' => $file, '--branch' => 72, '--notes' => 'Carga de prueba', '--reason' => 'vencido_minus'])
        ->expectsOutputToContain('El motivo debe ser de aumento')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});

it('aplica con confirmación, deja el ajuste aplicado y no permite usar el mismo archivo dos veces', function (): void {
    $sent = [];
    fakeFarmadoc($this->rows, function (Request $request) use (&$sent) {
        $sent[] = $request->data();

        return Http::response(['data' => [
            'reference' => $request->data()['reference'],
            'branch_id' => 72,
            'lines' => array_map(fn (array $item): array => ['product_id' => $item['product_id'], 'quantity_delta' => $item['quantity'], 'quantity_before' => 0, 'quantity_after' => $item['quantity']], $request->data()['items']),
        ]]);
    });

    $email = User::query()->whereNotNull('email')->value('email');
    $file = ($this->csv)("codigo;cantidad\n7591585271785;10\n7592616375014;1\n7592616375014;2\n9999999999999;3\n");
    $arguments = ['file' => $file, '--branch' => 72, '--notes' => 'Carga de prueba CSV', '--apply' => true, '--user' => $email, '--merge-duplicates' => true, '--skip-missing' => true];

    $this->artisan('farmadoc:adjustment-from-csv', $arguments)
        ->expectsConfirmation('¿Sumar 13 unidades en 2 productos de INVENT INTERNO - MAPFRE TDG con motivo «Cargo de inventario (+)»?', 'no')
        ->expectsOutputToContain('Cancelado: no se envió nada.')
        ->assertFailed();

    expect($sent)->toBe([]);

    $this->artisan('farmadoc:adjustment-from-csv', $arguments)
        ->expectsConfirmation('¿Sumar 13 unidades en 2 productos de INVENT INTERNO - MAPFRE TDG con motivo «Cargo de inventario (+)»?', 'yes')
        ->expectsOutputToContain('aplicado: Farmadoc sumó 13 unidades en 2 productos')
        ->assertSuccessful();

    $adjustment = FarmadocInventoryAdjustment::query()->latest('id')->firstOrFail();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['branch_id'])->toBe(72)
        ->and($sent[0]['reason'])->toBe('cargo_inventario_plus')
        ->and($sent[0]['items'])->toBe([['product_id' => 11, 'quantity' => 10], ['product_id' => 13, 'quantity' => 3]])
        ->and($adjustment->status)->toBe(FarmadocInventoryAdjustment::STATUS_APPLIED)
        ->and((float) $adjustment->units_count)->toBe(13.0)
        ->and($adjustment->notes)->toContain(FarmadocInventoryAdjustmentImport::fingerprint(hash_file('sha256', $file)));

    $this->artisan('farmadoc:adjustment-from-csv', $arguments)
        ->expectsOutputToContain('ya se usó en el ajuste '.$adjustment->adjustment_number)
        ->assertFailed();

    expect($sent)->toHaveCount(1);
});

it('si Farmadoc no responde deja el ajuste en «Enviando» y manda a reintentar desde la pantalla', function (): void {
    fakeFarmadoc($this->rows, fn () => Http::response(['message' => 'caído'], 503));
    $file = ($this->csv)("codigo;cantidad\n7591585271785;10\n");

    $this->artisan('farmadoc:adjustment-from-csv', ['file' => $file, '--branch' => 72, '--notes' => 'Carga de prueba caída', '--apply' => true, '--user' => User::query()->whereNotNull('email')->value('email')])
        ->expectsConfirmation('¿Sumar 10 unidades en 1 productos de INVENT INTERNO - MAPFRE TDG con motivo «Cargo de inventario (+)»?', 'yes')
        ->expectsOutputToContain('«Reintentar envío»')
        ->assertFailed();

    expect(FarmadocInventoryAdjustment::query()->latest('id')->value('status'))->toBe(FarmadocInventoryAdjustment::STATUS_SENDING);

    $this->artisan('farmadoc:adjustment-from-csv', ['file' => $file, '--branch' => 72, '--notes' => 'Carga de prueba caída', '--apply' => true, '--user' => User::query()->whereNotNull('email')->value('email')])
        ->expectsOutputToContain('ya se usó en el ajuste')
        ->assertFailed();
});

/**
 * Excel mínimo: código como número (como lo guarda Excel), textos compartidos, texto en línea y una
 * fila oculta por filtro.
 */
function buildXlsx(string $path): void
{
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Medicamentos" sheetId="1" r:id="rId7"/><sheet name="Resumen" sheetId="2" r:id="rId8"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId8" Type="ws" Target="worksheets/sheet2.xml"/><Relationship Id="rId7" Type="ws" Target="/xl/worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>N.°</t></si><si><t>Código</t></si><si><r><t>Descripción </t></r><r><t>del producto</t></r><rPh><t>X</t></rPh></si><si><t>Cantidad</t></si><si><t>0730170649005</t></si><si><t>DOMPERIDONA</t></si><si><t>35 U</t></si></sst>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        .'<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c><c r="D1" t="s"><v>3</v></c></row>'
        .'<row r="2" hidden="1"><c r="A2"><v>1</v></c><c r="B2"><v>7591585271785</v></c><c r="C2" t="inlineStr"><is><t>NIFEDIPINA</t></is></c><c r="D2"><v>10</v></c></row>'
        .'<row r="3"><c r="A3"><v>2</v></c><c r="B3" t="s"><v>4</v></c><c r="C3" t="s"><v>5</v></c><c r="D3"><v>2</v></c></row>'
        .'<row r="4"><c r="A4"><v>3</v></c><c r="B4"><v>7592616375014</v></c><c r="D4" t="s"><v>6</v></c></row>'
        .'<row r="5"><c r="B5"><v>7.5926163750140E12</v></c><c r="D5"><v>0</v></c></row>'
        .'</sheetData></worksheet>');
    $zip->addFromString('xl/worksheets/sheet2.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>otra hoja</t></is></c></row></sheetData></worksheet>');
    $zip->close();
}

it('lee la primera hoja de un .xlsx: códigos numéricos exactos, filas ocultas y errores por fila', function (): void {
    buildXlsx($path = $this->dir.'/carga.xlsx');

    $parsed = FarmadocInventoryAdjustmentImport::parseFile($path, 'MEDICAMENTOS NO CUBIERTOS.xlsx');

    expect(array_column($parsed['lines'], 'code'))->toBe(['7591585271785', '0730170649005'])
        ->and($parsed['lines'][0])->toMatchArray(['line' => 2, 'quantity' => 10, 'description' => 'NIFEDIPINA'])
        ->and($parsed['lines'][1]['description'])->toBe('DOMPERIDONA')
        ->and($parsed['errors'])->toBe(['Fila 4 (7592616375014): la cantidad «35 U» no es un número entero.'])
        ->and($parsed['skipped'][0])->toMatchArray(['line' => 5, 'code' => '7592616375014']);

    expect(FarmadocInventoryAdjustmentImport::parseFile($path, 'viejo.xls')['errors'][0])->toContain('.xls (Excel 97-2003)')
        ->and(FarmadocInventoryAdjustmentImport::parseFile($path, 'foto.png')['errors'][0])->toContain('.xlsx o .csv')
        ->and(FarmadocInventoryAdjustmentImport::parseFile(($this->csv)('no es un zip'), 'falso.xlsx')['errors'][0])->toContain('no es un Excel .xlsx válido');
});

/**
 * Llena la modal campo por campo, el archivo primero (como en el navegador).
 *
 * @param  array<string, mixed>  $data
 */
function fillImport(mixed $page, array $data): void
{
    foreach ($data as $field => $value) {
        $page->set('mountedActions.0.data.'.$field, $value);
    }
}

function importAnalyst(): User
{
    $user = User::factory()->create([
        'email' => 'qa.import.'.uniqid().'@tudrencasa.com',
        'status' => 'ACTIVO',
        'departament' => ['SUPERADMIN', 'OPERACIONES'],
    ]);
    test()->actingAs($user);
    Filament::setCurrentPanel('operations');

    return $user;
}

it('la pantalla muestra la vista previa y no deja aplicar con códigos faltantes sin marcarlo', function (): void {
    fakeFarmadoc($this->rows);
    importAnalyst();

    Livewire::test(ListFarmadocInventoryAdjustments::class)
        ->mountAction('importAdjustment')
        ->tap(fn ($page) => fillImport($page, [
            'file' => UploadedFile::fake()->createWithContent('carga.csv', "codigo;cantidad;descripcion\n7591585271785;10;Nifedipina\n9999999999999;3;No existe\n7590000000001;0;Cero\n"),
            'branch_id' => 72,
            'reason' => 'cargo_inventario_plus',
            'notes' => 'Carga de prueba UI',
        ]))
        ->assertMountedActionModalSee('Suma 10')
        ->assertMountedActionModalSee('NIFEDIPINA 10MG')
        ->assertMountedActionModalSee('Todavía no se puede aplicar')
        ->assertMountedActionModalSee('9999999999999')
        ->assertMountedActionModalSee('En cero, no se suman (1)')
        ->callMountedAction()
        ->assertNotified('Todavía no se puede aplicar');

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    expect(FarmadocInventoryAdjustment::query()->where('notes', 'like', 'Carga de prueba UI%')->exists())->toBeFalse();
});

it('la pantalla aplica un solo ajuste con el archivo y bloquea volver a cargarlo', function (): void {
    $sent = [];
    fakeFarmadoc($this->rows, function (Request $request) use (&$sent) {
        $sent[] = $request->data();

        return Http::response(['data' => ['reference' => $request->data()['reference'], 'branch_id' => 72, 'lines' => []]]);
    });
    importAnalyst();
    $content = "codigo;cantidad\n7591585271785;10\n7592616375014;1\n7592616375014;2\n9999999999999;3\n";
    $form = [
        'branch_id' => 72,
        'reason' => 'cargo_inventario_plus',
        'merge_duplicates' => true,
        'skip_missing' => true,
        'notes' => 'Carga de prueba UI',
    ];
    $file = fn (): array => ['file' => UploadedFile::fake()->createWithContent('carga.csv', $content)];

    Livewire::test(ListFarmadocInventoryAdjustments::class)
        ->mountAction('importAdjustment')
        ->tap(fn ($page) => fillImport($page, [...$file(), ...$form]))
        ->assertMountedActionModalSee('Todo listo')
        ->assertMountedActionModalSee('Suma 13')
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Ajuste '.FarmadocInventoryAdjustment::query()->latest('id')->value('adjustment_number').' aplicado');

    $adjustment = FarmadocInventoryAdjustment::query()->latest('id')->firstOrFail();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['items'])->toBe([['product_id' => 11, 'quantity' => 10], ['product_id' => 13, 'quantity' => 3]])
        ->and($adjustment->status)->toBe(FarmadocInventoryAdjustment::STATUS_APPLIED)
        ->and($adjustment->notes)->toContain('Carga de prueba UI [archivo ');

    Livewire::test(ListFarmadocInventoryAdjustments::class)
        ->mountAction('importAdjustment')
        ->tap(fn ($page) => fillImport($page, [...$file(), ...$form]))
        ->assertMountedActionModalSee('ya se aplicó en el ajuste '.$adjustment->adjustment_number)
        ->callMountedAction()
        ->assertNotified('Este archivo ya se aplicó');

    expect($sent)->toHaveCount(1);
});

it('un costo en 0 cuenta como sin costo: usa el de Farmadoc o lo pide, nunca carga costo 0 (17/12/2026)', function (): void {
    $parsed = FarmadocInventoryAdjustmentImport::parseCsv(($this->csv)("codigo;cantidad;descripcion;costo_unitario\n7591585271785;10;Nifedipina;0\n0730170649005;2;Domperidona;0,00\n7590000000001;3;Sin costo;0\n7592616375014;1;Meloxicam;-1\n"));

    expect($parsed['lines'])->toHaveCount(3)
        ->and(array_column($parsed['lines'], 'unit_cost'))->toBe([null, null, null])
        ->and($parsed['errors'])->toHaveCount(1)
        ->and($parsed['errors'][0])->toContain('«-1» no es un monto válido');

    $plan = FarmadocInventoryAdjustmentImport::plan($parsed['lines'], $this->rows, false);

    expect($plan['needs_cost'])->toHaveCount(1)
        ->and($plan['needs_cost'][0])->toContain('SIN COSTO', 'no tiene costo en Farmadoc')
        ->and(collect($plan['items'])->firstWhere('code', '7591585271785')['unit_cost'])->toBeNull();
});
