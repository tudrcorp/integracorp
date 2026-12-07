<?php

declare(strict_types=1);

namespace App\Filament\Operations\Pages;

use App\Filament\Concerns\AuthorizesDepartmentNavigation;
use App\Filament\Concerns\SelectsFarmadocBranch;
use App\Filament\Operations\Resources\FarmadocBranchTransfers\FarmadocBranchTransferResource;
use App\Filament\Operations\Resources\FarmadocTransferOrders\FarmadocTransferOrderResource;
use App\Models\FarmadocBranchTransfer;
use App\Models\User;
use App\Services\Farmadoc\FarmadocBranchTransfersClient;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Farmadoc\FarmadocBranchTransferProducts;
use App\Support\Farmadoc\FarmadocBranchTransferSubmitter;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocMeneGrandeInventory;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;
use UnitEnum;

/**
 * Inventario TDG: inventario de una sucursal de Farmadoc (de las que Farmadoc habilitó para IntegraCorp),
 * en solo lectura: existencias y precio de venta que se cobra. Los datos vienen del API de Farmadoc ({@see FarmadocMeneGrandeInventoryClient});
 * acceso con el permiso de menú `inventario-mene-grande` de Operaciones. Los costos se muestran (y se
 * pueden ordenar) solo con el permiso aparte `ver-costos-mene-grande`.
 *
 * «Trasladar» (permiso de menú `traslados-inventario-tdg`) solicita a Farmadoc mover productos de la
 * sucursal que se está viendo a otra sucursal TDG; Farmadoc lo aprueba ({@see FarmadocBranchTransferSubmitter}).
 */
class InventarioMeneGrande extends Page implements HasTable
{
    use AuthorizesDepartmentNavigation;
    use InteractsWithTable;
    use SelectsFarmadocBranch;

    /** Segundos entre dos «Actualizar» del mismo analista. */
    private const REFRESH_COOLDOWN_SECONDS = 15;

    protected static ?string $navigationLabel = 'Inventario TDG';

    protected static ?string $title = 'Inventario TDG';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static string|UnitEnum|null $navigationGroup = 'INVENTARIO DIAGNOMOVIL';

    protected static ?int $navigationSort = 11;

    protected static ?string $slug = 'inventario-mene-grande';

    protected string $view = 'filament.operations.pages.inventario-mene-grande';

    /**
     * @var array{branch_id: int|null, branch_name: string|null, generated_at: string|null, fetched_at: string|null, rows: list<array<string, mixed>>, stale: bool, error: string|null}|null
     */
    private ?array $snapshot = null;

    /** Se evalúa una vez por petición: lo consultan varias columnas y la paginación. */
    private ?bool $canSeeCosts = null;

    /** @var array<int, array<string, mixed>>|null productos con disponible en la sucursal actual (por petición) */
    private ?array $transferableRows = null;

    public function mount(): void
    {
        $this->resolveInitialFarmadocBranch();
    }

    public function getSubheading(): string|Htmlable|null
    {
        if ($this->currentBranch() === null) {
            return 'Elija la sucursal de Farmadoc que quiere consultar. Existencias y precios en USD, solo lectura.';
        }

        $snapshot = $this->snapshot();
        $branch = $snapshot['branch_name'] ?? $this->currentBranch()['name'];

        return $branch.'. Existencias y precios en Farmadoc (USD), solo lectura.'
            .($snapshot['fetched_at'] !== null ? ' Consultado '.$this->dateLabel($snapshot['fetched_at']).'.' : '');
    }

    /**
     * @return array{products: int, low: int, out: int, units: float}
     */
    public function getSummary(): array
    {
        return FarmadocMeneGrandeInventory::summary($this->snapshot()['rows']);
    }

    public function getNotice(): ?string
    {
        $snapshot = $this->snapshot();

        if ($snapshot['error'] === null || ! $snapshot['stale']) {
            return null;
        }

        return 'No fue posible actualizar desde Farmadoc ('.$snapshot['error'].'). Se muestra el inventario consultado '
            .$this->dateLabel($snapshot['fetched_at']).'.';
    }

    public function getError(): ?string
    {
        $snapshot = $this->snapshot();

        return $snapshot['error'] !== null && ! $snapshot['stale'] ? $snapshot['error'] : null;
    }

    public function canSeeCosts(): bool
    {
        return $this->canSeeCosts ??= BusinessFilamentActionAccess::userCan(BusinessFilamentActionPermissionRegistry::VIEW_MENE_GRANDE_COSTS);
    }

    public function formatQuantity(float $value): string
    {
        return FarmadocMeneGrandeInventory::quantity($value);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, int|string $page, int|string $recordsPerPage, ?string $sortColumn, ?string $sortDirection, ?array $filters): LengthAwarePaginator => FarmadocMeneGrandeInventory::paginate(
                $this->snapshot()['rows'],
                $filters,
                $search,
                (int) $page,
                is_numeric($recordsPerPage) ? (int) $recordsPerPage : 25,
                $sortColumn,
                $sortDirection,
                $this->canSeeCosts(),
            ))
            ->searchable()
            ->searchDebounce('400ms')
            ->searchPlaceholder('Buscar por producto, código, principio activo o ubicación')
            ->emptyStateHeading(fn (): string => match (true) {
                $this->currentBranch() === null => 'Elija una sucursal',
                $this->getError() !== null => 'No se pudo cargar el inventario',
                default => 'Sin productos',
            })
            ->emptyStateDescription(fn (): string => match (true) {
                $this->currentBranch() === null => 'Arriba, en «Sucursal», elija cuál quiere consultar.',
                $this->getError() !== null => $this->getError().' Pulse «Actualizar» para reintentar.',
                filled($this->getTableSearch()) || $this->hasActiveFilters() => 'Ningún producto coincide con la búsqueda o los filtros. Pruebe con otro término o quite los filtros.',
                default => 'Farmadoc no tiene productos registrados en esta sucursal.',
            })
            ->emptyStateIcon(Heroicon::OutlinedCube)
            ->paginated(FarmadocMeneGrandeInventory::PER_PAGE_OPTIONS)
            ->defaultPaginationPageOption(25)
            ->defaultSort('name')
            ->striped()
            ->deferFilters(false)
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->filters([
                SelectFilter::make('stock_status')
                    ->label('Estado')
                    ->options(FarmadocMeneGrandeInventory::statusOptions())
                    ->native(false),
                SelectFilter::make('category')
                    ->label('Categoría')
                    ->options(fn (): array => FarmadocMeneGrandeInventory::categoryOptions($this->snapshot()['rows']))
                    ->searchable()
                    ->native(false),
                Filter::make('only_active')
                    ->label('Solo productos activos')
                    ->toggle(),
            ], layout: FiltersLayout::AboveContentCollapsible)
            ->columns([
                TextColumn::make('name')
                    ->label('Producto')
                    ->description(fn (array $record): ?string => FarmadocMeneGrandeInventory::detailsLine($record))
                    ->weight(FontWeight::Medium)
                    ->wrap()
                    ->lineClamp(2)
                    ->icon(Heroicon::Cube)
                    ->iconColor('gray')
                    ->sortable(),
                TextColumn::make('code')
                    ->label('Código')
                    ->badge()
                    ->color('primary')
                    ->fontFamily(FontFamily::Mono)
                    ->copyable()
                    ->copyMessage('Código copiado')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('active_ingredients')
                    ->label('Principio(s) activo(s)')
                    ->placeholder('—')
                    ->limit(48)
                    ->tooltip(fn (array $record): ?string => $record['active_ingredients'] ?? null)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('stock_status')
                    ->label('Estado')
                    ->formatStateUsing(fn (?string $state): string => FarmadocMeneGrandeInventory::statusLabel($state))
                    ->badge()
                    ->color(fn (?string $state): string => FarmadocMeneGrandeInventory::statusColor($state)),
                TextColumn::make('quantity')
                    ->label('Existencias')
                    ->formatStateUsing(fn (mixed $state): string => FarmadocMeneGrandeInventory::quantity($state))
                    ->weight(FontWeight::Medium)
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('available_quantity')
                    ->label('Disponible')
                    ->formatStateUsing(fn (mixed $state): string => FarmadocMeneGrandeInventory::quantity($state))
                    ->weight(FontWeight::Medium)
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('reserved_quantity')
                    ->label('Reservado')
                    ->formatStateUsing(fn (mixed $state): string => FarmadocMeneGrandeInventory::quantity($state))
                    ->alignEnd()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('reorder_point')
                    ->label('Reorden')
                    ->formatStateUsing(fn (mixed $state): string => FarmadocMeneGrandeInventory::quantity($state))
                    ->placeholder('—')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('minimum_stock')
                    ->label('Stock mínimo')
                    ->formatStateUsing(fn (mixed $state): string => FarmadocMeneGrandeInventory::quantity($state))
                    ->placeholder('—')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('maximum_stock')
                    ->label('Stock máximo')
                    ->formatStateUsing(fn (mixed $state): string => FarmadocMeneGrandeInventory::quantity($state))
                    ->placeholder('—')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sale_price')
                    ->label('Precio de venta')
                    ->formatStateUsing(fn (mixed $state): string => FarmadocMeneGrandeInventory::money($state))
                    ->description(fn (array $record): ?string => FarmadocMeneGrandeInventory::priceSourceNote($record))
                    ->tooltip('Precio unitario sin IVA que se cobra hoy en la sucursal')
                    ->placeholder('—')
                    ->weight(FontWeight::Medium)
                    ->alignEnd()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('sale_price_with_vat')
                    ->label('Precio con IVA')
                    ->formatStateUsing(fn (mixed $state): string => FarmadocMeneGrandeInventory::money($state))
                    ->description(fn (array $record): ?string => ($record['applies_vat'] ?? null) === false ? 'Exento de IVA' : null)
                    ->placeholder('—')
                    ->alignEnd()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('cost_price')
                    ->label('Costo')
                    ->formatStateUsing(fn (mixed $state): string => FarmadocMeneGrandeInventory::money($state))
                    ->tooltip('Costo unitario sin IVA')
                    ->placeholder('—')
                    ->color('gray')
                    ->alignEnd()
                    ->sortable()
                    ->visible(fn (): bool => $this->canSeeCosts())
                    ->toggleable(),
                TextColumn::make('cost_with_vat')
                    ->label('Costo + IVA')
                    ->formatStateUsing(fn (mixed $state): string => FarmadocMeneGrandeInventory::money($state))
                    ->placeholder('—')
                    ->color('gray')
                    ->alignEnd()
                    ->sortable()
                    ->visible(fn (): bool => $this->canSeeCosts())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('storage_location')
                    ->label('Ubicación')
                    ->placeholder('—')
                    ->limit(30)
                    ->tooltip(fn (array $record): ?string => $record['storage_location'] ?? null)
                    ->icon(Heroicon::MapPin)
                    ->iconColor('gray')
                    ->toggleable(),
                IconColumn::make('allow_negative_stock')
                    ->label('Negativo')
                    ->boolean()
                    ->trueIcon(Heroicon::CheckCircle)
                    ->falseIcon(Heroicon::XCircle)
                    ->trueColor('warning')
                    ->falseColor('gray')
                    ->alignCenter()
                    ->tooltip(fn (array $record): string => ($record['allow_negative_stock'] ?? false)
                        ? 'Se permite saldo negativo en esta sucursal'
                        : 'No se permite saldo negativo')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('last_movement_at')
                    ->label('Último movimiento')
                    ->dateTime('d/m/Y H:i', (string) config('app.timezone'))
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('last_stock_take_at')
                    ->label('Último conteo')
                    ->dateTime('d/m/Y H:i', (string) config('app.timezone'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ]);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->transferAction(),
            Action::make('newOrder')
                ->label('Nuevo pedido')
                ->icon(Heroicon::OutlinedShoppingCart)
                ->color('warning')
                ->visible(fn (): bool => PedidoMeneGrande::canAccess())
                ->url(fn (): string => ($this->currentBranch()['orders'] ?? false) === true
                    ? PedidoMeneGrande::getUrl(['sucursal' => $this->currentBranchId()])
                    : PedidoMeneGrande::getUrl()),
            Action::make('orders')
                ->label('Pedidos')
                ->icon(Heroicon::OutlinedClipboardDocumentList)
                ->color('gray')
                ->visible(fn (): bool => FarmadocTransferOrderResource::canAccess())
                ->url(fn (): string => FarmadocTransferOrderResource::getUrl()),
            Action::make('transfers')
                ->label('Traslados')
                ->icon(Heroicon::OutlinedTruck)
                ->color('gray')
                ->visible(fn (): bool => FarmadocBranchTransferResource::canAccess())
                ->url(fn (): string => FarmadocBranchTransferResource::getUrl()),
            Action::make('refreshInventory')
                ->label('Actualizar')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->disabled(fn (): bool => $this->currentBranch() === null)
                ->action(function (): void {
                    $this->refreshInventory();
                }),
        ];
    }

    /**
     * Solicitar a Farmadoc un traslado desde la sucursal que se está viendo hacia otra sucursal TDG.
     */
    private function transferAction(): Action
    {
        return Action::make('transferStock')
            ->label('Trasladar')
            ->icon(Heroicon::OutlinedTruck)
            ->color('primary')
            ->visible(fn (): bool => FarmadocBranchTransferResource::canAccess())
            ->disabled(fn (): bool => $this->transferProblem() !== null)
            ->tooltip(fn (): ?string => $this->transferProblem())
            ->modalHeading(fn (): string => 'Trasladar desde '.($this->currentBranch()['name'] ?? 'esta sucursal'))
            ->modalDescription('Elija el destino y los productos. Solo puede trasladar hasta lo disponible. Farmadoc debe aprobarlo: el inventario se mueve cuando el gerente o administrador lo completa allá.')
            ->modalIcon(Heroicon::OutlinedTruck)
            ->modalWidth('3xl')
            ->modalSubmitActionLabel('Solicitar traslado')
            ->schema([
                Select::make('destination')
                    ->label('Sucursal destino')
                    ->options(fn (): array => $this->transferDestinationOptions())
                    ->native(false)
                    ->required()
                    ->helperText('Solo sucursales TDG habilitadas por Farmadoc para traslados.'),
                Repeater::make('lines')
                    ->label('Productos')
                    ->schema([
                        Select::make('product_id')
                            ->label('Producto')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => FarmadocBranchTransferProducts::search($this->snapshot()['rows'], $search))
                            ->getOptionLabelUsing(fn (mixed $value): ?string => ($row = $this->transferableRow($value)) !== null ? FarmadocBranchTransferProducts::label($row) : null)
                            ->options(fn (): array => FarmadocBranchTransferProducts::search($this->snapshot()['rows'], ''))
                            ->live()
                            ->distinct()
                            ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                            ->required()
                            ->columnSpan(['default' => 1, 'md' => 3]),
                        TextInput::make('quantity')
                            ->label('Cantidad')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(fn (Get $get): int => FarmadocBranchTransferProducts::maxQuantity($this->transferableRow($get('product_id'))) ?? FarmadocBranchTransferSubmitter::MAX_QUANTITY)
                            ->helperText(fn (Get $get): ?string => ($row = $this->transferableRow($get('product_id'))) !== null
                                ? 'Disponible: '.FarmadocMeneGrandeInventory::quantity((float) ($row['available_quantity'] ?? 0))
                                : null)
                            ->required()
                            ->columnSpan(1),
                    ])
                    ->columns(['default' => 1, 'md' => 4])
                    ->defaultItems(1)
                    ->minItems(1)
                    ->maxItems(FarmadocBranchTransferSubmitter::MAX_LINES)
                    ->addActionLabel('Agregar producto')
                    ->reorderable(false),
                Textarea::make('notes')
                    ->label('Motivo del traslado')
                    ->placeholder('Ej.: reposición de MENE GRANDE por alta demanda de la semana.')
                    ->required()
                    ->minLength(5)
                    ->maxLength(1000)
                    ->rows(2),
            ])
            ->action(function (array $data, Action $action): void {
                $this->submitTransfer($data, $action);
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function submitTransfer(array $data, Action $action): void
    {
        abort_unless(static::canAccess() && FarmadocBranchTransferResource::canAccess(), 403);

        $user = Auth::user();
        $problem = $this->transferProblem();

        if (! $user instanceof User || $problem !== null) {
            Notification::make()->title('No se puede trasladar')->body($problem ?? 'Vuelva a iniciar sesión.')->warning()->send();
            $action->halt();

            return;
        }

        $destination = FarmadocVisibleBranches::find($this->farmadocBranchList()['branches'], $data['destination'] ?? null, FarmadocVisibleBranches::PURPOSE_TRANSFERS);
        $origin = $this->currentBranch();

        if ($destination === null || $origin === null || $destination['id'] === $origin['id']) {
            Notification::make()->title('Elija otra sucursal destino')->body('Debe ser una sucursal TDG habilitada para traslados y distinta a la de origen.')->warning()->send();
            $action->halt();

            return;
        }

        $limiterKey = 'farmadoc-branch-transfer-create:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($limiterKey, 5)) {
            Notification::make()->title('Espere un momento')->body('Solicitó varios traslados seguidos. Intente de nuevo en '.RateLimiter::availableIn($limiterKey).' s.')->warning()->send();
            $action->halt();

            return;
        }

        try {
            $transfer = FarmadocBranchTransferSubmitter::create(
                array_values(is_array($data['lines'] ?? null) ? $data['lines'] : []),
                $this->snapshot()['rows'],
                $origin,
                $destination,
                is_string($data['notes'] ?? null) ? $data['notes'] : null,
                $user,
            );
        } catch (FarmadocException $exception) {
            Notification::make()->title('Revise el traslado')->body($exception->getMessage())->danger()->send();
            $action->halt();

            return;
        }

        RateLimiter::hit($limiterKey, 60);

        $error = FarmadocBranchTransferSubmitter::send($transfer, app(FarmadocBranchTransfersClient::class));
        $transfer->refresh();

        match (true) {
            $error === null => Notification::make()
                ->title('Traslado '.$transfer->transfer_number.' solicitado')
                ->body('Farmadoc lo recibió ('.$transfer->transfer_code.'). Queda por aprobar por un gerente o administrador.')
                ->success()
                ->send(),
            $transfer->status === FarmadocBranchTransfer::STATUS_REJECTED => Notification::make()
                ->title('Farmadoc no aceptó el traslado')
                ->body($error)
                ->danger()
                ->persistent()
                ->send(),
            default => Notification::make()
                ->title('Traslado guardado, falta confirmar en Farmadoc')
                ->body($error.' Ábralo y pulse «Reintentar envío»: no se duplica.')
                ->warning()
                ->persistent()
                ->send(),
        };

        $this->redirect(FarmadocBranchTransferResource::getUrl('view', ['record' => $transfer]), navigate: true);
    }

    /**
     * Por qué no se puede trasladar desde la sucursal actual (o null si se puede).
     */
    public function transferProblem(): ?string
    {
        $branch = $this->currentBranch();

        if ($branch === null) {
            return 'Elija primero la sucursal de origen.';
        }

        if (($branch['transfers'] ?? false) !== true) {
            return 'Farmadoc no habilitó '.$branch['name'].' para traslados.';
        }

        if ($this->transferDestinationOptions() === []) {
            return 'No hay otra sucursal TDG habilitada para recibir traslados.';
        }

        $snapshot = $this->snapshot();

        if ($snapshot['error'] !== null && ! $snapshot['stale']) {
            return 'No se pudo cargar el inventario de origen. Pulse «Actualizar».';
        }

        if ($this->transferableRows() === []) {
            return 'Esta sucursal no tiene productos con disponible para trasladar.';
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function transferDestinationOptions(): array
    {
        $options = FarmadocVisibleBranches::options($this->farmadocBranchList()['branches'], FarmadocVisibleBranches::PURPOSE_TRANSFERS);
        unset($options[$this->currentBranchId() ?? 0]);

        return $options;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function transferableRow(mixed $productId): ?array
    {
        $productId = FarmadocVisibleBranches::positiveInt(is_int($productId) || is_string($productId) ? $productId : null);

        return $productId !== null ? ($this->transferableRows()[$productId] ?? null) : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function transferableRows(): array
    {
        return $this->transferableRows ??= FarmadocBranchTransferProducts::transferable($this->snapshot()['rows']);
    }

    public function refreshInventory(): void
    {
        abort_unless(static::canAccess(), 403);

        $branchId = $this->currentBranchId();

        if ($branchId === null) {
            Notification::make()->title('Elija primero una sucursal')->warning()->send();

            return;
        }

        $limiterKey = 'farmadoc-mene-grande-refresh:'.Auth::id();

        if (RateLimiter::tooManyAttempts($limiterKey, 1)) {
            Notification::make()
                ->title('Espere unos segundos')
                ->body('El inventario se acaba de actualizar. Puede volver a intentarlo en '.RateLimiter::availableIn($limiterKey).' s.')
                ->warning()
                ->send();

            return;
        }

        RateLimiter::hit($limiterKey, self::REFRESH_COOLDOWN_SECONDS);

        $this->snapshot = app(FarmadocMeneGrandeInventoryClient::class)->snapshot($branchId, refresh: true);
        $this->transferableRows = null;
        $this->flushCachedTableRecords();

        if ($this->snapshot['error'] !== null) {
            Notification::make()
                ->title('No se pudo actualizar')
                ->body($this->snapshot['stale']
                    ? $this->snapshot['error'].' Se sigue mostrando la última consulta.'
                    : $this->snapshot['error'])
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Inventario actualizado')
            ->body(count($this->snapshot['rows']).' productos de '.($this->snapshot['branch_name'] ?? $this->currentBranch()['name'] ?? 'la sucursal').'.')
            ->success()
            ->send();
    }

    /**
     * @return array{branch_id: int|null, branch_name: string|null, generated_at: string|null, fetched_at: string|null, rows: list<array<string, mixed>>, stale: bool, error: string|null}
     */
    private function snapshot(): array
    {
        $branchId = $this->currentBranchId();

        if ($branchId === null) {
            return ['branch_id' => null, 'branch_name' => null, 'generated_at' => null, 'fetched_at' => null, 'rows' => [], 'stale' => false, 'error' => null];
        }

        return $this->snapshot ??= app(FarmadocMeneGrandeInventoryClient::class)->snapshot($branchId);
    }

    protected function farmadocBranchPurpose(): string
    {
        return FarmadocVisibleBranches::PURPOSE_INVENTORY;
    }

    protected function farmadocBranchChanged(): void
    {
        $this->snapshot = null;
        $this->transferableRows = null;
        $this->resetPage();
        $this->flushCachedTableRecords();
    }

    private function hasActiveFilters(): bool
    {
        $filters = $this->tableFilters ?? [];

        return filled($filters['stock_status']['value'] ?? null)
            || filled($filters['category']['value'] ?? null)
            || (bool) ($filters['only_active']['isActive'] ?? false);
    }

    private function dateLabel(?string $iso): string
    {
        if ($iso === null) {
            return 'anteriormente';
        }

        try {
            return 'el '.Carbon::parse($iso)->timezone((string) config('app.timezone'))->format('d/m/Y \a \l\a\s h:i a');
        } catch (Throwable) {
            return 'anteriormente';
        }
    }
}
