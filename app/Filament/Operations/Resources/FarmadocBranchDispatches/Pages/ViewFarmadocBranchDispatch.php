<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocBranchDispatches\Pages;

use App\Filament\Operations\Resources\FarmadocBranchDispatches\Actions\FarmadocBranchDispatchActions;
use App\Filament\Operations\Resources\FarmadocBranchDispatches\FarmadocBranchDispatchResource;
use App\Models\FarmadocBranchDispatch;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Detalle de un descuento: lo enviado por medicamento, lo que descontó Farmadoc y lo que faltó.
 */
class ViewFarmadocBranchDispatch extends ViewRecord
{
    protected static string $resource = FarmadocBranchDispatchResource::class;

    public function getTitle(): string|Htmlable
    {
        return 'Descuento '.$this->dispatchRecord()->reference;
    }

    public function getSubheading(): string|Htmlable|null
    {
        $dispatch = $this->dispatchRecord();

        return ($dispatch->farmadoc_branch_name ?: 'Sucursal '.$dispatch->farmadoc_branch_id).' · '.FarmadocBranchDispatch::statusLabel($dispatch->status);
    }

    protected function getHeaderActions(): array
    {
        return [
            FarmadocBranchDispatchActions::retry()
                ->record($this->dispatchRecord())
                ->after(fn () => $this->record = $this->dispatchRecord()->fresh() ?? $this->dispatchRecord()),
        ];
    }

    private function dispatchRecord(): FarmadocBranchDispatch
    {
        /** @var FarmadocBranchDispatch */
        return $this->getRecord();
    }
}
