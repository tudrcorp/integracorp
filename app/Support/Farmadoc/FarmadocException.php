<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use RuntimeException;

class FarmadocException extends RuntimeException
{
    /**
     * Estado actual que Farmadoc devolvió junto con el error (p. ej. en un 409), para refrescar la vista.
     *
     * @var array<string, mixed>|null
     */
    public ?array $remoteData = null;
}
