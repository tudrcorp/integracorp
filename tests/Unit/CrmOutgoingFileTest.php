<?php

declare(strict_types=1);

use App\Models\CrmHandoffEnvelope;
use App\Models\CrmHandoffMessage;
use App\Support\CrmInbox\Audit\CrmAuditTrail;
use App\Support\CrmInbox\CrmHandoffReply;
use App\Support\CrmInbox\CrmOutgoingFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(Tests\TestCase::class);

/*
 * Archivos que el analista adjunta y le envía al cliente (23/12/2026). Escribe: todo dentro de una transacción
 * revertida, con el disco y el bot simulados.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    Storage::fake('local');
    config([
        'crm-inbox.media.disk' => 'local',
        'crm-inbox.outgoing_files.max_mb' => 10,
        'crm-inbox.takeover_url' => 'http://n8n.test/webhook/handoff/takeover',
        'crm-inbox.takeover_key' => 'local-key',
        'crm-inbox.document_url' => '',
    ]);
    Http::fake(['n8n.test/*' => Http::response(['ok' => true, 'message_id' => 'wamid.ARCHIVO'])]);
    $this->tmp = [];
});

afterEach(function (): void {
    DB::rollBack();

    foreach ($this->tmp as $path) {
        @unlink($path);
    }
});

/**
 * Archivo temporal con el contenido dado (como lo deja la subida de Livewire).
 */
function outgoingTemp(string $content): string
{
    $path = tempnam(sys_get_temp_dir(), 'crm-test-');
    file_put_contents($path, $content);
    test()->tmp[] = $path;

    return $path;
}

function outgoingPng(): string
{
    $image = imagecreatetruecolor(4, 4);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

function outgoingJpg(): string
{
    $image = imagecreatetruecolor(4, 4);
    ob_start();
    imagejpeg($image);

    return (string) ob_get_clean();
}

/**
 * @param  array<string, string>  $entries
 */
function outgoingZip(array $entries): string
{
    $path = outgoingTemp('');
    @unlink($path);
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE);

    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }

    $zip->close();

    return (string) file_get_contents($path);
}

function outgoingCase(?int $takenBy): CrmHandoffEnvelope
{
    return CrmHandoffEnvelope::query()->create([
        'handoff_id' => 'test-'.Str::lower(Str::random(10)),
        'phone' => '584141234567',
        'area' => 'operaciones',
        'payload' => ['name' => 'María Pérez'],
        'taken_at' => $takenBy !== null ? now() : null,
        'taken_by' => $takenBy,
    ]);
}

function outgoingAnalyst(): int
{
    return (int) DB::table('users')->where('status', 'ACTIVO')->orderBy('id')->value('id');
}

it('decide el tipo por el contenido y no por el nombre del archivo', function (): void {
    $pdf = CrmOutgoingFile::inspect(outgoingTemp("%PDF-1.4\n%informe\n"), 'Informe médico ñandú.pdf');
    $png = CrmOutgoingFile::inspect(outgoingTemp(outgoingPng()), 'foto.jpg');
    $jpg = CrmOutgoingFile::inspect(outgoingTemp(outgoingJpg()), 'Cédula.JPEG');
    $docx = CrmOutgoingFile::inspect(outgoingTemp(outgoingZip(['word/document.xml' => '<w/>'])), 'carta.docx');
    $xlsx = CrmOutgoingFile::inspect(outgoingTemp(outgoingZip(['xl/workbook.xml' => '<x/>'])), 'tabla.xlsx');

    expect($pdf)->toMatchArray(['ok' => true, 'ext' => 'pdf', 'mime' => 'application/pdf', 'media' => 'document', 'filename' => 'Informe medico nandu.pdf'])
        ->and($png)->toMatchArray(['ok' => true, 'ext' => 'png', 'media' => 'image', 'filename' => 'foto.png'])
        ->and($jpg)->toMatchArray(['ok' => true, 'ext' => 'jpg', 'label' => 'Imagen', 'filename' => 'Cedula.jpg'])
        ->and($docx)->toMatchArray(['ok' => true, 'ext' => 'docx', 'label' => 'Word'])
        ->and($xlsx)->toMatchArray(['ok' => true, 'ext' => 'xlsx', 'label' => 'Excel'])
        ->and($pdf['sha256'])->toBe(hash('sha256', "%PDF-1.4\n%informe\n"));
});

it('rechaza ejecutables disfrazados, Office con macros, archivos vacíos y los que pasan del máximo', function (): void {
    config(['crm-inbox.outgoing_files.max_mb' => 1]);

    expect(CrmOutgoingFile::inspect(outgoingTemp("MZ\x90\x00programa"), 'informe.pdf'))->toBe(['ok' => false, 'reason' => 'file_type'])
        ->and(CrmOutgoingFile::inspect(outgoingTemp('<html><script>x</script>'), 'pagina.pdf'))->toBe(['ok' => false, 'reason' => 'file_type'])
        ->and(CrmOutgoingFile::inspect(outgoingTemp(outgoingZip(['word/document.xml' => '<w/>', 'word/vbaProject.bin' => 'vba'])), 'macro.docx'))->toBe(['ok' => false, 'reason' => 'file_type'])
        ->and(CrmOutgoingFile::inspect(outgoingTemp(outgoingZip(['otro.txt' => 'x'])), 'comprimido.zip'))->toBe(['ok' => false, 'reason' => 'file_type'])
        ->and(CrmOutgoingFile::inspect(outgoingTemp(''), 'vacio.pdf'))->toBe(['ok' => false, 'reason' => 'file_empty'])
        ->and(CrmOutgoingFile::inspect(outgoingTemp('%PDF-'.str_repeat('a', 1024 * 1024)), 'grande.pdf'))->toBe(['ok' => false, 'reason' => 'file_size']);
});

it('solo quien tomó el caso puede enviar archivos', function (): void {
    $analyst = outgoingAnalyst();
    $files = app(CrmOutgoingFile::class);
    $pdf = outgoingTemp("%PDF-1.4\n");

    expect($files->stage(outgoingCase(null), $analyst, (string) Str::uuid(), $pdf, 'a.pdf'))->toBe(['ok' => false, 'reason' => 'not_taken'])
        ->and($files->stage(outgoingCase($analyst + 100000), $analyst, (string) Str::uuid(), $pdf, 'a.pdf'))->toBe(['ok' => false, 'reason' => 'not_mine'])
        ->and($files->stage(outgoingCase($analyst), $analyst, 'no-es-uuid', $pdf, 'a.pdf'))->toBe(['ok' => false, 'reason' => 'invalid'])
        ->and($files->stage(outgoingCase($analyst), $analyst, (string) Str::uuid(), $pdf, 'a.pdf', str_repeat('x', 1025)))->toBe(['ok' => false, 'reason' => 'too_long'])
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('guarda la imagen, la envía como foto con su texto y un doble clic no la duplica', function (): void {
    $analyst = outgoingAnalyst();
    $case = outgoingCase($analyst);
    $id = (string) Str::uuid();
    $png = outgoingPng();
    $files = app(CrmOutgoingFile::class);

    expect($files->stage($case, $analyst, $id, outgoingTemp($png), 'Récipe.png', 'Aquí su récipe'))->toBe(['ok' => true, 'already' => false])
        ->and($files->stage($case, $analyst, $id, outgoingTemp($png), 'Récipe.png', 'Aquí su récipe'))->toBe(['ok' => true, 'already' => true]);

    $message = CrmHandoffMessage::query()->where('message_id', $id)->firstOrFail();

    expect(CrmHandoffMessage::query()->where('handoff_id', $case->handoff_id)->count())->toBe(1)
        ->and($message->kind)->toBe('document')
        ->and($message->body)->toBe('Aquí su récipe')
        ->and($message->meta)->toMatchArray(['upload' => true, 'filename' => 'Recipe.png', 'mime' => 'image/png', 'media' => 'image', 'caption' => 'Aquí su récipe'])
        ->and(Storage::disk('local')->get($message->meta['path']))->toBe($png)
        ->and(str_starts_with($message->meta['path'], 'crm/sent/'))->toBeTrue();

    $sent = app(CrmHandoffReply::class)->deliver($case->refresh(), $id);

    expect($sent['ok'])->toBeTrue()
        ->and($message->refresh()->status)->toBe('sent')
        ->and($message->provider_message_id)->toBe('wamid.ARCHIVO')
        ->and($case->refresh()->first_reply_at)->not->toBeNull();

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/handoff/document')
        && $request['mimetype'] === 'image/png'
        && $request['filename'] === 'Recipe.png'
        && $request['caption'] === 'Aquí su récipe'
        && ! isset($request['pdf_base64'])
        && base64_decode((string) $request['file_base64']) === $png);
});

it('un PDF sin texto sale por pdf_base64 sin caption, como lo entiende el bot anterior', function (): void {
    $analyst = outgoingAnalyst();
    $case = outgoingCase($analyst);
    $id = (string) Str::uuid();

    app(CrmOutgoingFile::class)->stage($case, $analyst, $id, outgoingTemp("%PDF-1.4\n%x\n"), 'Constancia.pdf');
    app(CrmHandoffReply::class)->deliver($case, $id);

    expect(CrmHandoffMessage::query()->where('message_id', $id)->value('body'))->toBe('Constancia.pdf');

    Http::assertSent(fn ($request): bool => $request['caption'] === ''
        && $request['mimetype'] === 'application/pdf'
        && base64_decode((string) $request['pdf_base64']) === "%PDF-1.4\n%x\n");
});

it('si el archivo guardado cambió no se envía y queda para reintentar', function (): void {
    $analyst = outgoingAnalyst();
    $case = outgoingCase($analyst);
    $id = (string) Str::uuid();

    app(CrmOutgoingFile::class)->stage($case, $analyst, $id, outgoingTemp("%PDF-1.4\n"), 'a.pdf');
    $message = CrmHandoffMessage::query()->where('message_id', $id)->firstOrFail();
    Storage::disk('local')->put($message->meta['path'], "%PDF-1.4\nalterado");

    expect(app(CrmHandoffReply::class)->deliver($case, $id))->toBe(['ok' => false, 'reason' => 'missing'])
        ->and($message->refresh()->status)->toBe('failed');

    Http::assertNothingSent();
});

it('el hilo muestra la tarjeta del archivo y la bitácora guarda nombre, tipo, tamaño y huella', function (): void {
    $analyst = outgoingAnalyst();
    $case = outgoingCase($analyst);
    $id = (string) Str::uuid();
    $png = outgoingPng();

    app(CrmOutgoingFile::class)->stage($case, $analyst, $id, outgoingTemp($png), 'foto.png');
    $message = CrmHandoffMessage::query()->where('message_id', $id)->firstOrFail();
    $item = CrmOutgoingFile::item($message);
    $data = CrmAuditTrail::messageData($message);

    expect($item)->toMatchArray(['name' => 'foto.png', 'type_label' => 'Imagen', 'previewable' => true, 'purged' => false])
        ->and($item['url'])->toEndWith('/crm/enviados/'.$message->id)
        ->and($data['file'])->toBe(['name' => 'foto.png', 'mime' => 'image/png', 'size' => strlen($png), 'sha256' => hash('sha256', $png)])
        ->and(array_key_exists('file', CrmAuditTrail::messageData(new CrmHandoffMessage(['direction' => 'out', 'kind' => 'message', 'body' => 'hola']))))->toBeFalse();
});

it('el resguardo borra el archivo viejo del disco y el hilo avisa que ya no está', function (): void {
    $analyst = outgoingAnalyst();
    $case = outgoingCase($analyst);
    $old = (string) Str::uuid();
    $new = (string) Str::uuid();
    $files = app(CrmOutgoingFile::class);

    $files->stage($case, $analyst, $old, outgoingTemp("%PDF-1.4\nviejo"), 'viejo.pdf');
    $files->stage($case, $analyst, $new, outgoingTemp("%PDF-1.4\nnuevo"), 'nuevo.pdf');
    CrmHandoffMessage::query()->where('message_id', $old)->update(['received_at' => now()->subDays(200)]);
    $oldPath = CrmHandoffMessage::query()->where('message_id', $old)->firstOrFail()->meta['path'];

    expect(CrmOutgoingFile::purge(now()->subDays(180), true))->toBe(1)
        ->and(Storage::disk('local')->exists($oldPath))->toBeTrue()
        ->and(CrmOutgoingFile::purge(now()->subDays(180)))->toBe(1)
        ->and(Storage::disk('local')->exists($oldPath))->toBeFalse()
        ->and(CrmOutgoingFile::item(CrmHandoffMessage::query()->where('message_id', $old)->firstOrFail())['purged'])->toBeTrue()
        ->and(CrmOutgoingFile::read(CrmHandoffMessage::query()->where('message_id', $new)->firstOrFail()))->not->toBeNull()
        ->and(CrmOutgoingFile::purge(now()->subDays(180)))->toBe(0);
});
