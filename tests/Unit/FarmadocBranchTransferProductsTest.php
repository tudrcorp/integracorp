<?php

declare(strict_types=1);

use App\Support\Farmadoc\FarmadocBranchTransferProducts;
use App\Support\Farmadoc\FarmadocBranchTransferSubmitter;

$rows = [
    ['product_id' => 10, 'name' => 'ACETAMINOFEN 500MG', 'code' => '7591', 'available_quantity' => 17.0, 'allow_negative_stock' => false],
    ['product_id' => 11, 'name' => 'IBUPROFENO 400MG', 'code' => '7592', 'available_quantity' => 0.0, 'allow_negative_stock' => false],
    ['product_id' => 12, 'name' => 'GASA ESTERIL', 'code' => null, 'available_quantity' => 0.0, 'allow_negative_stock' => true],
    ['product_id' => 13, 'name' => 'ALCOHOL', 'code' => '7594', 'available_quantity' => 0.5, 'allow_negative_stock' => false],
];

it('solo ofrece productos con al menos una unidad disponible o que permiten negativo', function () use ($rows): void {
    expect(array_keys(FarmadocBranchTransferProducts::transferable($rows)))->toBe([10, 12]);
});

it('busca por nombre o código sin distinguir mayúsculas', function () use ($rows): void {
    expect(FarmadocBranchTransferProducts::search($rows, 'acet'))->toHaveKey(10)
        ->and(FarmadocBranchTransferProducts::search($rows, '7591'))->toHaveKey(10)
        ->and(FarmadocBranchTransferProducts::search($rows, 'ibupro'))->toBe([]);
});

it('limita la cantidad al disponible entero', function () use ($rows): void {
    expect(FarmadocBranchTransferProducts::maxQuantity($rows[0]))->toBe(17)
        ->and(FarmadocBranchTransferProducts::maxQuantity($rows[3]))->toBe(0)
        ->and(FarmadocBranchTransferProducts::maxQuantity($rows[2]))->toBe(FarmadocBranchTransferSubmitter::MAX_QUANTITY)
        ->and(FarmadocBranchTransferProducts::maxQuantity(null))->toBeNull();
});

it('acepta solo cantidades enteras entre 1 y el máximo', function (mixed $value, ?int $expected): void {
    expect(FarmadocBranchTransferSubmitter::quantity($value))->toBe($expected);
})->with([
    'entero' => [5, 5],
    'texto' => [' 12 ', 12],
    'cero' => [0, null],
    'negativo' => [-1, null],
    'decimal' => ['1.5', null],
    'sobre el máximo' => [100001, null],
    'nulo' => [null, null],
]);
