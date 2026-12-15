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
use App\Support\Farmadoc\FarmadocInventoryAdjustmentImport;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentProducts;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentReason;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentSubmitter;
use App\Support\Farmadoc\FarmadocMeneGrandeInventory;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use App\Support\Filament\TabLoadingIndicator;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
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
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Ajustes de Inventario: lista de ajustes y «Nuevo ajuste» (sucursal, aumentar o disminuir, motivo,
 * productos con cantidad y, si Farmadoc no tiene costo del producto, su costo unitario; explicación
 * obligatoria). Farmadoc lo aplica al instante. «Cargar desde archivo» arma un ajuste de aumento con
 * un .xlsx o CSV de códigos y cantidades: el analista revisa la vista previa antes de aplicarlo.
 */
class ListFarmadocInventoryAdjustments extends ListRecords
{
    protected static string $resource = FarmadocInventoryAdjustmentResource::class;

    protected static ?string $title = 'Ajustes de Inventario';

    /** @var array<int, array{rows: list<array<string, mixed>>, index: array<int, array<string, mixed>>, error: string|null}> inventario por sucursal (por petición) */
    private array $branchInventories = [];

    /** @var list<array<string, mixed>>|null */
    private ?array $adjustmentBranches = null;

    /** @var array<string, array{parsed: array<string, mixed>, hash: string, name: string}> archivo leído (por petición) */
    private array $importFiles = [];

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
        return [$this->importAdjustmentAction(), $this->newAdjustmentAction()];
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
     * «Cargar desde archivo»: .xlsx o CSV con código y cantidad → vista previa contra el inventario de
     * la sucursal → un solo ajuste de aumento. Nada se envía hasta pulsar «Aplicar ajuste».
     */
    private function importAdjustmentAction(): Action
    {
        return Action::make('importAdjustment')
            ->label('Cargar desde archivo')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('gray')
            ->disabled(fn (): bool => $this->branchOptions() === [])
            ->tooltip(fn (): ?string => $this->branchOptions() === [] ? $this->branchesProblem() : null)
            ->modalHeading('Sumar existencia desde un archivo')
            ->modalDescription('Suba un Excel (.xlsx) o CSV con las columnas «codigo» y «cantidad». Revise la vista previa: no se envía nada a Farmadoc hasta pulsar «Aplicar ajuste».')
            ->modalIcon(Heroicon::OutlinedArrowUpTray)
            ->modalWidth(Width::SixExtraLarge)
            ->modalSubmitActionLabel('Aplicar ajuste')
            ->fillForm(fn (): array => [
                'branch_id' => count($options = $this->branchOptions()) === 1 ? array_key_first($options) : null,
                'reason' => 'cargo_inventario_plus',
                'merge_duplicates' => false,
                'skip_missing' => false,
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
                            ->validationMessages(['required' => 'Elija la sucursal.'])
                            ->helperText('Solo sucursales TDG que Farmadoc habilitó para ajustes.'),
                        Select::make('reason')
                            ->label('Motivo')
                            ->options(FarmadocInventoryAdjustmentReason::options(FarmadocInventoryAdjustment::DIRECTION_INCREASE))
                            ->native(false)
                            ->required()
                            ->validationMessages(['required' => 'Elija el motivo del ajuste.'])
                            ->helperText('El archivo solo suma existencia (ajuste de aumento).'),
                    ]),
                FileUpload::make('file')
                    ->label('Archivo')
                    ->helperText(new HtmlString('Excel .xlsx (primera hoja) o CSV, hasta 2 MB y '.FarmadocInventoryAdjustmentImport::MAX_ROWS.' filas. Se leen todas las filas, también las ocultas por un filtro. '
                        .'<a href="data:text/csv;charset=utf-8,'.rawurlencode("\u{FEFF}".FarmadocInventoryAdjustmentImport::TEMPLATE).'" download="plantilla_ajuste_inventario_tdg.csv" style="font-weight: 600; text-decoration: underline">Descargar plantilla</a>'))
                    ->maxSize((int) (FarmadocInventoryAdjustmentImport::MAX_FILE_BYTES / 1024))
                    ->storeFiles(false)
                    ->previewable(false)
                    ->required()
                    ->live()
                    ->validationMessages(['required' => 'Suba el archivo.']),
                Grid::make(['default' => 1, 'md' => 2])
                    ->schema([
                        Checkbox::make('merge_duplicates')
                            ->label('Sumar las filas repetidas del mismo producto')
                            ->helperText('Si no lo marca y hay repetidos, no se aplica.')
                            ->live(),
                        Checkbox::make('skip_missing')
                            ->label('Aplicar solo los productos encontrados')
                            ->helperText('Los códigos que no están en la sucursal se dejan fuera.')
                            ->live(),
                    ]),
                Html::make(fn (Get $get): HtmlString => $this->importPreviewHtml($get('branch_id'), $get('file'), (bool) $get('merge_duplicates'), (bool) $get('skip_missing'))),
                Textarea::make('notes')
                    ->label('Explicación del ajuste')
                    ->placeholder('Ej.: carga de medicamentos no cubiertos recibidos el 14/12.')
                    ->required()
                    ->minLength(5)
                    ->maxLength(900)
                    ->rows(2)
                    ->validationMessages(['required' => 'Explique el ajuste.', 'min' => 'Explique el ajuste un poco más (mínimo 5 caracteres).']),
            ])
            ->action(function (array $data, Action $action): void {
                $this->submitImport($data, $action);
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function submitImport(array $data, Action $action): void
    {
        abort_unless(FarmadocInventoryAdjustmentResource::canAccess(), 403);

        $user = Auth::user();

        if (! $user instanceof User) {
            abort(403);
        }

        $reason = (string) ($data['reason'] ?? '');
        $file = $this->importFile($data['file'] ?? null);
        $halt = function (string $title, string $body) use ($action): void {
            Notification::make()->title($title)->body($body)->danger()->persistent()->send();
            $action->halt();
        };

        if (! in_array($reason, FarmadocInventoryAdjustmentImport::increaseReasons(), true)) {
            $halt('Elija el motivo', 'El archivo solo puede sumar existencia: elija un motivo de aumento.');

            return;
        }

        if ($file === null) {
            $halt('Suba el archivo', 'No se recibió el archivo. Vuelva a subirlo.');

            return;
        }

        $branch = FarmadocVisibleBranches::find($this->branches(fresh: true), $data['branch_id'] ?? null, FarmadocVisibleBranches::PURPOSE_ADJUSTMENTS);

        if ($branch === null) {
            $halt('Elija otra sucursal', 'Farmadoc no tiene esa sucursal habilitada para ajustes.');

            return;
        }

        $merge = (bool) ($data['merge_duplicates'] ?? false);
        $skipMissing = (bool) ($data['skip_missing'] ?? false);

        // Lo que el analista vio (copia mostrada) contra el inventario vigente: si cambió, revisa de nuevo.
        $shown = FarmadocInventoryAdjustmentImport::plan($file['parsed']['lines'], $this->inventory($branch['id'])['rows'], $merge);
        $inventory = $this->inventory($branch['id'], fresh: true);

        if ($inventory['index'] === []) {
            $halt('No se pudo cargar el inventario', ($inventory['error'] ?? 'Intente de nuevo en unos segundos.').' No se envió nada.');

            return;
        }

        $plan = FarmadocInventoryAdjustmentImport::plan($file['parsed']['lines'], $inventory['rows'], $merge);
        $issues = FarmadocInventoryAdjustmentImport::blockingIssues($file['parsed'], $plan, $skipMissing);

        if ($issues !== []) {
            $halt('Todavía no se puede aplicar', implode(' ', array_slice($issues, 0, 3)).(count($issues) > 3 ? ' (y '.(count($issues) - 3).' más en la vista previa).' : ''));

            return;
        }

        if ($this->planSignature($shown) !== $this->planSignature($plan)) {
            $halt('El inventario cambió mientras revisaba', 'La vista previa ya muestra el inventario actualizado. Revísela y pulse «Aplicar ajuste» otra vez. No se envió nada.');

            return;
        }

        if (($previous = FarmadocInventoryAdjustmentImport::previousAdjustment($file['hash'])) !== null) {
            $halt('Este archivo ya se aplicó', 'Se usó en el ajuste '.$previous->adjustment_number.' ('.FarmadocInventoryAdjustment::statusLabel($previous->status).'). No se suma dos veces.');

            return;
        }

        $limiterKey = 'farmadoc-inventory-adjustment-create:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($limiterKey, 10)) {
            $halt('Espere un momento', 'Hizo varios ajustes seguidos. Intente de nuevo en '.RateLimiter::availableIn($limiterKey).' s.');

            return;
        }

        try {
            $adjustment = FarmadocInventoryAdjustmentSubmitter::create(
                FarmadocInventoryAdjustmentImport::submitterLines($plan['items']),
                $inventory['rows'],
                $branch,
                $reason,
                FarmadocInventoryAdjustmentImport::notesWithFingerprint((string) ($data['notes'] ?? ''), $file['hash']),
                $user,
            );
        } catch (FarmadocException $exception) {
            $halt('Revise el ajuste', $exception->getMessage());

            return;
        }

        RateLimiter::hit($limiterKey, 60);

        $error = FarmadocInventoryAdjustmentSubmitter::send($adjustment, app(FarmadocInventoryAdjustmentsClient::class));
        $adjustment->refresh();

        if ($adjustment->status === FarmadocInventoryAdjustment::STATUS_REJECTED) {
            $halt('Farmadoc no aplicó el ajuste', $error.' La existencia no cambió. Corrija el archivo y vuelva a cargarlo.');

            return;
        }

        $error === null
            ? Notification::make()
                ->title('Ajuste '.$adjustment->adjustment_number.' aplicado')
                ->body('Farmadoc sumó '.number_format((int) $adjustment->units_count, 0, ',', '.').' unidades en '.$adjustment->items_count.' '.($adjustment->items_count === 1 ? 'producto' : 'productos').' de '.$adjustment->branch_name.'.')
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
     * Archivo subido, leído una vez por petición.
     *
     * @return array{parsed: array{lines: list<array{line: int, code: string, quantity: int, description: string, unit_cost: string|null}>, skipped: list<array{line: int, code: string, description: string, reason: string}>, errors: list<string>}, hash: string, name: string}|null
     */
    private function importFile(mixed $state): ?array
    {
        if (is_array($state)) {
            $state = reset($state);
        }

        if (is_string($state) && TemporaryUploadedFile::canUnserialize($state)) {
            $state = TemporaryUploadedFile::unserializeFromLivewireRequest($state);
        }

        if (! $state instanceof TemporaryUploadedFile) {
            return null;
        }

        $path = $state->getRealPath();

        if ($path === false || ! is_file($path)) {
            return null;
        }

        $key = $path.'|'.filesize($path);

        return $this->importFiles[$key] ??= [
            'parsed' => FarmadocInventoryAdjustmentImport::parseFile($path, $state->getClientOriginalName()),
            'hash' => (string) hash_file('sha256', $path),
            'name' => $state->getClientOriginalName(),
        ];
    }

    /**
     * @param  array{items: list<array{product_id: int, quantity: int}>, missing: list<array{code: string}>, ambiguous: list<string>, duplicates: list<string>, needs_cost: list<string>}  $plan
     */
    private function planSignature(array $plan): string
    {
        return md5((string) json_encode([
            array_map(fn (array $item): array => [$item['product_id'], $item['quantity']], $plan['items']),
            array_column($plan['missing'], 'code'),
            $plan['ambiguous'],
            $plan['needs_cost'],
        ]));
    }

    /**
     * Vista previa: qué se suma, qué no está, qué está en cero y qué impide aplicar.
     */
    private function importPreviewHtml(mixed $branchId, mixed $fileState, bool $merge, bool $skipMissing): HtmlString
    {
        $file = $this->importFile($fileState);

        if ($file === null) {
            return new HtmlString('');
        }

        if (blank($branchId)) {
            return $this->previewBox('gray', '<strong>Elija la sucursal</strong> para cruzar los códigos con su inventario.');
        }

        $inventory = $this->inventory($branchId);

        if ($inventory['index'] === []) {
            return $this->inventoryProblemHtml($branchId);
        }

        $parsed = $file['parsed'];
        $plan = FarmadocInventoryAdjustmentImport::plan($parsed['lines'], $inventory['rows'], $merge);
        $issues = FarmadocInventoryAdjustmentImport::blockingIssues($parsed, $plan, $skipMissing);

        if (($previous = FarmadocInventoryAdjustmentImport::previousAdjustment($file['hash'])) !== null) {
            $issues[] = 'Este mismo archivo ya se aplicó en el ajuste '.$previous->adjustment_number.' ('.FarmadocInventoryAdjustment::statusLabel($previous->status).'). No se suma dos veces.';
        }

        $units = array_sum(array_column($plan['items'], 'quantity'));
        $branch = $this->branchOptions()[(int) $branchId] ?? 'la sucursal';
        $cell = 'padding: 6px 10px; border-bottom: 1px solid color-mix(in oklab, var(--gray-500) 18%, transparent)';
        $number = 'text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap';
        $html = '';

        $html .= '<div style="display: flex; flex-wrap: wrap; gap: 6px 18px; align-items: baseline; font-variant-numeric: tabular-nums">'
            .'<span style="font-size: 15px"><strong>Suma '.number_format($units, 0, ',', '.').'</strong> '.($units === 1 ? 'unidad' : 'unidades').' en <strong>'.count($plan['items']).'</strong> '.(count($plan['items']) === 1 ? 'producto' : 'productos').'</span>'
            .'<span style="font-size: 13px; opacity: .8">en '.e($branch).' · archivo «'.e($file['name']).'»</span>'
            .'<span style="font-size: 13px; opacity: .8">· '.count($plan['missing']).' no encontrados · '.count($parsed['skipped']).' en cero</span>'
            .'</div>';

        if ($issues !== []) {
            $shown = array_slice($issues, 0, 30);
            $html .= '<div role="alert" style="margin-top: 10px; padding: 10px 14px; border-radius: 12px; color: var(--danger-700); background: color-mix(in oklab, var(--danger-500) 10%, transparent)">'
                .'<strong>Todavía no se puede aplicar:</strong><ul style="margin: 6px 0 0 18px; list-style: disc">'
                .implode('', array_map(fn (string $issue): string => '<li>'.e($issue).'</li>', $shown))
                .(count($issues) > count($shown) ? '<li>y '.(count($issues) - count($shown)).' más.</li>' : '')
                .'</ul></div>';
        } else {
            $html .= '<div role="status" style="margin-top: 10px; padding: 10px 14px; border-radius: 12px; color: var(--success-700); background: color-mix(in oklab, var(--success-500) 10%, transparent)">'
                .'Todo listo. Revise la tabla y pulse <strong>«Aplicar ajuste»</strong>: Farmadoc suma todo o nada.</div>';
        }

        if ($plan['items'] !== []) {
            $html .= '<div style="margin-top: 12px; max-height: 360px; overflow: auto; border-radius: 12px; border: 1px solid color-mix(in oklab, var(--gray-500) 25%, transparent)">'
                .'<style>.tdg-import-table thead { background: var(--gray-50) } .dark .tdg-import-table thead { background: var(--gray-800) }</style>'
                .'<table class="tdg-import-table" style="width: 100%; border-collapse: collapse; font-size: 13px"><thead style="position: sticky; top: 0"><tr>'
                .'<th style="'.$cell.'; text-align: left">Fila</th><th style="'.$cell.'; text-align: left">Código</th><th style="'.$cell.'; text-align: left">Producto en Inventario TDG</th>'
                .'<th style="'.$cell.'; '.$number.'">Existencia</th><th style="'.$cell.'; '.$number.'">Suma</th><th style="'.$cell.'; '.$number.'">Queda</th></tr></thead><tbody>';

            foreach ($plan['items'] as $item) {
                $html .= '<tr><td style="'.$cell.'; white-space: nowrap">'.e(implode(', ', $item['lines'])).'</td>'
                    .'<td style="'.$cell.'; font-family: ui-monospace, monospace">'.e($item['code']).'</td>'
                    .'<td style="'.$cell.'">'.e($item['name']).'</td>'
                    .'<td style="'.$cell.'; '.$number.'">'.e(FarmadocMeneGrandeInventory::quantity($item['stock_before'])).'</td>'
                    .'<td style="'.$cell.'; '.$number.'; color: var(--success-600); font-weight: 600">+'.number_format($item['quantity'], 0, ',', '.').'</td>'
                    .'<td style="'.$cell.'; '.$number.'; font-weight: 600">'.e(FarmadocMeneGrandeInventory::quantity($item['stock_after'])).'</td></tr>';
            }

            $html .= '</tbody></table></div>';
        }

        if ($plan['missing'] !== []) {
            $html .= '<details style="margin-top: 10px"'.($skipMissing ? '' : ' open').'><summary style="cursor: pointer; font-weight: 600; color: var(--warning-700)">No están en '.e($branch).' ('.count($plan['missing']).')'.($skipMissing ? ': se dejan fuera' : '').'</summary>'
                .'<ul style="margin: 6px 0 0 18px; list-style: disc; font-size: 13px">'
                .implode('', array_map(fn (array $row): string => '<li>Fila '.$row['line'].' · <span style="font-family: ui-monospace, monospace">'.e($row['code']).'</span> · '.e($row['description']).' (cant. '.$row['quantity'].')</li>', $plan['missing']))
                .'</ul></details>';
        }

        if ($parsed['skipped'] !== []) {
            $html .= '<details style="margin-top: 8px"><summary style="cursor: pointer; font-weight: 600; opacity: .8">En cero, no se suman ('.count($parsed['skipped']).')</summary>'
                .'<ul style="margin: 6px 0 0 18px; list-style: disc; font-size: 13px">'
                .implode('', array_map(fn (array $row): string => '<li>Fila '.$row['line'].' · <span style="font-family: ui-monospace, monospace">'.e($row['code']).'</span> · '.e($row['description']).'</li>', $parsed['skipped']))
                .'</ul></details>';
        }

        return new HtmlString('<div style="padding: 12px 14px; border-radius: 14px; border: 1px solid color-mix(in oklab, var(--gray-500) 25%, transparent)">'.$html.'</div>');
    }

    private function previewBox(string $tone, string $html): HtmlString
    {
        return new HtmlString('<div role="status" style="padding: 10px 14px; border-radius: 12px; background: color-mix(in oklab, var(--'.$tone.'-500) 10%, transparent)">'.$html.'</div>');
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
