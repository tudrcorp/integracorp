<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocInventoryAdjustments\Pages;

use App\Filament\Operations\Resources\FarmadocInventoryAdjustments\FarmadocInventoryAdjustmentResource;
use App\Models\FarmadocInventoryAdjustment;
use App\Models\User;
use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Services\Farmadoc\FarmadocInventoryAdjustmentsClient;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Farmadoc\FarmadocBranchTransferSubmitter;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentProducts;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentReason;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentSubmitter;
use App\Support\Farmadoc\FarmadocMeneGrandeInventory;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use App\Support\Filament\TabLoadingIndicator;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;

/**
 * Ajustes de Inventario: lista de ajustes y «Nuevo ajuste» (sucursal, aumentar o disminuir, motivo,
 * productos con cantidad y, si Farmadoc no tiene costo del producto, su costo unitario; explicación
 * obligatoria). Farmadoc lo aplica al instante.
 */
class ListFarmadocInventoryAdjustments extends ListRecords
{
    protected static string $resource = FarmadocInventoryAdjustmentResource::class;

    protected static ?string $title = 'Ajustes de Inventario';

    /** @var array<int, array{rows: list<array<string, mixed>>, index: array<int, array<string, mixed>>, error: string|null}> inventario por sucursal (por petición) */
    private array $branchInventories = [];

    /** @var list<array<string, mixed>>|null */
    private ?array $adjustmentBranches = null;

    public function getSubheading(): ?string
    {
        return 'Aumente o disminuya la existencia de una sucursal TDG con su motivo. Farmadoc lo aplica al instante y queda en su kardex.';
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = FarmadocInventoryAdjustment::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $tab = fn (string $label, string $status, string $color): Tab => Tab::make($label)
            ->extraAttributes(TabLoadingIndicator::attributes())
            ->badge((int) ($counts[$status] ?? 0) ?: null)
            ->badgeColor($color)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', $status));

        return [
            'all' => Tab::make('Todos')->extraAttributes(TabLoadingIndicator::attributes())->badge((int) $counts->sum() ?: null),
            'applied' => $tab('Aplicados', FarmadocInventoryAdjustment::STATUS_APPLIED, 'success'),
            'sending' => $tab('Sin confirmar', FarmadocInventoryAdjustment::STATUS_SENDING, 'warning'),
            'rejected' => $tab('Rechazados', FarmadocInventoryAdjustment::STATUS_REJECTED, 'danger'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [$this->newAdjustmentAction()];
    }

    private function newAdjustmentAction(): Action
    {
        return Action::make('newAdjustment')
            ->label('Nuevo ajuste')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('primary')
            ->disabled(fn (): bool => $this->branchOptions() === [])
            ->tooltip(fn (): ?string => $this->branchOptions() === [] ? $this->branchesProblem() : null)
            ->modalHeading('Nuevo ajuste de inventario')
            ->modalDescription('Farmadoc lo aplica al instante y queda en su kardex. Para deshacerlo, haga un ajuste contrario.')
            ->modalIcon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitActionLabel('Aplicar ajuste')
            ->fillForm(fn (): array => [
                'branch_id' => count($options = $this->branchOptions()) === 1 ? array_key_first($options) : null,
                'items' => [['product_id' => null, 'quantity' => null, 'unit_cost' => null]],
            ])
            ->schema([
                Grid::make(['default' => 1, 'md' => 2])
                    ->schema([
                        Select::make('branch_id')
                            ->label('Sucursal')
                            ->options(fn (): array => $this->branchOptions())
                            ->native(false)
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('items', [['product_id' => null, 'quantity' => null, 'unit_cost' => null]]))
                            ->validationMessages(['required' => 'Elija la sucursal.'])
                            ->helperText('Solo sucursales TDG que Farmadoc habilitó para ajustes.'),
                        ToggleButtons::make('direction')
                            ->label('¿Qué quiere hacer?')
                            ->options(FarmadocInventoryAdjustment::directionOptions())
                            ->icons([
                                FarmadocInventoryAdjustment::DIRECTION_INCREASE => Heroicon::OutlinedArrowTrendingUp,
                                FarmadocInventoryAdjustment::DIRECTION_DECREASE => Heroicon::OutlinedArrowTrendingDown,
                            ])
                            ->colors([
                                FarmadocInventoryAdjustment::DIRECTION_INCREASE => 'success',
                                FarmadocInventoryAdjustment::DIRECTION_DECREASE => 'danger',
                            ])
                            ->inline()
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('reason', null))
                            ->validationMessages(['required' => 'Elija si aumenta o disminuye la existencia.']),
                    ]),
                Html::make(fn (Get $get): HtmlString => $this->inventoryProblemHtml($get('branch_id'))),
                Select::make('reason')
                    ->label('Motivo')
                    ->options(fn (Get $get): array => FarmadocInventoryAdjustmentReason::options($get('direction')))
                    ->native(false)
                    ->required()
                    ->disabled(fn (Get $get): bool => blank($get('direction')))
                    ->placeholder(fn (Get $get): string => blank($get('direction')) ? 'Primero elija aumentar o disminuir' : 'Elija el motivo')
                    ->live()
                    ->validationMessages(['required' => 'Elija el motivo del ajuste.']),
                Repeater::make('items')
                    ->label('Productos')
                    ->table([
                        TableColumn::make('Producto'),
                        TableColumn::make('Existencia')->alignment(Alignment::End)->width('110px'),
                        TableColumn::make('Cantidad')->width('170px'),
                        TableColumn::make('Costo unitario (US$)')->width('170px'),
                    ])
                    ->schema([
                        Select::make('product_id')
                            ->hiddenLabel()
                            ->placeholder('Buscar producto, código o principio activo')
                            ->searchable()
                            // Filament espera 1 s tras cada tecla por defecto; la búsqueda es en memoria (~20 ms).
                            ->searchDebounce(250)
                            ->searchingMessage('Buscando…')
                            ->noSearchResultsMessage('Ningún producto de esa sucursal coincide.')
                            ->getSearchResultsUsing(fn (Get $get, string $search): array => FarmadocInventoryAdjustmentProducts::search($this->inventory($get('../../branch_id'))['index'], $search))
                            ->getOptionLabelUsing(fn (Get $get, mixed $value): ?string => ($row = $this->row($get('../../branch_id'), $value)) !== null ? FarmadocInventoryAdjustmentProducts::label($row) : null)
                            ->options(fn (Get $get): array => FarmadocInventoryAdjustmentProducts::search($this->inventory($get('../../branch_id'))['index'], ''))
                            ->live()
                            ->distinct()
                            ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                            ->required()
                            ->validationMessages(['required' => 'Elija el producto.', 'distinct' => 'Este producto ya está en otra línea.']),
                        Html::make(fn (Get $get): HtmlString => new HtmlString('<div style="text-align: right; font-weight: 600; font-variant-numeric: tabular-nums">'
                            .(($row = $this->row($get('../../branch_id'), $get('product_id'))) !== null ? e(FarmadocMeneGrandeInventory::quantity((float) ($row['quantity'] ?? 0))) : '—').'</div>')),
                        TextInput::make('quantity')
                            ->hiddenLabel()
                            ->integer()
                            ->required()
                            ->minValue(1)
                            ->maxValue(fn (Get $get): int => $this->maxQuantity($get('../../direction'), $this->row($get('../../branch_id'), $get('product_id'))))
                            ->prefix(fn (Get $get): ?string => match ($get('../../direction')) {
                                FarmadocInventoryAdjustment::DIRECTION_INCREASE => '+',
                                FarmadocInventoryAdjustment::DIRECTION_DECREASE => '−',
                                default => null,
                            })
                            ->placeholder('0')
                            // Filament entrega los numéricos como float (1.0); Farmadoc exige enteros.
                            ->dehydrateStateUsing(fn (mixed $state): mixed => is_numeric($state) && (float) $state === floor((float) $state) ? (int) $state : $state)
                            ->live(onBlur: true)
                            ->validationMessages([
                                'required' => 'Escriba la cantidad.',
                                'min' => 'Mínimo 1.',
                                'max' => 'Solo hay :max en existencia.',
                                'integer' => 'Solo números enteros.',
                            ])
                            ->helperText(fn (Get $get): ?string => $this->resultHint($get('../../direction'), $this->row($get('../../branch_id'), $get('product_id')), $get('quantity'))),
                        TextInput::make('unit_cost')
                            ->hiddenLabel()
                            ->numeric()
                            ->minValue(0.01)
                            ->maxValue(FarmadocInventoryAdjustmentSubmitter::MAX_UNIT_COST)
                            ->required(fn (Get $get): bool => FarmadocInventoryAdjustmentSubmitter::needsCost($this->row($get('../../branch_id'), $get('product_id'))))
                            ->disabled(fn (Get $get): bool => ! FarmadocInventoryAdjustmentSubmitter::needsCost($this->row($get('../../branch_id'), $get('product_id'))))
                            ->placeholder(fn (Get $get): string => $this->row($get('../../branch_id'), $get('product_id')) === null
                                ? '—'
                                : (FarmadocInventoryAdjustmentSubmitter::needsCost($this->row($get('../../branch_id'), $get('product_id'))) ? 'Obligatorio' : 'Ya tiene costo'))
                            ->helperText(fn (Get $get): ?string => FarmadocInventoryAdjustmentSubmitter::needsCost($this->row($get('../../branch_id'), $get('product_id')))
                                ? 'Farmadoc no tiene costo de este producto.'
                                : null)
                            ->validationMessages(['required' => 'Indique el costo unitario.', 'min' => 'Debe ser mayor a cero.']),
                    ])
                    ->visible(fn (Get $get): bool => filled($get('branch_id')) && $this->inventory($get('branch_id'))['index'] !== [])
                    ->defaultItems(1)
                    ->minItems(1)
                    ->maxItems(FarmadocInventoryAdjustmentSubmitter::MAX_LINES)
                    ->addActionLabel('Agregar producto')
                    ->reorderable(false)
                    ->deleteAction(fn (Action $action): Action => $action->tooltip('Quitar del ajuste'))
                    ->validationMessages(['min' => 'Agregue al menos un producto.'])
                    ->live(),
                Textarea::make('notes')
                    ->label('Explicación del ajuste')
                    ->placeholder('Ej.: conteo físico del 13/12: se encontraron 4 unidades más de las registradas.')
                    ->required()
                    ->minLength(5)
                    ->maxLength(1000)
                    ->rows(2)
                    ->validationMessages(['required' => 'Explique el ajuste.', 'min' => 'Explique el ajuste un poco más (mínimo 5 caracteres).']),
                Html::make(fn (Get $get): HtmlString => $this->summaryHtml($get('branch_id'), $get('direction'), $get('reason'), $get('items'))),
            ])
            ->action(function (array $data, Action $action): void {
                $this->submit($data, $action);
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function submit(array $data, Action $action): void
    {
        abort_unless(FarmadocInventoryAdjustmentResource::canAccess(), 403);

        $user = Auth::user();

        if (! $user instanceof User) {
            abort(403);
        }

        $branch = FarmadocVisibleBranches::find($this->branches(fresh: true), $data['branch_id'] ?? null, FarmadocVisibleBranches::PURPOSE_ADJUSTMENTS);

        if ($branch === null) {
            Notification::make()->title('Elija otra sucursal')->body('Farmadoc no tiene esa sucursal habilitada para ajustes.')->warning()->send();
            $action->halt();

            return;
        }

        // Al aplicar sí se usa la existencia de ahora (una consulta a Farmadoc si la copia venció).
        $inventory = $this->inventory($branch['id'], fresh: true);

        if ($inventory['index'] === []) {
            Notification::make()->title('No se pudo cargar el inventario')->body($inventory['error'] ?? 'Intente de nuevo en unos segundos.')->danger()->send();
            $action->halt();

            return;
        }

        $limiterKey = 'farmadoc-inventory-adjustment-create:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($limiterKey, 10)) {
            Notification::make()->title('Espere un momento')->body('Hizo varios ajustes seguidos. Intente de nuevo en '.RateLimiter::availableIn($limiterKey).' s.')->warning()->send();
            $action->halt();

            return;
        }

        try {
            $adjustment = FarmadocInventoryAdjustmentSubmitter::create(
                array_values(is_array($data['items'] ?? null) ? $data['items'] : []),
                $inventory['rows'],
                $branch,
                (string) ($data['reason'] ?? ''),
                is_string($data['notes'] ?? null) ? $data['notes'] : null,
                $user,
            );
        } catch (FarmadocException $exception) {
            Notification::make()->title('Revise el ajuste')->body($exception->getMessage())->danger()->send();
            $action->halt();

            return;
        }

        RateLimiter::hit($limiterKey, 60);

        $error = FarmadocInventoryAdjustmentSubmitter::send($adjustment, app(FarmadocInventoryAdjustmentsClient::class));
        $adjustment->refresh();

        if ($adjustment->status === FarmadocInventoryAdjustment::STATUS_REJECTED) {
            Notification::make()
                ->title('Farmadoc no aplicó el ajuste')
                ->body($error.' La existencia no cambió. Corrija y vuelva a aplicarlo.')
                ->danger()
                ->persistent()
                ->send();

            // La modal queda abierta con lo que escribió, para corregir y volver a aplicar.
            $action->halt();

            return;
        }

        $error === null
            ? Notification::make()
                ->title('Ajuste '.$adjustment->adjustment_number.' aplicado')
                ->body('Farmadoc actualizó la existencia de '.$adjustment->items_count.' '.($adjustment->items_count === 1 ? 'producto' : 'productos').' en '.$adjustment->branch_name.'.')
                ->success()
                ->send()
            : Notification::make()
                ->title('Ajuste guardado, falta confirmar en Farmadoc')
                ->body($error.' Ábralo y pulse «Reintentar envío»: no se aplica dos veces.')
                ->warning()
                ->persistent()
                ->send();

        $this->redirect(FarmadocInventoryAdjustmentResource::getUrl('view', ['record' => $adjustment]), navigate: true);
    }

    /**
     * Mientras se llena el formulario, la lista vigente o la última conocida (se renueva después de
     * responder): ninguna interacción espera a Farmadoc. Al aplicar, la vigente.
     *
     * @return list<array<string, mixed>>
     */
    private function branches(bool $fresh = false): array
    {
        if ($fresh) {
            return app(FarmadocBranchesClient::class)->list()['branches'];
        }

        return $this->adjustmentBranches ??= app(FarmadocBranchesClient::class)->listForDisplay()['branches'];
    }

    /**
     * @return array<int, string>
     */
    private function branchOptions(): array
    {
        return FarmadocVisibleBranches::options($this->branches(), FarmadocVisibleBranches::PURPOSE_ADJUSTMENTS);
    }

    private function branchesProblem(): string
    {
        $error = app(FarmadocBranchesClient::class)->list()['error'];

        return $error !== null
            ? 'No se pudo consultar las sucursales en Farmadoc: '.$error
            : 'Farmadoc no tiene sucursales habilitadas para ajustes. Pida al administrador de Farmadoc que marque «Ajustes de inventario» en la clave del API de IntegraCorp.';
    }

    /**
     * Inventario de la sucursal. Para el formulario sale de la copia guardada al instante (si venció
     * hace poco se usa la última mientras un job la renueva); con $fresh (al aplicar) se exige la vigente.
     *
     * @return array{rows: list<array<string, mixed>>, index: array<int, array<string, mixed>>, error: string|null}
     */
    private function inventory(mixed $branchId, bool $fresh = false): array
    {
        $branch = FarmadocVisibleBranches::find($this->branches(), $branchId, FarmadocVisibleBranches::PURPOSE_ADJUSTMENTS);

        if ($branch === null) {
            return ['rows' => [], 'index' => [], 'error' => null];
        }

        if ($fresh) {
            unset($this->branchInventories[$branch['id']]);
        }

        if (! isset($this->branchInventories[$branch['id']])) {
            $client = app(FarmadocMeneGrandeInventoryClient::class);
            $snapshot = $fresh ? $client->snapshot($branch['id']) : $client->snapshotForDisplay($branch['id']);
            $rows = is_array($snapshot['rows'] ?? null) ? $snapshot['rows'] : [];

            $this->branchInventories[$branch['id']] = [
                'rows' => $rows,
                'index' => FarmadocInventoryAdjustmentProducts::index($rows),
                'error' => is_string($snapshot['error'] ?? null) ? $snapshot['error'] : null,
            ];
        }

        return $this->branchInventories[$branch['id']];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function row(mixed $branchId, mixed $productId): ?array
    {
        $productId = FarmadocVisibleBranches::positiveInt(is_int($productId) || is_string($productId) ? $productId : null);

        return $productId !== null ? ($this->inventory($branchId)['index'][$productId] ?? null) : null;
    }

    /**
     * @param  array<string, mixed>|null  $row
     */
    private function maxQuantity(mixed $direction, ?array $row): int
    {
        if ($direction !== FarmadocInventoryAdjustment::DIRECTION_DECREASE || $row === null || ($row['allow_negative_stock'] ?? false) === true) {
            return FarmadocInventoryAdjustmentSubmitter::MAX_QUANTITY;
        }

        return max(0, (int) floor((float) ($row['quantity'] ?? 0) + 0.0001));
    }

    /**
     * «Quedará en N» bajo la cantidad.
     *
     * @param  array<string, mixed>|null  $row
     */
    private function resultHint(mixed $direction, ?array $row, mixed $quantity): ?string
    {
        $quantity = FarmadocBranchTransferSubmitter::quantity(is_numeric($quantity) ? (int) $quantity : $quantity);

        if ($row === null || $quantity === null || ! in_array($direction, [FarmadocInventoryAdjustment::DIRECTION_INCREASE, FarmadocInventoryAdjustment::DIRECTION_DECREASE], true)) {
            return null;
        }

        $after = (float) ($row['quantity'] ?? 0) + ($direction === FarmadocInventoryAdjustment::DIRECTION_INCREASE ? $quantity : -$quantity);

        if ($after < 0 && ($row['allow_negative_stock'] ?? false) !== true) {
            return null;
        }

        return 'Quedará en '.FarmadocMeneGrandeInventory::quantity($after);
    }

    private function inventoryProblemHtml(mixed $branchId): HtmlString
    {
        if (blank($branchId)) {
            return new HtmlString('');
        }

        $inventory = $this->inventory($branchId);

        if ($inventory['index'] !== []) {
            return new HtmlString('');
        }

        return new HtmlString('<div role="alert" style="padding: 10px 14px; border-radius: 12px; color: var(--danger-700); background: color-mix(in oklab, var(--danger-500) 10%, transparent)">'
            .e($inventory['error'] !== null ? 'No se pudo cargar el inventario de esa sucursal: '.$inventory['error'] : 'Esa sucursal no tiene productos en su inventario de Farmadoc.')
            .'</div>');
    }

    /**
     * Resumen en vivo: qué va a cambiar.
     */
    private function summaryHtml(mixed $branchId, mixed $direction, mixed $reason, mixed $items): HtmlString
    {
        $items = is_array($items) ? $items : [];
        $products = 0;
        $units = 0;

        foreach ($items as $item) {
            if (! is_array($item) || blank($item['product_id'] ?? null)) {
                continue;
            }

            $products++;
            $quantity = $item['quantity'] ?? null;
            $units += is_numeric($quantity) && (int) $quantity >= 1 ? (int) $quantity : 0;
        }

        $branch = $this->branchOptions()[(int) $branchId] ?? null;
        $increase = $direction === FarmadocInventoryAdjustment::DIRECTION_INCREASE;
        $verb = match ($direction) {
            FarmadocInventoryAdjustment::DIRECTION_INCREASE => 'Aumenta',
            FarmadocInventoryAdjustment::DIRECTION_DECREASE => 'Disminuye',
            default => 'Ajusta',
        };
        $tone = match ($direction) {
            FarmadocInventoryAdjustment::DIRECTION_INCREASE => 'success',
            FarmadocInventoryAdjustment::DIRECTION_DECREASE => 'danger',
            default => 'gray',
        };

        return new HtmlString(
            '<div role="status" style="display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px 16px; padding: 12px 14px; border-radius: 14px; border: 1px solid color-mix(in oklab, var(--'.$tone.'-500) 35%, transparent); background: color-mix(in oklab, var(--'.$tone.'-500) 6%, transparent); font-variant-numeric: tabular-nums">'
            .'<span style="font-size: 15px"><strong>'.$verb.'</strong> '.$products.' '.($products === 1 ? 'producto' : 'productos').'</span>'
            .'<span style="font-size: 15px"><strong>'.($direction === null ? '' : ($increase ? '+' : '−')).number_format($units, 0, ',', '.').'</strong> '.($units === 1 ? 'unidad' : 'unidades').'</span>'
            .'<span style="font-size: 13px; opacity: .8">en '.e($branch ?? 'la sucursal que elija').'</span>'
            .(filled($reason) ? '<span style="font-size: 13px; opacity: .8">· Motivo: '.e(FarmadocInventoryAdjustmentReason::label(is_string($reason) ? $reason : null)).'</span>' : '')
            .'</div>'
        );
    }
}
