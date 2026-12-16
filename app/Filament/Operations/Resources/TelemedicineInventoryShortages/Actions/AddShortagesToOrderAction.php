<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\TelemedicineInventoryShortages\Actions;

use App\Filament\Operations\Pages\PedidoMeneGrande;
use App\Filament\Operations\Resources\FarmadocTransferOrders\FarmadocTransferOrderResource;
use App\Models\FarmadocTransferOrder;
use App\Models\TelemedicineInventoryShortage;
use App\Models\User;
use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Services\Farmadoc\FarmadocMeneGrandeOrdersClient;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocMeneGrandeCatalog;
use App\Support\Farmadoc\FarmadocShortageOrdering;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * «Agregar a pedido»: una o varias fallas revisadas (y sin pedido) van a un Pedido de Medicamentos de
 * su sucursal: a uno «Pendiente» que Farmadoc aún no trasladó, o a uno nuevo (se cargan en el carrito
 * de «Nuevo Pedido de Medicamentos» para revisar y enviar). Ver {@see FarmadocShortageOrdering}.
 */
final class AddShortagesToOrderAction
{
    private const DESTINATION_EXISTING = 'existing';

    private const DESTINATION_NEW = 'new';

    public static function canOrder(): bool
    {
        return InventoryShortageActions::canReview() && FarmadocTransferOrderResource::canAccess();
    }

    public static function make(): Action
    {
        return self::configure(Action::make('add_inventory_shortage_to_order'))
            ->visible(fn (TelemedicineInventoryShortage $record): bool => $record->canBeOrdered() && self::canOrder())
            ->modalHeading(fn (TelemedicineInventoryShortage $record): string => 'Agregar a un pedido: '.$record->medicine)
            ->fillForm(fn (TelemedicineInventoryShortage $record): array => self::defaults(collect([$record])))
            ->schema(fn (TelemedicineInventoryShortage $record): array => self::schema(collect([$record])))
            ->action(function (TelemedicineInventoryShortage $record, array $data, Action $action, mixed $livewire): void {
                self::run(collect([$record]), $data, $action, $livewire);
            });
    }

    public static function makeBulk(): BulkAction
    {
        return self::configure(BulkAction::make('add_inventory_shortages_to_order'))
            ->visible(fn (): bool => self::canOrder())
            ->modalHeading(fn (Collection $records): string => 'Agregar a un pedido: '.self::countLabel(FarmadocShortageOrdering::eligible($records)->count()))
            ->fillForm(fn (Collection $records): array => self::defaults(FarmadocShortageOrdering::eligible($records)))
            ->schema(fn (Collection $records): array => self::schema(FarmadocShortageOrdering::eligible($records), $records->count()))
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data, BulkAction $action, mixed $livewire): void {
                self::run(FarmadocShortageOrdering::eligible($records), $data, $action, $livewire);
            });
    }

    /**
     * @template T of Action
     *
     * @param  T  $action
     * @return T
     */
    private static function configure(Action $action): Action
    {
        return $action
            ->label('Agregar a pedido')
            ->icon(Heroicon::OutlinedShoppingCart)
            ->color('primary')
            ->modalIcon(Heroicon::OutlinedShoppingCart)
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitActionLabel('Continuar');
    }

    /**
     * @param  Collection<int, TelemedicineInventoryShortage>  $shortages
     * @return array<string, mixed>
     */
    private static function defaults(Collection $shortages): array
    {
        $branch = FarmadocShortageOrdering::safeBranch($shortages);
        $pending = FarmadocShortageOrdering::pendingOrderOptions($branch);

        return [
            'branch_id' => $branch,
            'destination' => $pending !== [] ? self::DESTINATION_EXISTING : self::DESTINATION_NEW,
            'order_id' => count($pending) === 1 ? array_key_first($pending) : null,
            'lines' => $shortages->map(fn (TelemedicineInventoryShortage $shortage): array => [
                'shortage_id' => (int) $shortage->getKey(),
                'medicine' => (string) $shortage->medicine,
                'kind' => $shortage->farmadoc_product_id !== null ? 'Producto de Farmadoc' : 'No catalogado',
                'quantity' => FarmadocShortageOrdering::suggestedQuantity($shortage),
            ])->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, TelemedicineInventoryShortage>  $shortages
     * @return array<int, mixed>
     */
    private static function schema(Collection $shortages, ?int $selected = null): array
    {
        $fixedBranch = FarmadocShortageOrdering::safeBranch($shortages);
        $mixed = FarmadocShortageOrdering::hasMixedBranches($shortages);
        $branchOf = fn (Get $get): ?int => $fixedBranch ?? FarmadocVisibleBranches::positiveInt($get('branch_id'));

        return [
            Placeholder::make('summary')
                ->hiddenLabel()
                ->content(fn (): HtmlString => new HtmlString(e(self::summary($shortages, $selected, $mixed)))),
            Select::make('branch_id')
                ->label('Sucursal destino')
                ->helperText('Estas fallas no tienen sucursal de Farmadoc: elija a qué sucursal va el pedido.')
                ->options(fn (): array => self::branchOptions())
                ->native(false)
                ->live()
                ->required(fn (): bool => $fixedBranch === null)
                ->visible(fn (): bool => $fixedBranch === null && ! $mixed && $shortages->isNotEmpty()),
            ToggleButtons::make('destination')
                ->label('¿A qué pedido?')
                ->options([
                    self::DESTINATION_EXISTING => 'A un pedido pendiente',
                    self::DESTINATION_NEW => 'A un pedido nuevo',
                ])
                ->icons([
                    self::DESTINATION_EXISTING => Heroicon::OutlinedClipboardDocumentList,
                    self::DESTINATION_NEW => Heroicon::OutlinedPlusCircle,
                ])
                ->inline()
                ->required()
                ->live()
                ->disableOptionWhen(fn (string $value, Get $get): bool => $value === self::DESTINATION_EXISTING && FarmadocShortageOrdering::pendingOrderOptions($branchOf($get)) === [])
                ->helperText(fn (Get $get): string => $get('destination') === self::DESTINATION_NEW
                    ? 'Se cargan en «Nuevo Pedido de Medicamentos» de la sucursal: allí revisa y envía con un clic.'
                    : (FarmadocShortageOrdering::pendingOrderOptions($branchOf($get)) === []
                        ? 'No hay pedidos pendientes de esa sucursal que acepten productos: cree uno nuevo.'
                        : 'Solo aparecen los pedidos «Pendiente» en los que Farmadoc aún no creó el traslado.'))
                ->visible(fn (): bool => $shortages->isNotEmpty() && ! $mixed),
            Select::make('order_id')
                ->label('Pedido pendiente')
                ->options(fn (Get $get): array => FarmadocShortageOrdering::pendingOrderOptions($branchOf($get)))
                ->native(false)
                ->required(fn (Get $get): bool => $get('destination') === self::DESTINATION_EXISTING)
                ->visible(fn (Get $get): bool => $get('destination') === self::DESTINATION_EXISTING && ! $mixed && $shortages->isNotEmpty()),
            Repeater::make('lines')
                ->label('Cantidades')
                ->helperText('Sugerida: la cantidad recetada. Las que no tienen producto en Farmadoc van como «no catalogado» con el nombre del medicamento.')
                ->addable(false)
                ->deletable(false)
                ->reorderable(false)
                ->table([
                    TableColumn::make('Medicamento'),
                    TableColumn::make('Va como')->width('11rem'),
                    TableColumn::make('Cantidad')->width('8rem')->markAsRequired(),
                ])
                ->schema([
                    Hidden::make('shortage_id'),
                    TextInput::make('medicine')->disabled()->dehydrated(false),
                    TextInput::make('kind')->disabled()->dehydrated(false),
                    TextInput::make('quantity')
                        ->integer()
                        ->required()
                        ->minValue(1)
                        ->maxValue(FarmadocMeneGrandeCatalog::MAX_QUANTITY),
                ])
                ->visible(fn (): bool => $shortages->isNotEmpty() && ! $mixed),
        ];
    }

    /**
     * @param  Collection<int, TelemedicineInventoryShortage>  $shortages
     * @param  array<string, mixed>  $data
     */
    private static function run(Collection $shortages, array $data, Action $action, mixed $livewire): void
    {
        $user = Auth::user();

        if (! self::canOrder() || ! $user instanceof User) {
            Notification::make()->title('Sin permiso')->body('No tiene permiso para agregar fallas a un pedido.')->danger()->send();
            $action->halt();
        }

        if ($shortages->isEmpty()) {
            Notification::make()->title('Nada que agregar')->body('Solo se agregan fallas revisadas que aún no están en un pedido.')->warning()->send();
            $action->halt();
        }

        $quantities = collect((array) ($data['lines'] ?? []))
            ->filter(fn (mixed $line): bool => is_array($line) && isset($line['shortage_id']))
            ->mapWithKeys(fn (array $line): array => [(int) $line['shortage_id'] => $line['quantity'] ?? null])
            ->all();

        try {
            $branchId = FarmadocShortageOrdering::branchFor($shortages, FarmadocVisibleBranches::positiveInt($data['branch_id'] ?? null));

            if ($branchId === null) {
                throw new FarmadocException('Elija la sucursal destino del pedido.');
            }

            if (($data['destination'] ?? null) === self::DESTINATION_EXISTING) {
                $order = FarmadocTransferOrder::query()->find((int) ($data['order_id'] ?? 0));

                if (! $order instanceof FarmadocTransferOrder) {
                    throw new FarmadocException('Elija el pedido pendiente.');
                }

                $result = FarmadocShortageOrdering::appendToOrder($order, $shortages, $quantities, $user, app(FarmadocMeneGrandeOrdersClient::class));

                Notification::make()
                    ->title($result['duplicate'] ? 'Ya estaban en el pedido '.$order->order_number : self::countLabel($shortages->count()).' en el pedido '.$order->order_number)
                    ->body('Farmadoc ya las tiene en el pedido para '.$order->destinationLabel().'. Quedó en la bitácora de cada falla.')
                    ->success()
                    ->actions([
                        Action::make('viewOrder')->label('Ver pedido')->url(FarmadocTransferOrderResource::getUrl('view', ['record' => $order])),
                    ])
                    ->send();

                return;
            }

            if (FarmadocVisibleBranches::positiveInt($data['branch_id'] ?? null) === null && app(FarmadocBranchesClient::class)->find($branchId, FarmadocVisibleBranches::PURPOSE_ORDERS) === null) {
                throw new FarmadocException('Farmadoc no permite pedidos de IntegraCorp para la sucursal de estas fallas.');
            }

            $loaded = FarmadocShortageOrdering::loadIntoCart($branchId, $shortages, $quantities, $user);

            Notification::make()
                ->title(self::countLabel($loaded).' en el pedido nuevo')
                ->body('Revise y pulse «Revisar y enviar». Quedan ligadas al pedido cuando lo envíe.')
                ->success()
                ->send();

            $livewire->redirect(PedidoMeneGrande::getUrl(['sucursal' => $branchId]));
        } catch (FarmadocException $exception) {
            Notification::make()->title('No se agregaron')->body($exception->getMessage())->danger()->persistent()->send();
            $action->halt();
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->title('No se agregaron')->body('Ocurrió un error inesperado. No se cambió nada; intente de nuevo.')->danger()->persistent()->send();
            $action->halt();
        }
    }

    /**
     * @return array<int, string>
     */
    private static function branchOptions(): array
    {
        try {
            return FarmadocVisibleBranches::options(app(FarmadocBranchesClient::class)->list()['branches'], FarmadocVisibleBranches::PURPOSE_ORDERS);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  Collection<int, TelemedicineInventoryShortage>  $shortages
     */
    private static function summary(Collection $shortages, ?int $selected, bool $mixed): string
    {
        if ($shortages->isEmpty()) {
            return 'Ninguna de las seleccionadas se puede agregar: solo van las revisadas que aún no están en un pedido.';
        }

        if ($mixed) {
            return 'Las fallas seleccionadas son de sucursales distintas. Un pedido va a una sola sucursal: filtre por almacén y selecciónelas por sucursal.';
        }

        $warehouse = $shortages->pluck('warehouse')->filter()->first();
        $skipped = $selected !== null ? $selected - $shortages->count() : 0;

        return self::countLabel($shortages->count())
            .($warehouse !== null ? ' de '.$warehouse : '').'.'
            .($skipped > 0 ? ' Se omiten '.$skipped.' que no están revisadas o ya están en un pedido.' : '');
    }

    private static function countLabel(int $count): string
    {
        return $count === 1 ? '1 falla' : $count.' fallas';
    }
}
