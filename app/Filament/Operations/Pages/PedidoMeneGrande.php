<?php

declare(strict_types=1);

namespace App\Filament\Operations\Pages;

use App\Filament\Concerns\SelectsFarmadocBranch;
use App\Filament\Operations\Resources\FarmadocTransferOrders\FarmadocTransferOrderResource;
use App\Models\FarmadocTransferOrder;
use App\Models\User;
use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Services\Farmadoc\FarmadocMeneGrandeOrdersClient;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocManualOrderItems;
use App\Support\Farmadoc\FarmadocMeneGrandeCatalog;
use App\Support\Farmadoc\FarmadocShortageOrdering;
use App\Support\Farmadoc\FarmadocTransferOrderSubmitter;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Nuevo Pedido de Medicamentos: el analista elige la sucursal destino (entre las que Farmadoc habilitó
 * para IntegraCorp) y los productos del catálogo de Las Delicias (con lo disponible allá y lo que hay
 * en la sucursal), y los envía en un solo paso. Farmadoc lo surte con un traslado. Cada sucursal tiene
 * su propio carrito en la sesión: cambiar de sucursal no mezcla ni pierde lo que se estaba armando.
 */
class PedidoMeneGrande extends Page implements HasTable
{
    use InteractsWithTable;
    use SelectsFarmadocBranch;

    private const CART_SESSION_KEY = 'farmadoc.mene-grande.cart';

    private const NOTES_SESSION_KEY = 'farmadoc.mene-grande.notes';

    private const MANUAL_SESSION_KEY = 'farmadoc.mene-grande.manual';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Nuevo Pedido de Medicamentos';

    protected static ?string $slug = 'pedido-mene-grande';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected string $view = 'filament.operations.pages.pedido-mene-grande';

    /**
     * @var array<int, int> product_id → cantidad (solo lo cambian los métodos de la página)
     */
    #[Locked]
    public array $cart = [];

    /**
     * Productos no catalogados, escritos a mano (solo informativos: no van en el traslado).
     *
     * @var list<array{key: string, name: string|null, active_ingredient: string|null, code: string|null, quantity: int, shortage_id: int|null}>
     */
    #[Locked]
    public array $manualItems = [];

    public string $notes = '';

    /**
     * @var array{origin_name: string|null, destination_id: int|null, destination_name: string|null, rows: list<array<string, mixed>>, fetched_at: string|null, stale: bool, error: string|null}|null
     */
    private ?array $catalogSnapshot = null;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $catalogIndex = null;

    public static function canAccess(): bool
    {
        return FarmadocTransferOrderResource::canAccess();
    }

    public function mount(): void
    {
        $this->resolveInitialFarmadocBranch();
        $this->loadCartFromSession();
    }

    public function getSubheading(): string|Htmlable|null
    {
        $branch = $this->currentBranch();

        if ($branch === null) {
            return 'Elija la sucursal a la que va el pedido. Farmadoc lo surte con un traslado desde Las Delicias.';
        }

        return 'Desde '.($this->catalog()['origin_name'] ?? 'Las Delicias').' hacia '.$branch['name']
            .'. Puede pedir productos sin existencia: Farmadoc lo verá al armar el traslado.';
    }

    public function updatedNotes(): void
    {
        $this->notes = mb_substr($this->notes, 0, 1000);

        if (($key = $this->sessionKey(self::NOTES_SESSION_KEY)) !== null) {
            session([$key => $this->notes]);
        }
    }

    public function getBranchName(): ?string
    {
        return $this->currentBranch()['name'] ?? null;
    }

    public function addToCart(int $productId, int $quantity = 1): void
    {
        if ($this->currentBranch() === null) {
            Notification::make()->title('Elija primero la sucursal destino')->warning()->send();

            return;
        }

        if (! isset($this->index()[$productId])) {
            Notification::make()->title('Ese producto ya no está en el catálogo')->body('Actualice el catálogo e intente de nuevo.')->warning()->send();

            return;
        }

        if (! isset($this->cart[$productId]) && count($this->cart) + count($this->manualItems) >= FarmadocMeneGrandeCatalog::MAX_LINES) {
            Notification::make()->title('Pedido lleno')->body('Un pedido puede tener hasta '.FarmadocMeneGrandeCatalog::MAX_LINES.' líneas. Envíe este y haga otro.')->warning()->send();

            return;
        }

        $this->cart[$productId] = min(FarmadocMeneGrandeCatalog::MAX_QUANTITY, ($this->cart[$productId] ?? 0) + max(1, $quantity));
        $this->persistCart();
    }

    public function decrement(int $productId): void
    {
        if (! isset($this->cart[$productId])) {
            return;
        }

        $this->cart[$productId]--;

        if ($this->cart[$productId] < 1) {
            unset($this->cart[$productId]);
            $this->forgetShortageLine('product:'.$productId);
        }

        $this->persistCart();
    }

    public function setQuantity(int $productId, mixed $quantity): void
    {
        if (! isset($this->cart[$productId])) {
            return;
        }

        $clean = FarmadocMeneGrandeCatalog::quantity($quantity);

        if ($clean === null) {
            if ((string) $quantity === '0') {
                unset($this->cart[$productId]);
                $this->forgetShortageLine('product:'.$productId);
                $this->persistCart();

                return;
            }

            Notification::make()->title('Cantidad no válida')->body('Use un número entero entre 1 y '.number_format(FarmadocMeneGrandeCatalog::MAX_QUANTITY, 0, ',', '.').'.')->warning()->send();

            return;
        }

        $this->cart[$productId] = $clean;
        $this->persistCart();
    }

    public function removeFromCart(int $productId): void
    {
        unset($this->cart[$productId]);
        $this->forgetShortageLine('product:'.$productId);
        $this->persistCart();
    }

    public function clearCart(): void
    {
        foreach (array_keys($this->cart) as $productId) {
            $this->forgetShortageLine('product:'.$productId);
        }

        foreach ($this->manualItems as $line) {
            $this->forgetShortageLine('manual:'.$line['key']);
        }

        $this->cart = [];
        $this->manualItems = [];
        $this->persistCart();
    }

    /**
     * Fallas de inventario cargadas en este pedido en armado (se ligan al pedido cuando se envía).
     */
    public function getLoadedShortagesCount(): int
    {
        $branchId = $this->currentBranchId();

        return $branchId !== null ? FarmadocShortageOrdering::loadedCount($branchId) : 0;
    }

    /**
     * La línea venía de una falla de inventario y el analista la quitó: la falla queda libre (bitácora).
     */
    private function forgetShortageLine(string $ref): void
    {
        $branchId = $this->currentBranchId();
        $user = Auth::user();

        if ($branchId !== null && $user instanceof User) {
            FarmadocShortageOrdering::forgetLine($branchId, $ref, $user);
        }
    }

    /**
     * «Agregar medicamento manual»: un producto que no existe en Farmadoc. Nombre, principio activo y
     * código son texto libre; basta con uno. Viaja en el pedido como informativo, no en el traslado.
     */
    public function addManualAction(): Action
    {
        return Action::make('addManual')
            ->label('Agregar medicamento manual')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->size('sm')
            ->disabled(fn (): bool => $this->currentBranch() === null)
            ->modalHeading('Medicamento que no está en Farmadoc')
            ->modalDescription('Escriba lo que tenga a mano: el nombre, el principio activo o el código (al menos uno). Va en el pedido para que Farmadoc lo gestione; no entra en el traslado.')
            ->modalIcon(Heroicon::OutlinedPencilSquare)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Agregar al pedido')
            ->schema([
                TextInput::make('name')
                    ->label('Nombre del medicamento')
                    ->placeholder('Ej.: Amoxicilina 500 mg cápsulas')
                    ->maxLength(FarmadocManualOrderItems::TEXT_MAX)
                    ->requiredWithoutAll(['active_ingredient', 'code'])
                    ->validationMessages(['required_without_all' => 'Escriba al menos el nombre, el principio activo o el código.']),
                TextInput::make('active_ingredient')
                    ->label('Principio activo')
                    ->placeholder('Ej.: Amoxicilina')
                    ->maxLength(FarmadocManualOrderItems::TEXT_MAX),
                TextInput::make('code')
                    ->label('Código')
                    ->placeholder('Código de barras, SKU o el que tenga')
                    ->maxLength(FarmadocManualOrderItems::TEXT_MAX),
                TextInput::make('quantity')
                    ->label('Cantidad')
                    ->integer()
                    ->required()
                    ->minValue(1)
                    ->maxValue(FarmadocMeneGrandeCatalog::MAX_QUANTITY)
                    ->default(1),
            ])
            ->action(function (array $data, Action $action): void {
                if (! $this->addManualItem($data)) {
                    $action->halt();
                }
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function addManualItem(array $data): bool
    {
        if ($this->currentBranch() === null) {
            Notification::make()->title('Elija primero la sucursal destino')->warning()->send();

            return false;
        }

        $line = FarmadocManualOrderItems::line($data);

        if ($line === null) {
            Notification::make()->title('Revise el medicamento')->body('Escriba al menos el nombre, el principio activo o el código, y una cantidad entre 1 y '.number_format(FarmadocMeneGrandeCatalog::MAX_QUANTITY, 0, ',', '.').'.')->warning()->send();

            return false;
        }

        // Si ya lo había escrito igual, se suma la cantidad en vez de repetir la línea.
        foreach ($this->manualItems as $index => $existing) {
            if (FarmadocManualOrderItems::identity($existing) === FarmadocManualOrderItems::identity($line)) {
                $this->manualItems[$index]['quantity'] = min(FarmadocMeneGrandeCatalog::MAX_QUANTITY, $existing['quantity'] + $line['quantity']);
                $this->persistCart();
                Notification::make()->title('Cantidad actualizada')->body(FarmadocManualOrderItems::title($line).' ya estaba en el pedido: se sumó la cantidad.')->success()->send();

                return true;
            }
        }

        if (count($this->cart) + count($this->manualItems) >= FarmadocMeneGrandeCatalog::MAX_LINES) {
            Notification::make()->title('Pedido lleno')->body('Un pedido puede tener hasta '.FarmadocMeneGrandeCatalog::MAX_LINES.' líneas. Envíe este y haga otro.')->warning()->send();

            return false;
        }

        $this->manualItems[] = ['key' => (string) Str::uuid(), ...$line, 'shortage_id' => null];
        $this->persistCart();
        Notification::make()->title('Agregado al pedido')->body(FarmadocManualOrderItems::title($line).' (no catalogado).')->success()->send();

        return true;
    }

    public function setManualQuantity(string $key, mixed $quantity): void
    {
        foreach ($this->manualItems as $index => $line) {
            if ($line['key'] !== $key) {
                continue;
            }

            if ((string) $quantity === '0') {
                $this->removeManual($key);

                return;
            }

            $clean = FarmadocMeneGrandeCatalog::quantity($quantity);

            if ($clean === null) {
                Notification::make()->title('Cantidad no válida')->body('Use un número entero entre 1 y '.number_format(FarmadocMeneGrandeCatalog::MAX_QUANTITY, 0, ',', '.').'.')->warning()->send();

                return;
            }

            $this->manualItems[$index]['quantity'] = $clean;
            $this->persistCart();

            return;
        }
    }

    public function removeManual(string $key): void
    {
        $this->forgetShortageLine('manual:'.$key);
        $this->manualItems = array_values(array_filter($this->manualItems, fn (array $line): bool => $line['key'] !== $key));
        $this->persistCart();
    }

    /**
     * Líneas del carrito para la vista, en el orden en que se agregaron.
     *
     * @return list<array{product_id: int, name: string, code: string, quantity: int, origin_available: float, destination_quantity: float, without_stock: bool, missing: bool}>
     */
    public function getCartLines(): array
    {
        $index = $this->index();
        $lines = [];

        foreach ($this->cart as $productId => $quantity) {
            $row = $index[$productId] ?? null;
            $available = (float) ($row['origin_available'] ?? 0);

            $lines[] = [
                'product_id' => (int) $productId,
                'name' => (string) ($row['name'] ?? 'Producto #'.$productId),
                'code' => (string) ($row['code'] ?? ''),
                'quantity' => (int) $quantity,
                'origin_available' => $available,
                'destination_quantity' => (float) ($row['destination_quantity'] ?? 0),
                'without_stock' => $available + 0.0001 < $quantity,
                'missing' => $row === null,
            ];
        }

        return $lines;
    }

    /**
     * @return array{lines: int, units: int, without_stock: int, manual: int}
     */
    public function getCartSummary(): array
    {
        $lines = $this->getCartLines();

        return [
            'lines' => count($lines) + count($this->manualItems),
            'units' => array_sum(array_column($lines, 'quantity')) + array_sum(array_column($this->manualItems, 'quantity')),
            'without_stock' => count(array_filter($lines, fn (array $line): bool => $line['without_stock'])),
            'manual' => count($this->manualItems),
        ];
    }

    public function manualLabel(array $line): string
    {
        return FarmadocManualOrderItems::label($line);
    }

    public function manualTitle(array $line): string
    {
        return FarmadocManualOrderItems::title($line);
    }

    public function getCatalogNotice(): ?string
    {
        if ($this->currentBranch() === null) {
            return null;
        }

        $snapshot = $this->catalog();

        if ($snapshot['error'] === null) {
            return null;
        }

        return $snapshot['stale']
            ? 'No fue posible actualizar desde Farmadoc ('.$snapshot['error'].'). Se muestra el catálogo consultado '.$this->dateLabel($snapshot['fetched_at']).'.'
            : $snapshot['error'];
    }

    public function formatQuantity(float|int $value): string
    {
        return FarmadocMeneGrandeCatalog::formatQuantity($value);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (?string $search, int|string $page, int|string $recordsPerPage, ?string $sortColumn, ?string $sortDirection, ?array $filters): LengthAwarePaginator {
                $paginator = FarmadocMeneGrandeCatalog::paginate(
                    $this->catalog()['rows'],
                    $filters,
                    $this->cart,
                    $search,
                    (int) $page,
                    is_numeric($recordsPerPage) ? (int) $recordsPerPage : 25,
                    $sortColumn,
                    $sortDirection,
                );

                return $paginator->setCollection(collect($paginator->items())->map(fn (array $row): array => [
                    ...$row,
                    'cart_quantity' => $this->cart[$row['product_id']] ?? 0,
                ]));
            })
            ->heading('Catálogo de Las Delicias')
            ->searchable()
            ->searchDebounce('300ms')
            ->searchPlaceholder('Buscar producto, código o principio activo…')
            ->paginated(FarmadocMeneGrandeCatalog::PER_PAGE_OPTIONS)
            ->defaultPaginationPageOption(25)
            ->defaultSort('name')
            ->deferFilters(false)
            ->persistFiltersInSession()
            ->recordClasses(fn (array $record): ?string => isset($this->cart[$record['product_id']]) ? 'fi-mg-row-in-cart' : null)
            ->emptyStateHeading(fn (): string => match (true) {
                $this->currentBranch() === null => 'Elija la sucursal destino',
                $this->catalog()['error'] !== null && $this->catalog()['rows'] === [] => 'No se pudo cargar el catálogo',
                default => 'Sin productos',
            })
            ->emptyStateDescription(fn (): string => match (true) {
                $this->currentBranch() === null => 'Arriba, en «Sucursal destino», elija a dónde va el pedido para ver el catálogo.',
                $this->catalog()['error'] !== null && $this->catalog()['rows'] === [] => $this->catalog()['error'].' Pulse «Actualizar catálogo».',
                default => 'Ningún producto coincide con la búsqueda o los filtros.',
            })
            ->emptyStateIcon(Heroicon::OutlinedBeaker)
            ->filters([
                Filter::make('with_stock')->label('Solo con existencia en Las Delicias')->toggle(),
                Filter::make('in_cart')->label('Solo los del pedido')->toggle(),
                SelectFilter::make('category')
                    ->label('Categoría')
                    ->options(fn (): array => FarmadocMeneGrandeCatalog::categoryOptions($this->catalog()['rows']))
                    ->searchable()
                    ->native(false),
            ], layout: FiltersLayout::AboveContentCollapsible)
            ->columns([
                TextColumn::make('name')
                    ->label('Producto')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (array $record): ?string => $this->detailsLine($record))
                    ->wrap()
                    ->sortable(),
                TextColumn::make('code')
                    ->label('Código')
                    ->fontFamily(FontFamily::Mono)
                    ->copyable()
                    ->copyMessage('Código copiado')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('origin_available')
                    ->label('Las Delicias')
                    ->formatStateUsing(fn (mixed $state): string => (float) $state > 0 ? FarmadocMeneGrandeCatalog::formatQuantity($state) : 'Sin existencia')
                    ->badge()
                    ->color(fn (mixed $state): string => (float) $state > 0 ? 'success' : 'danger')
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('destination_quantity')
                    ->label(fn (): string => 'En '.($this->getBranchName() ?? 'la sucursal'))
                    ->formatStateUsing(fn (mixed $state): string => FarmadocMeneGrandeCatalog::formatQuantity($state))
                    ->alignEnd()
                    ->sortable(),
                ViewColumn::make('cart_quantity')
                    ->label('Pedido')
                    ->view('filament.operations.columns.mene-grande-cart-stepper')
                    ->alignCenter()
                    ->width('10rem'),
            ]);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('orders')
                ->label('Mis pedidos')
                ->icon(Heroicon::OutlinedClipboardDocumentList)
                ->color('gray')
                ->url(FarmadocTransferOrderResource::getUrl()),
            Action::make('refreshCatalog')
                ->label('Actualizar catálogo')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->disabled(fn (): bool => $this->currentBranch() === null)
                ->action(function (): void {
                    $branchId = $this->currentBranchId();

                    if ($branchId === null) {
                        return;
                    }

                    $key = 'farmadoc-mg-catalog-refresh:'.Auth::id();

                    if (! Cache::add($key, true, 15)) {
                        Notification::make()->title('Espere unos segundos')->body('El catálogo se acaba de actualizar.')->warning()->send();

                        return;
                    }

                    $this->catalogSnapshot = app(FarmadocMeneGrandeOrdersClient::class)->catalog($branchId, refresh: true);
                    $this->catalogIndex = null;
                    $this->flushCachedTableRecords();

                    $this->catalogSnapshot['error'] === null
                        ? Notification::make()->title('Catálogo actualizado')->success()->send()
                        : Notification::make()->title('No se pudo actualizar')->body($this->catalogSnapshot['error'])->danger()->send();
                }),
        ];
    }

    public function sendAction(): Action
    {
        return Action::make('send')
            ->label(fn (): string => 'Revisar y enviar ('.(count($this->cart) + count($this->manualItems)).')')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('warning')
            ->disabled(fn (): bool => ($this->cart === [] && $this->manualItems === []) || $this->currentBranch() === null)
            ->modalHeading('Enviar pedido a Farmadoc')
            ->modalDescription(fn (): string => 'Destino: '.($this->getBranchName() ?? '—').'. Farmadoc lo surte con un traslado desde Las Delicias.')
            ->modalIcon(Heroicon::OutlinedPaperAirplane)
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalContent(fn () => view('filament.operations.pages.partials.mene-grande-order-review', [
                'lines' => $this->getCartLines(),
                'manualLines' => $this->manualItems,
                'summary' => $this->getCartSummary(),
                'page' => $this,
            ]))
            ->fillForm(fn (): array => ['notes' => $this->notes])
            ->schema([
                Textarea::make('notes')
                    ->label('Nota para Farmadoc (opcional)')
                    ->placeholder('Ej.: urgente para el operativo del viernes')
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->modalSubmitActionLabel('Enviar pedido')
            ->action(function (array $data): void {
                $this->submit((string) ($data['notes'] ?? ''));
            });
    }

    private function submit(string $notes): void
    {
        abort_unless(static::canAccess(), 403);

        $user = Auth::user();

        if (! $user instanceof User) {
            return;
        }

        // La sucursal se vuelve a confirmar con Farmadoc justo antes de guardar: si el administrador la
        // quitó de la clave, no se crea un pedido que Farmadoc va a rechazar.
        $branch = app(FarmadocBranchesClient::class)->find($this->branch, FarmadocVisibleBranches::PURPOSE_ORDERS, refresh: true);

        if ($branch === null) {
            $this->farmadocCurrentBranch = null;

            Notification::make()
                ->title('La sucursal ya no está disponible')
                ->body('Farmadoc ya no permite pedidos de IntegraCorp para esa sucursal. Elija otra o avísele al administrador de Farmadoc. Su pedido sigue en el carrito.')
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        if ($this->catalog()['destination_id'] !== $branch['id']) {
            Notification::make()->title('El catálogo no corresponde a la sucursal')->body('Pulse «Actualizar catálogo» y revise el pedido.')->warning()->send();

            return;
        }

        $lock = Cache::lock('farmadoc-mg-order-submit:'.$user->getKey(), 60);

        if (! $lock->get()) {
            Notification::make()->title('Ya se está enviando un pedido')->body('Espere unos segundos.')->warning()->send();

            return;
        }

        try {
            $order = FarmadocTransferOrderSubmitter::create(
                $this->cart,
                $this->index(),
                $notes,
                $user,
                $branch,
                array_map(fn (array $line): array => array_diff_key($line, ['key' => true, 'shortage_id' => true]), $this->manualItems),
            );
        } catch (FarmadocException $exception) {
            Notification::make()->title('No se pudo crear el pedido')->body($exception->getMessage())->danger()->persistent()->send();
            $lock->release();

            return;
        }

        // Las fallas de inventario cargadas en este pedido quedan ligadas a él (y en su bitácora).
        FarmadocShortageOrdering::linkSubmitted($order, (int) $branch['id'], $this->cart, $this->manualItems, $user);

        // Ya quedó guardado: el carrito se vacía aunque el envío falle (se reintenta desde el pedido).
        $this->cart = [];
        $this->manualItems = [];
        $this->notes = '';
        $this->persistCart();

        if (($notesKey = $this->sessionKey(self::NOTES_SESSION_KEY)) !== null) {
            session()->forget($notesKey);
        }

        try {
            $error = FarmadocTransferOrderSubmitter::send($order, app(FarmadocMeneGrandeOrdersClient::class));
        } finally {
            $lock->release();
        }

        $order->refresh();

        if ($error === null) {
            Notification::make()
                ->title('Pedido '.$order->order_number.' enviado')
                ->body($order->items_without_stock > 0
                    ? $order->items_without_stock.' producto(s) sin existencia suficiente en Las Delicias: Farmadoc ya fue avisado.'
                    : 'Farmadoc ya lo recibió y armará el traslado.')
                ->success()
                ->send();
        } else {
            Notification::make()
                ->title($order->status === FarmadocTransferOrder::STATUS_REJECTED ? 'Farmadoc no aceptó el pedido' : 'Pedido guardado, falta confirmar el envío')
                ->body($error.($order->status === FarmadocTransferOrder::STATUS_SENDING ? ' Pulse «Reintentar envío» en el pedido: no se duplica.' : ''))
                ->danger()
                ->persistent()
                ->send();
        }

        $this->redirect(FarmadocTransferOrderResource::getUrl('view', ['record' => $order]));
    }

    /**
     * @param  array<mixed>  $cart
     * @return array<int, int>
     */
    private function sanitizedCart(array $cart): array
    {
        $clean = [];

        foreach ($cart as $productId => $quantity) {
            $quantity = FarmadocMeneGrandeCatalog::quantity($quantity);

            if (is_int($productId) && $productId > 0 && $quantity !== null && count($clean) < FarmadocMeneGrandeCatalog::MAX_LINES) {
                $clean[$productId] = $quantity;
            }
        }

        return $clean;
    }

    /**
     * @param  array<mixed>  $lines
     * @return list<array{key: string, name: string|null, active_ingredient: string|null, code: string|null, quantity: int}>
     */
    private function sanitizedManual(array $lines): array
    {
        $clean = [];

        foreach ($lines as $line) {
            if (! is_array($line) || ! is_string($line['key'] ?? null) || preg_match('/^[0-9a-f-]{36}$/', $line['key']) !== 1) {
                continue;
            }

            if (($valid = FarmadocManualOrderItems::line($line)) !== null && count($clean) < FarmadocMeneGrandeCatalog::MAX_LINES) {
                $shortageId = FarmadocVisibleBranches::positiveInt($line['shortage_id'] ?? null);
                $clean[] = ['key' => $line['key'], ...$valid, 'shortage_id' => $shortageId];
            }
        }

        return $clean;
    }

    private function persistCart(): void
    {
        $this->cart = $this->sanitizedCart($this->cart);
        $this->manualItems = $this->sanitizedManual($this->manualItems);

        if (($key = $this->sessionKey(self::CART_SESSION_KEY)) !== null) {
            session([$key => $this->cart]);
        }

        if (($manualKey = $this->sessionKey(self::MANUAL_SESSION_KEY)) !== null) {
            session([$manualKey => $this->manualItems]);
        }

        $this->flushCachedTableRecords();
    }

    protected function farmadocBranchPurpose(): string
    {
        return FarmadocVisibleBranches::PURPOSE_ORDERS;
    }

    protected function farmadocBranchChanged(): void
    {
        $this->catalogSnapshot = null;
        $this->catalogIndex = null;
        $this->loadCartFromSession();
        $this->resetPage();
        $this->flushCachedTableRecords();
    }

    /**
     * Carrito y nota de la sucursal elegida (cada sucursal guarda los suyos).
     */
    private function loadCartFromSession(): void
    {
        $cartKey = $this->sessionKey(self::CART_SESSION_KEY);
        $notesKey = $this->sessionKey(self::NOTES_SESSION_KEY);
        $manualKey = $this->sessionKey(self::MANUAL_SESSION_KEY);
        $saved = $cartKey !== null ? session($cartKey) : null;
        $savedManual = $manualKey !== null ? session($manualKey) : null;

        $this->cart = is_array($saved) ? $this->sanitizedCart($saved) : [];
        $this->manualItems = is_array($savedManual) ? $this->sanitizedManual($savedManual) : [];
        $this->notes = $notesKey !== null ? mb_substr((string) session($notesKey, ''), 0, 1000) : '';
    }

    private function sessionKey(string $base): ?string
    {
        $branchId = $this->currentBranchId();

        return $branchId !== null ? $base.'.'.$branchId : null;
    }

    /**
     * @return array{origin_name: string|null, destination_id: int|null, destination_name: string|null, rows: list<array<string, mixed>>, fetched_at: string|null, stale: bool, error: string|null}
     */
    private function catalog(): array
    {
        $branchId = $this->currentBranchId();

        if ($branchId === null) {
            return ['origin_name' => null, 'destination_id' => null, 'destination_name' => null, 'rows' => [], 'fetched_at' => null, 'stale' => false, 'error' => null];
        }

        return $this->catalogSnapshot ??= app(FarmadocMeneGrandeOrdersClient::class)->catalog($branchId);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function index(): array
    {
        return $this->catalogIndex ??= FarmadocMeneGrandeCatalog::indexByProduct($this->catalog()['rows']);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function detailsLine(array $record): ?string
    {
        $parts = array_filter([
            $record['category'] ?? null,
            $record['presentation_type'] ?? null,
            $record['concentration'] ?? null,
            ($record['requires_prescription'] ?? false) ? 'Récipe' : null,
            ($record['is_controlled_substance'] ?? false) ? 'Controlado' : null,
        ], fn (mixed $value): bool => is_string($value) && $value !== '');

        return $parts === [] ? null : implode(' · ', $parts);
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
