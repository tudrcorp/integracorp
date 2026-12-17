<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Models\FarmadocInventoryAdjustment;
use Throwable;
use XMLReader;
use ZipArchive;

/**
 * Arma un ajuste de inventario TDG (aumento) a partir de un archivo CSV o Excel (.xlsx) con código y
 * cantidad, para cargas grandes que a mano serían propensas a errores. Lo usan la pantalla «Cargar
 * desde archivo» de Ajustes de Inventario y el comando farmadoc:adjustment-from-csv.
 *
 * Solo prepara y valida; el ajuste se guarda y se envía con {@see FarmadocInventoryAdjustmentSubmitter}.
 * Regla general: ante cualquier duda (código repetido, código que no está, cantidad rara, producto
 * sin costo) se detiene y lo informa; nunca adivina.
 */
final class FarmadocInventoryAdjustmentImport
{
    public const MAX_FILE_BYTES = 2_000_000;

    /** Filas de datos que se leen como máximo (un ajuste admite 200 productos; el resto suele ser ceros o faltantes). */
    public const MAX_ROWS = 1000;

    /** Tamaño máximo descomprimido de una hoja o de los textos de un .xlsx (evita archivos inflados). */
    private const MAX_XML_BYTES = 30_000_000;

    public const TEMPLATE = "codigo;cantidad;descripcion;costo_unitario\n7591585271785;10;NIFEDIPINA 10MG X30 COMP;\n";

    /**
     * @return array{lines: list<array{line: int, code: string, quantity: int, description: string, unit_cost: string|null}>, skipped: list<array{line: int, code: string, description: string, reason: string}>, errors: list<string>}
     */
    public static function parseFile(string $path, ?string $originalName = null): array
    {
        $extension = mb_strtolower(pathinfo($originalName ?? $path, PATHINFO_EXTENSION));

        return match ($extension) {
            'xlsx' => self::parseXlsx($path),
            'csv', 'txt' => self::parseCsv($path),
            'xls' => self::failure('El formato .xls (Excel 97-2003) no se puede leer. Guárdelo como «Libro de Excel (.xlsx)» o CSV.'),
            default => self::failure('El archivo debe ser .xlsx o .csv.'),
        };
    }

    /**
     * @return array{lines: list<array{line: int, code: string, quantity: int, description: string, unit_cost: string|null}>, skipped: list<array{line: int, code: string, description: string, reason: string}>, errors: list<string>}
     */
    public static function parseCsv(string $path): array
    {
        if (($problem = self::fileProblem($path)) !== null) {
            return self::failure($problem);
        }

        $content = (string) file_get_contents($path);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;

        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $delimiter = null;
        $rows = [];

        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $index => $raw) {
            if (trim($raw) === '') {
                continue;
            }

            $delimiter ??= substr_count($raw, ';') > substr_count($raw, ',') ? ';' : ',';
            $rows[$index + 1] = array_map(fn (?string $cell): string => (string) $cell, str_getcsv($raw, $delimiter, '"', ''));
        }

        return self::parseRows($rows);
    }

    /**
     * Primera hoja del libro, todas sus filas (también las ocultas por un filtro).
     *
     * @return array{lines: list<array{line: int, code: string, quantity: int, description: string, unit_cost: string|null}>, skipped: list<array{line: int, code: string, description: string, reason: string}>, errors: list<string>}
     */
    public static function parseXlsx(string $path): array
    {
        if (($problem = self::fileProblem($path)) !== null) {
            return self::failure($problem);
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return self::failure('El archivo no es un Excel .xlsx válido. Ábralo en Excel y guárdelo de nuevo como .xlsx o CSV.');
        }

        try {
            $sheetPath = self::firstSheetPath($zip);

            if ($sheetPath === null) {
                return self::failure('El Excel no tiene hojas.');
            }

            $strings = self::sharedStrings($zip);
            $sheetXml = self::zipEntry($zip, $sheetPath);

            if ($sheetXml === null) {
                return self::failure('No se pudo leer la primera hoja del Excel.');
            }

            return self::parseRows(self::sheetRows($sheetXml, $strings));
        } catch (Throwable $exception) {
            report($exception);

            return self::failure('No se pudo leer el Excel. Guárdelo de nuevo como .xlsx o CSV e intente otra vez.');
        } finally {
            $zip->close();
        }
    }

    /**
     * Encabezado (primera fila con datos) y validación de cada fila.
     *
     * @param  array<int, list<string>>  $rows  número de fila → celdas
     * @return array{lines: list<array{line: int, code: string, quantity: int, description: string, unit_cost: string|null}>, skipped: list<array{line: int, code: string, description: string, reason: string}>, errors: list<string>}
     */
    public static function parseRows(array $rows): array
    {
        $header = null;
        $lines = [];
        $skipped = [];
        $errors = [];
        $dataRows = 0;

        foreach ($rows as $number => $cells) {
            if (implode('', array_map('trim', $cells)) === '') {
                continue;
            }

            if ($header === null) {
                $header = array_map(fn (string $cell): string => self::headerKey($cell), $cells);

                foreach (['codigo', 'cantidad'] as $required) {
                    if (! in_array($required, $header, true)) {
                        return self::failure('Falta la columna «'.$required.'» en la primera fila del archivo (fila '.$number.').');
                    }
                }

                continue;
            }

            if (++$dataRows > self::MAX_ROWS) {
                return self::failure('El archivo tiene más de '.self::MAX_ROWS.' filas. Divídalo en varios ajustes.');
            }

            $row = [];

            foreach ($header as $position => $key) {
                if (! isset($row[$key])) {
                    $row[$key] = trim((string) ($cells[$position] ?? ''));
                }
            }

            $code = self::cleanCode($row['codigo']);
            $description = mb_substr($row['descripcion'] ?? '', 0, 255);
            $quantityText = trim($row['cantidad']);
            $costText = $row['costo_unitario'] ?? '';
            $unitCost = $costText !== '' ? str_replace(',', '.', $costText) : null;

            // Un costo en 0 (Excel lo pone en celdas vacías, y así sale en el respaldo de un producto sin
            // costo) es «sin costo en el archivo»: se usa el de Farmadoc, y si Farmadoc no tiene, se pide.
            if ($unitCost !== null && is_numeric($unitCost) && abs((float) $unitCost) < 0.000001) {
                $unitCost = null;
            }

            if ($code === '') {
                $errors[] = 'Fila '.$number.': no tiene código.';

                continue;
            }

            if (preg_match('/^\d+([.,]\d+)?E\+?\d+$/i', $code) === 1) {
                $errors[] = 'Fila '.$number.': el código «'.$code.'» viene en notación científica (Excel lo convirtió). Use el .xlsx original o formatee la columna como texto.';

                continue;
            }

            if (preg_match('/^\d+(\.0+)?$/', $quantityText) !== 1) {
                $errors[] = 'Fila '.$number.' ('.$code.'): la cantidad «'.$quantityText.'» no es un número entero.';

                continue;
            }

            $quantity = (int) $quantityText;

            if ($quantity === 0) {
                $skipped[] = ['line' => $number, 'code' => $code, 'description' => $description, 'reason' => 'Cantidad en cero'];

                continue;
            }

            if ($quantity > FarmadocInventoryAdjustmentSubmitter::MAX_QUANTITY) {
                $errors[] = 'Fila '.$number.' ('.$code.'): la cantidad '.$quantity.' pasa del máximo por línea ('.FarmadocInventoryAdjustmentSubmitter::MAX_QUANTITY.').';

                continue;
            }

            if ($unitCost !== null && (! is_numeric($unitCost) || (float) $unitCost <= 0 || (float) $unitCost > FarmadocInventoryAdjustmentSubmitter::MAX_UNIT_COST)) {
                $errors[] = 'Fila '.$number.' ('.$code.'): el costo unitario «'.$costText.'» no es un monto válido.';

                continue;
            }

            $lines[] = ['line' => $number, 'code' => $code, 'quantity' => $quantity, 'description' => $description, 'unit_cost' => $unitCost];
        }

        if ($header === null) {
            return self::failure('El archivo está vacío.');
        }

        if ($lines === [] && $skipped === [] && $errors === []) {
            $errors[] = 'El archivo solo tiene el encabezado: no hay filas con código y cantidad.';
        }

        return ['lines' => $lines, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * Cruza las líneas con el inventario de la sucursal.
     *
     * @param  list<array{line: int, code: string, quantity: int, description: string, unit_cost: string|null}>  $lines
     * @param  list<array<string, mixed>>  $branchRows
     * @return array{items: list<array{product_id: int, code: string, name: string, quantity: int, unit_cost: string|null, stock_before: float, stock_after: float, lines: list<int>}>, missing: list<array{line: int, code: string, description: string, quantity: int}>, ambiguous: list<string>, duplicates: list<string>, needs_cost: list<string>}
     */
    public static function plan(array $lines, array $branchRows, bool $mergeDuplicates): array
    {
        $byCode = [];

        foreach ($branchRows as $row) {
            $productId = FarmadocVisibleBranches::positiveInt($row['product_id'] ?? null);
            $key = self::matchKey((string) ($row['code'] ?? ''));

            if ($productId === null || $key === '') {
                continue;
            }

            $byCode[$key][$productId] = $row;
        }

        $items = [];
        $missing = [];
        $ambiguous = [];
        $duplicates = [];
        $tooMany = [];

        foreach ($lines as $line) {
            $matches = $byCode[self::matchKey($line['code'])] ?? [];

            if ($matches === []) {
                $missing[] = ['line' => $line['line'], 'code' => $line['code'], 'description' => $line['description'], 'quantity' => $line['quantity']];

                continue;
            }

            if (count($matches) > 1) {
                $ambiguous[] = 'Fila '.$line['line'].' ('.$line['code'].'): el código corresponde a '.count($matches).' productos de la sucursal ('.implode(' / ', array_map(fn (array $row): string => (string) $row['name'], $matches)).').';

                continue;
            }

            $row = reset($matches);
            $productId = (int) $row['product_id'];

            if (isset($items[$productId])) {
                if (! $mergeDuplicates) {
                    $duplicates[] = 'Filas '.implode(', ', $items[$productId]['lines']).' y '.$line['line'].': son el mismo producto «'.$row['name'].'» ('.$line['code'].').';
                }

                $items[$productId]['quantity'] += $line['quantity'];
                $items[$productId]['lines'][] = $line['line'];
                $items[$productId]['unit_cost'] ??= $line['unit_cost'];

                continue;
            }

            $items[$productId] = [
                'product_id' => $productId,
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'quantity' => $line['quantity'],
                'unit_cost' => $line['unit_cost'],
                'stock_before' => (float) ($row['quantity'] ?? 0),
                'stock_after' => 0.0,
                'lines' => [$line['line']],
            ];
        }

        $needsCost = [];

        foreach ($items as $productId => $item) {
            $items[$productId]['stock_after'] = $item['stock_before'] + $item['quantity'];

            if ($item['quantity'] > FarmadocInventoryAdjustmentSubmitter::MAX_QUANTITY) {
                $tooMany[] = $item['name'].': al sumar las filas repetidas pasa del máximo por línea ('.FarmadocInventoryAdjustmentSubmitter::MAX_QUANTITY.').';
            }

            if ($item['unit_cost'] === null && FarmadocInventoryAdjustmentSubmitter::needsCost($byCode[self::matchKey($item['code'])][$productId] ?? null)) {
                $needsCost[] = 'Fila '.implode(', ', $item['lines']).' ('.$item['code'].') «'.$item['name'].'»: no tiene costo en Farmadoc. Agregue la columna costo_unitario con su costo.';
            }
        }

        return [
            'items' => array_values($items),
            'missing' => $missing,
            'ambiguous' => $ambiguous,
            'duplicates' => [...$duplicates, ...$tooMany],
            'needs_cost' => $needsCost,
        ];
    }

    /**
     * Lo que impide aplicar. Vacío = se puede aplicar.
     *
     * @param  array{lines: list<array<string, mixed>>, skipped: list<array<string, mixed>>, errors: list<string>}  $parsed
     * @param  array{items: list<array<string, mixed>>, missing: list<array<string, mixed>>, ambiguous: list<string>, duplicates: list<string>, needs_cost: list<string>}  $plan
     * @return list<string>
     */
    public static function blockingIssues(array $parsed, array $plan, bool $skipMissing, string $skipMissingHint = 'marque «Aplicar solo los productos encontrados»'): array
    {
        $issues = [...$parsed['errors'], ...$plan['ambiguous'], ...$plan['duplicates'], ...$plan['needs_cost']];

        if ($plan['missing'] !== [] && ! $skipMissing) {
            $issues[] = count($plan['missing']).' '.(count($plan['missing']) === 1 ? 'código no está' : 'códigos no están').' en la sucursal. Corríjalos o '.$skipMissingHint.'.';
        }

        if ($plan['items'] === [] && $parsed['errors'] === []) {
            $issues[] = 'No hay ningún producto de la sucursal para sumar.';
        }

        if (count($plan['items']) > FarmadocInventoryAdjustmentSubmitter::MAX_LINES) {
            $issues[] = 'Un ajuste admite hasta '.FarmadocInventoryAdjustmentSubmitter::MAX_LINES.' productos y el archivo tiene '.count($plan['items']).'. Divídalo en varios archivos.';
        }

        return $issues;
    }

    /**
     * @param  list<array{product_id: int, quantity: int, unit_cost: string|null}>  $items
     * @return list<array{product_id: int, quantity: int, unit_cost: string|null}>
     */
    public static function submitterLines(array $items): array
    {
        return array_map(fn (array $item): array => ['product_id' => $item['product_id'], 'quantity' => $item['quantity'], 'unit_cost' => $item['unit_cost']], $items);
    }

    /**
     * Ajuste ya registrado con este mismo archivo (aplicado o en envío), para no sumar dos veces.
     */
    public static function previousAdjustment(string $fileHash): ?FarmadocInventoryAdjustment
    {
        return FarmadocInventoryAdjustment::query()
            ->where('notes', 'like', '%'.self::fingerprint($fileHash).'%')
            ->whereIn('status', [FarmadocInventoryAdjustment::STATUS_APPLIED, FarmadocInventoryAdjustment::STATUS_SENDING])
            ->latest('id')
            ->first();
    }

    public static function fingerprint(string $fileHash): string
    {
        return '[archivo '.substr($fileHash, 0, 16).']';
    }

    /**
     * Explicación que se guarda: la del analista más la huella del archivo.
     */
    public static function notesWithFingerprint(string $notes, string $fileHash): string
    {
        return mb_substr(trim($notes), 0, 900).' '.self::fingerprint($fileHash);
    }

    /**
     * @return list<string>
     */
    public static function increaseReasons(): array
    {
        return array_keys(FarmadocInventoryAdjustmentReason::options(FarmadocInventoryAdjustment::DIRECTION_INCREASE));
    }

    public static function cleanCode(string $code): string
    {
        $code = trim(str_replace(["\u{00A0}", ' ', "\t", "'"], '', $code));

        return preg_match('/^\d+\.0+$/', $code) === 1 ? (string) strstr($code, '.', true) : $code;
    }

    private static function matchKey(string $code): string
    {
        $code = mb_strtoupper(self::cleanCode($code));

        return preg_match('/^\d+$/', $code) === 1 ? (ltrim($code, '0') ?: '0') : $code;
    }

    private static function headerKey(string $cell): string
    {
        $cell = mb_strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $cell) ?? $cell));
        $cell = strtr($cell, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);

        return match (true) {
            in_array($cell, ['codigo', 'code', 'codigo de barras', 'cod', 'cod.'], true) => 'codigo',
            in_array($cell, ['cantidad', 'quantity', 'cant', 'cant.'], true) => 'cantidad',
            str_starts_with($cell, 'descripcion'), in_array($cell, ['producto', 'nombre'], true) => 'descripcion',
            in_array($cell, ['costo_unitario', 'costo unitario', 'costo'], true) => 'costo_unitario',
            default => $cell,
        };
    }

    private static function fileProblem(string $path): ?string
    {
        if (! is_file($path) || ! is_readable($path)) {
            return 'No se puede leer el archivo.';
        }

        if (filesize($path) > self::MAX_FILE_BYTES) {
            return 'El archivo pesa más de 2 MB: no parece un listado de códigos.';
        }

        return null;
    }

    /**
     * @return array{lines: list<never>, skipped: list<never>, errors: list<string>}
     */
    private static function failure(string $message): array
    {
        return ['lines' => [], 'skipped' => [], 'errors' => [$message]];
    }

    private static function zipEntry(ZipArchive $zip, string $name): ?string
    {
        $stat = $zip->statName($name);

        if ($stat === false || $stat['size'] > self::MAX_XML_BYTES) {
            return null;
        }

        $content = $zip->getFromName($name);

        return is_string($content) ? $content : null;
    }

    private static function firstSheetPath(ZipArchive $zip): ?string
    {
        $workbook = self::zipEntry($zip, 'xl/workbook.xml');
        $rels = self::zipEntry($zip, 'xl/_rels/workbook.xml.rels');

        if ($workbook === null || $rels === null) {
            return null;
        }

        $relationId = preg_match('/<(?:\w+:)?sheet\b[^>]*\br:id="([^"]+)"/', $workbook, $match) === 1 ? $match[1] : null;

        if ($relationId === null) {
            return null;
        }

        foreach (simplexml_load_string($rels, options: LIBXML_NONET)?->Relationship ?? [] as $relationship) {
            if ((string) $relationship['Id'] === $relationId) {
                $target = ltrim((string) $relationship['Target'], '/');

                return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function sharedStrings(ZipArchive $zip): array
    {
        if ($zip->statName('xl/sharedStrings.xml') === false) {
            return [];
        }

        $xml = self::zipEntry($zip, 'xl/sharedStrings.xml');

        if ($xml === null) {
            throw new FarmadocException('Los textos del Excel son demasiado grandes.');
        }

        $reader = new XMLReader;
        $reader->XML($xml, null, LIBXML_NONET);
        $strings = [];

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                $node = simplexml_load_string($reader->readOuterXml(), options: LIBXML_NONET);
                $text = '';

                // Solo el texto de las «t» directas y de las corridas «r»; no las anotaciones fonéticas (rPh).
                foreach ($node?->xpath('./*[local-name()="t"] | ./*[local-name()="r"]/*[local-name()="t"]') ?: [] as $part) {
                    $text .= (string) $part;
                }

                $strings[] = $text;
            }
        }

        $reader->close();

        return $strings;
    }

    /**
     * @param  list<string>  $strings
     * @return array<int, list<string>>
     */
    private static function sheetRows(string $xml, array $strings): array
    {
        $reader = new XMLReader;
        $reader->XML($xml, null, LIBXML_NONET);
        $rows = [];

        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'row') {
                continue;
            }

            $number = (int) $reader->getAttribute('r');
            $row = simplexml_load_string($reader->readOuterXml(), options: LIBXML_NONET);
            $cells = [];
            $next = 0;

            foreach ($row?->xpath('./*[local-name()="c"]') ?: [] as $cell) {
                $reference = (string) $cell['r'];
                $column = $reference !== '' && preg_match('/^([A-Z]+)/', $reference, $match) === 1 ? self::columnIndex($match[1]) : $next;
                $next = $column + 1;

                if ($column > 50) {
                    continue;
                }

                $cells[$column] = self::cellValue($cell, $strings);
            }

            if ($cells !== []) {
                $filled = array_fill(0, max(array_keys($cells)) + 1, '');
                $rows[$number > 0 ? $number : count($rows) + 1] = array_replace($filled, $cells);
            }

            if (count($rows) > self::MAX_ROWS + 50) {
                break;
            }
        }

        $reader->close();

        return $rows;
    }

    /**
     * @param  list<string>  $strings
     */
    private static function cellValue(\SimpleXMLElement $cell, array $strings): string
    {
        $type = (string) $cell['t'];

        if ($type === 'inlineStr') {
            $text = '';

            foreach ($cell->xpath('.//*[local-name()="t"]') ?: [] as $part) {
                $text .= (string) $part;
            }

            return $text;
        }

        $values = $cell->xpath('./*[local-name()="v"]') ?: [];
        $value = isset($values[0]) ? (string) $values[0] : '';

        return match ($type) {
            's' => $strings[(int) $value] ?? '',
            'b' => $value === '1' ? 'VERDADERO' : 'FALSO',
            'str', 'e' => $value,
            default => self::numberText($value),
        };
    }

    /**
     * Número tal como se ve en Excel: los códigos de barras (13 dígitos) son exactos como entero.
     */
    private static function numberText(string $value): string
    {
        if ($value === '' || ! is_numeric($value)) {
            return $value;
        }

        $number = (float) $value;

        if (floor($number) === $number && abs($number) < 1e15) {
            return sprintf('%.0f', $number);
        }

        return rtrim(rtrim(number_format($number, 6, '.', ''), '0'), '.');
    }

    private static function columnIndex(string $letters): int
    {
        $index = 0;

        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }
}
