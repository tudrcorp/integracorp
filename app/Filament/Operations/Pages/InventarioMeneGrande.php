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
use App\Support\Farmadoc\FarmadocInventoryLogbookLoader;
use App\Support\Farmadoc\FarmadocMeneGrandeInventory;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use App\Support\Filament\OperationsPanelNavigationGroups;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Renderless;
use Throwable;
use UnitEnum;

/**
 * Inventario TDG: inventario de una sucursal de Farmadoc (de las que Farmadoc habilitó para IntegraCorp),
 * en solo lectura: existencias y precio de venta que se cobra. Los datos vienen del API de Farmadoc ({@see FarmadocMeneGrandeInventoryClient});
 * acceso con el permiso de menú `inventario-mene-grande` de Operaciones. Los costos se muestran (y se
 * pueden ordenar) solo con el permiso aparte `ver-costos-mene-grande`.
 *
 * «Trasladar seleccionados» (acción masiva, permiso de menú `traslados-inventario-tdg`) solicita a Farmadoc
 * mover los productos marcados de la sucursal que se está viendo a otra sucursal TDG; Farmadoc lo aprueba ({@see FarmadocBranchTransferSubmitter}).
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

    protected static string|UnitEnum|null $navigationGroup = OperationsPanelNavigationGroups::TDG_INVENTORY;

    protected static ?int $navigationSort = 1;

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
            // Cada 60 s, solo con la página abierta: un descuento, ajuste o traslado confirmado descarta la
            // copia de la sucursal ({@see FarmadocMeneGrandeInventoryClient::invalidate()}), así que la
            // existencia nueva aparece sola. Entre movimientos, sale de la copia (~1 ms).
            ->poll('60s')
            ->checkIfRecordIsSelectableUsing(fn (array $record): bool => $this->transferableRow($record['product_id'] ?? null) !== null)
            ->selectCurrentPageOnly()
            ->maxSelectableRecords(FarmadocBranchTransferSubmitter::MAX_LINES)
            ->resolveSelectedRecordsUsing(fn (array $keys): Collection => collect(FarmadocMeneGrandeInventory::selectedRows($this->snapshot()['rows'], $keys)))
            ->recordActions([
                Action::make('logbook')
                    ->label('Ver')
                    ->tooltip('Bitácora del medicamento: recetas, entregas, traslados, pedidos, ajustes y kardex')
                    ->icon(Heroicon::OutlinedEye)
                    ->button()
                    ->size('sm')
                    ->color('gray')
                    ->visible(fn (): bool => BitacoraInventarioTdg::canAccess())
                    ->extraAttributes(fn (array $record): array => $this->logbookButtonAttributes($record))
                    ->url(fn (array $record): ?string => ($branchId = $this->currentBranchId()) !== null && FarmadocVisibleBranches::positiveInt($record['inventory_id'] ?? null) !== null
                        ? BitacoraInventarioTdg::urlFor($branchId, (int) $record['inventory_id'])
                        : null),
            ])
            ->toolbarActions([
                $this->transferBulkAction(),
            ])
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
    /**
     * «Ver»: al pulsarlo muestra un spinner hasta que abre la bitácora (un clic con Ctrl/Cmd o Shift
     * abre otra pestaña y no lo muestra). Al dejar el mouse o el foco un instante sobre el botón, la
     * bitácora se empieza a armar en el servidor ({@see warmLogbook()}), así que al hacer clic suele
     * abrir ya lista.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, string>
     */
    protected function logbookButtonAttributes(array $record): array
    {
        $inventoryId = FarmadocVisibleBranches::positiveInt($record['inventory_id'] ?? null);
        $branchId = $this->currentBranchId();

        if ($inventoryId === null || $branchId === null) {
            return [];
        }

        $warm = "clearTimeout(\$el._tdgWarm); \$el._tdgWarm = setTimeout(() => { window.tdgLogbookWarm ??= {}; if (Date.now() - (window.tdgLogbookWarm['{$branchId}-{$inventoryId}'] || 0) > 25000) { window.tdgLogbookWarm['{$branchId}-{$inventoryId}'] = Date.now(); \$wire.warmLogbook({$inventoryId}) } }, 180)";

        return [
            'class' => 'tdg-logbook-open',
            'x-on:click.capture' => "if (! \$event.ctrlKey && ! \$event.metaKey && ! \$event.shiftKey && \$event.button === 0) { \$el.classList.add('tdg-opening'); \$el.setAttribute('aria-busy', 'true') }",
            'x-on:mouseenter' => $warm,
            'x-on:focus' => $warm,
            'x-on:mouseleave' => "clearTimeout(\$el._tdgWarm)",
            'x-on:blur' => "clearTimeout(\$el._tdgWarm)",
        ];
    }

    /**
     * Arma y guarda la bitácora de un producto antes del clic en «Ver». No vuelve a pintar la tabla; si
     * algo falla, no avisa: la bitácora se arma de todos modos al abrirla.
     */
    #[Renderless]
    public function warmLogbook(mixed $inventoryId): void
    {
        $inventoryId = FarmadocVisibleBranches::positiveInt(is_int($inventoryId) || is_string($inventoryId) ? $inventoryId : null);
        $branchId = $this->currentBranchId();

        if ($inventoryId === null || $branchId === null || ! BitacoraInventarioTdg::canAccess()) {
            return;
        }

        if (FarmadocInventoryLogbookLoader::cached($branchId, $inventoryId) !== null) {
            return;
        }

        $limiterKey = 'tdg-inventory-logbook-warm:'.Auth::id();

        if (RateLimiter::tooManyAttempts($limiterKey, 40)) {
            return;
        }

        RateLimiter::hit($limiterKey, 60);

        try {
            if (($branch = FarmadocInventoryLogbookLoader::branch($branchId)) !== null) {
                FarmadocInventoryLogbookLoader::load($branch, $inventoryId);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    protected function getHeaderActions(): array
    {
        return [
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
     * Acción masiva «Trasladar seleccionados»: los productos marcados en la tabla se trasladan desde la
     * sucursal que se está viendo a otra sucursal TDG; Farmadoc lo aprueba.
     */
    private function transferBulkAction(): BulkAction
    {
        return BulkAction::make('transferSelected')
            ->label('Trasladar seleccionados')
            ->icon(Heroicon::OutlinedTruck)
            ->color('primary')
            ->button()
            ->visible(fn (): bool => FarmadocBranchTransferResource::canAccess())
            ->disabled(fn (): bool => $this->transferProblem() !== null)
            ->tooltip(fn (): ?string => $this->transferProblem())
            ->modalHeading(fn (Collection $records): string => 'Trasladar '.self::productsLabel(count($this->selectedTransferLines($records))))
            ->modalDescription(fn (Collection $records): string => 'Escriba cuánto mueve de cada uno. Farmadoc lo aprueba y el inventario se mueve cuando allá lo completan.'
                .(($left = $this->markedCount() - count($this->selectedTransferLines($records))) > 0
                    ? ' '.($left === 1 ? '1 producto marcado no se incluyó porque ya no tiene' : $left.' productos marcados no se incluyeron porque ya no tienen').' disponible.'
                    : ''))
            ->modalIcon(Heroicon::OutlinedTruck)
            ->modalIconColor('primary')
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel('Solicitar traslado')
            ->mountUsing(function (Collection $records, ?Schema $schema, BulkAction $action): void {
                $lines = $this->selectedTransferLines($records);

                // Nunca una modal vacía: si nada de lo marcado se puede mover, se explica por qué.
                if ($lines === []) {
                    Notification::make()
                        ->title($this->markedCount() === 0 ? 'Marque los productos que quiere trasladar' : 'Lo marcado ya no tiene disponible')
                        ->body($this->markedCount() === 0
                            ? 'Use las casillas de la izquierda de la tabla y pulse otra vez «Trasladar seleccionados».'
                            : 'Pulse «Actualizar» (arriba a la derecha) para ver las existencias de ahora y vuelva a marcar.')
                        ->warning()
                        ->send();
                    $action->cancel();

                    return;
                }

                $schema?->fill([
                    'destination' => count($options = $this->transferDestinationOptions()) === 1 ? array_key_first($options) : null,
                    'lines' => $lines,
                ]);
            })
            ->schema([
                Html::make(fn (): HtmlString => $this->transferRouteHtml()),
                ToggleButtons::make('destination')
                    ->label('Llega a')
                    ->options(fn (): array => $this->transferDestinationOptions())
                    ->icons(fn (): array => array_fill_keys(array_keys($this->transferDestinationOptions()), Heroicon::OutlinedBuildingStorefront))
                    ->inline()
                    ->required()
                    ->live()
                    ->validationMessages(['required' => 'Elija la sucursal destino.'])
                    ->helperText('Solo sucursales TDG habilitadas por Farmadoc para traslados.'),
                Repeater::make('lines')
                    ->label('Cantidades')
                    ->hiddenLabel()
                    ->table([
                        TableColumn::make('Producto'),
                        TableColumn::make('Disponible')->alignment(Alignment::End)->width('120px'),
                        TableColumn::make('Cantidad a trasladar')->width('190px'),
                        TableColumn::make('')->width('80px'),
                    ])
                    ->schema([
                        Hidden::make('product_id'),
                        Html::make(fn (Get $get): HtmlString => $this->transferProductHtml($get('product_id'))),
                        Html::make(fn (Get $get): HtmlString => new HtmlString('<div style="text-align: right; font-weight: 600; font-variant-numeric: tabular-nums">'
                            .e(FarmadocMeneGrandeInventory::quantity((float) ($this->transferableRow($get('product_id'))['available_quantity'] ?? 0))).'</div>')),
                        // Con etiqueta: en modo tabla Filament la oculta (está el encabezado de la columna);
                        // en pantallas angostas las celdas se apilan y la etiqueta dice qué escribir.
                        TextInput::make('quantity')
                            ->label('Cantidad a trasladar')
                            ->integer()
                            ->required()
                            ->minValue(1)
                            ->maxValue(fn (Get $get): int => FarmadocBranchTransferProducts::maxQuantity($this->transferableRow($get('product_id'))) ?? FarmadocBranchTransferSubmitter::MAX_QUANTITY)
                            ->placeholder('0')
                            // Filament entrega los numéricos como float (1.0); el traslado exige enteros.
                            ->dehydrateStateUsing(fn (mixed $state): mixed => is_numeric($state) && (float) $state === floor((float) $state) ? (int) $state : $state)
                            ->live(onBlur: true)
                            ->validationMessages([
                                'required' => 'Escriba la cantidad.',
                                'min' => 'Mínimo 1.',
                                'max' => 'Solo hay :max disponibles.',
                                'integer' => 'Solo números enteros.',
                            ])
                            ->helperText(fn (Get $get): ?string => $this->remainingHint($get('product_id'), $get('quantity'))),
                        Actions::make([
                            Action::make('fillAvailable')
                                ->label('Todo')
                                ->link()
                                ->tooltip('Trasladar todo lo disponible de este producto')
                                ->visible(fn (Get $get): bool => (FarmadocBranchTransferProducts::maxQuantity($this->transferableRow($get('product_id'))) ?? 0) >= 1
                                    && ($this->transferableRow($get('product_id'))['allow_negative_stock'] ?? false) !== true)
                                ->action(fn (Get $get, Set $set) => $set('quantity', FarmadocBranchTransferProducts::maxQuantity($this->transferableRow($get('product_id'))))),
                        ]),
                    ])
                    ->addable(false)
                    ->reorderable(false)
                    ->deleteAction(fn (Action $action): Action => $action->tooltip('Quitar del traslado'))
                    ->minItems(1)
                    ->maxItems(FarmadocBranchTransferSubmitter::MAX_LINES)
                    ->validationMessages(['min' => 'Deje al menos un producto en el traslado.'])
                    ->live(),
                Textarea::make('notes')
                    ->label('Motivo del traslado')
                    ->placeholder('Ej.: reposición de la sucursal destino por alta demanda de la semana.')
                    ->required()
                    ->minLength(5)
                    ->maxLength(1000)
                    ->rows(2)
                    ->validationMessages(['required' => 'Escriba el motivo del traslado.', 'min' => 'Escriba un motivo un poco más claro (mínimo 5 caracteres).']),
                Html::make(fn (Get $get): HtmlString => $this->transferSummaryHtml($get('lines'), $get('destination'))),
            ])
            ->action(function (array $data, BulkAction $action): void {
                $this->submitTransfer($data, $action);
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * Líneas del formulario a partir de las filas marcadas: solo productos trasladables, sin repetir, cantidad vacía.
     *
     * @param  Collection<int|string, mixed>  $records
     * @return list<array{product_id: int, quantity: null}>
     */
    private function selectedTransferLines(Collection $records): array
    {
        $lines = [];

        foreach ($records as $record) {
            $productId = FarmadocVisibleBranches::positiveInt(is_array($record) ? ($record['product_id'] ?? null) : null);

            if ($productId === null || isset($lines[$productId]) || $this->transferableRow($productId) === null) {
                continue;
            }

            $lines[$productId] = ['product_id' => $productId, 'quantity' => null];
        }

        // Mismo orden que la tabla (por nombre): el analista encuentra cada producto donde lo dejó.
        $lines = array_values($lines);
        usort($lines, fn (array $left, array $right): int => strnatcasecmp(
            (string) ($this->transferableRow($left['product_id'])['name'] ?? ''),
            (string) ($this->transferableRow($right['product_id'])['name'] ?? ''),
        ));

        return array_slice($lines, 0, FarmadocBranchTransferSubmitter::MAX_LINES);
    }

    /**
     * Cuántas casillas marcó el analista (aunque alguna ya no exista en el inventario).
     * Con «selectCurrentPageOnly» Filament siempre manda las llaves marcadas, nunca «todas menos».
     */
    private function markedCount(): int
    {
        return $this->isTrackingDeselectedTableRecords
            ? count($this->getSelectedTableRecords())
            : count(array_unique(array_map('strval', $this->selectedTableRecords)));
    }

    private static function productsLabel(int $count): string
    {
        return $count === 1 ? '1 producto' : $count.' productos';
    }

    private function transferRouteHtml(): HtmlString
    {
        $origin = (string) ($this->currentBranch()['name'] ?? '—');

        return new HtmlString(
            '<div style="display: flex; align-items: center; gap: 12px; padding: 12px 14px; border-radius: 14px; background: rgb(var(--gray-50, 249 250 251)); background: color-mix(in oklab, var(--gray-500) 8%, transparent)">'
            .'<div style="display: flex; flex-direction: column; gap: 2px">'
            .'<span style="font-size: 11px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; opacity: .75">Sale de</span>'
            .'<span style="font-size: 14px; font-weight: 600">'.e($origin).'</span>'
            .'</div>'
            .'<svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="opacity: .5; flex-shrink: 0"><path d="M5 12h14M13 6l6 6-6 6"></path></svg>'
            .'<span style="font-size: 13px; opacity: .8">Elija abajo la sucursal a la que llega</span>'
            .'</div>'
        );
    }

    private function transferProductHtml(mixed $productId): HtmlString
    {
        $row = $this->transferableRow($productId);

        if ($row === null) {
            return new HtmlString('<span style="font-size: 13px; color: var(--danger-600)">Este producto ya no tiene disponible. Quítelo del traslado.</span>');
        }

        $meta = implode(' · ', array_filter([
            filled($row['code'] ?? null) ? 'Cód. '.$row['code'] : null,
            filled($row['active_ingredients'] ?? null) ? (string) $row['active_ingredients'] : null,
        ]));

        return new HtmlString(
            '<div style="display: flex; flex-direction: column; gap: 2px; min-width: 0">'
            .'<span style="font-size: 14px; font-weight: 600">'.e((string) ($row['name'] ?? 'Producto')).'</span>'
            .($meta !== '' ? '<span style="font-size: 12px; opacity: .7">'.e($meta).'</span>' : '')
            .'</div>'
        );
    }

    /**
     * «Quedan N en origen» bajo la cantidad, cuando la cantidad es válida.
     */
    private function remainingHint(mixed $productId, mixed $quantity): ?string
    {
        $row = $this->transferableRow($productId);

        if ($row === null || ! is_numeric($quantity) || (int) $quantity < 1) {
            return null;
        }

        $remaining = (float) ($row['available_quantity'] ?? 0) - (int) $quantity;

        if ($remaining < 0 && ($row['allow_negative_stock'] ?? false) !== true) {
            return null;
        }

        return 'Quedan '.FarmadocMeneGrandeInventory::quantity($remaining).' en origen';
    }

    /**
     * Resumen en vivo al pie del formulario: productos, unidades y destino.
     */
    private function transferSummaryHtml(mixed $lines, mixed $destinationId): HtmlString
    {
        $lines = is_array($lines) ? $lines : [];
        $units = 0;
        $missing = 0;

        foreach ($lines as $line) {
            $quantity = is_array($line) ? ($line['quantity'] ?? null) : null;

            if (is_numeric($quantity) && (int) $quantity >= 1) {
                $units += (int) $quantity;
            } else {
                $missing++;
            }
        }

        $destination = $this->transferDestinationOptions()[(int) $destinationId] ?? null;

        return new HtmlString(
            '<div role="status" style="display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px 16px; padding: 12px 14px; border-radius: 14px; border: 1px solid color-mix(in oklab, var(--gray-500) 20%, transparent); font-variant-numeric: tabular-nums">'
            .'<span style="font-size: 15px"><strong>'.count($lines).'</strong> '.(count($lines) === 1 ? 'producto' : 'productos').'</span>'
            .'<span style="font-size: 15px"><strong>'.number_format($units, 0, ',', '.').'</strong> '.($units === 1 ? 'unidad' : 'unidades').'</span>'
            .'<span style="font-size: 13px; opacity: .8">→ '.e($destination ?? 'Sin destino elegido').'</span>'
            .($missing > 0 ? '<span style="font-size: 13px; font-weight: 500; color: var(--warning-700)">Falta la cantidad de '.self::productsLabel($missing).'</span>' : '')
            .'</div>'
        );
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
                ->body($error.' Corrija lo que indica y vuelva a solicitarlo.')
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

        if ($transfer->status === FarmadocBranchTransfer::STATUS_REJECTED) {
            // La modal queda abierta con lo que escribió, para corregir y volver a solicitar.
            $action->halt();

            return;
        }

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
