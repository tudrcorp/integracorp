<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocTransferOrders\Pages;

use App\Filament\Operations\Pages\PedidoMeneGrande;
use App\Filament\Operations\Resources\FarmadocTransferOrders\FarmadocTransferOrderResource;
use App\Models\FarmadocTransferOrder;
use App\Models\User;
use App\Services\Farmadoc\FarmadocMeneGrandeOrdersClient;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocTransferOrderDocument;
use App\Support\Farmadoc\FarmadocTransferOrderSubmitter;
use App\Support\Farmadoc\FarmadocTransferOrderSync;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Locked;

/**
 * Detalle de un pedido de MENE GRANDE: lo pedido contra lo que viene en el traslado y la decisión
 * del analista (aprobar o reportar una diferencia). La aprobación se hace sobre la huella de las
 * líneas que el analista está viendo: si Farmadoc cambió el traslado entre medio, se rechaza.
 */
class ViewFarmadocTransferOrder extends ViewRecord
{
    protected static string $resource = FarmadocTransferOrderResource::class;

    /** Huella de las líneas que el analista tiene en pantalla. */
    #[Locked]
    public ?string $reviewedFingerprint = null;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->syncNow(force: true, quiet: true);
    }

    public function getTitle(): string|Htmlable
    {
        return 'Pedido '.$this->order()->order_number;
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->order()->nextStep();
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->approveAction(),
            $this->differenceAction(),
            Action::make('retrySend')
                ->label('Reintentar envío')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('warning')
                ->visible(fn (): bool => $this->order()->status === FarmadocTransferOrder::STATUS_SENDING)
                ->action(function (): void {
                    $this->ensureCanManage();
                    $error = FarmadocTransferOrderSubmitter::send($this->order(), app(FarmadocMeneGrandeOrdersClient::class));
                    $this->reload();

                    $error === null
                        ? Notification::make()->title('Pedido enviado')->body('Farmadoc ya lo recibió.')->success()->send()
                        : Notification::make()->title('No se pudo enviar')->body($error)->danger()->send();
                }),
            Action::make('refreshStatus')
                ->label('Actualizar')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->visible(fn (): bool => ! in_array($this->order()->status, [FarmadocTransferOrder::STATUS_SENDING, FarmadocTransferOrder::STATUS_REJECTED], true))
                ->action(function (): void {
                    if (! Cache::add('farmadoc-transfer-order-refresh:'.Auth::id().':'.$this->order()->getKey(), true, 10)) {
                        Notification::make()->title('Espere unos segundos')->warning()->send();

                        return;
                    }

                    $this->syncNow(force: true, quiet: false);
                }),
            $this->documentAction(FarmadocTransferOrder::DOCUMENT_DELIVERY),
            $this->documentAction(FarmadocTransferOrder::DOCUMENT_RECEIPT),
            Action::make('newOrder')
                ->label('Nuevo pedido')
                ->icon(Heroicon::OutlinedShoppingCart)
                ->color('gray')
                ->visible(fn (): bool => PedidoMeneGrande::canAccess())
                ->url(fn (): string => PedidoMeneGrande::getUrl()),
        ];
    }

    private function approveAction(): Action
    {
        return Action::make('approveTransfer')
            ->label('Aprobar traslado')
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->visible(fn (): bool => $this->order()->canBeReviewed())
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedCheckBadge)
            ->modalHeading('Aprobar el traslado')
            ->modalDescription(function (): string {
                $lines = $this->order()->transfer_lines ?? [];
                $unavailable = count(array_filter($lines, fn (array $line): bool => $line['status'] === 'no-disponible'));
                $partial = count(array_filter($lines, fn (array $line): bool => $line['status'] === 'parcial'));

                return 'Confirma que lo recibido en '.$this->order()->destinationLabel().' es exactamente lo que trae el traslado '.$this->order()->transfer_code.'. '
                    .($unavailable + $partial > 0 ? 'Ojo: '.($partial > 0 ? $partial.' línea(s) llegan parciales' : '').($partial > 0 && $unavailable > 0 ? ' y ' : '').($unavailable > 0 ? $unavailable.' no están disponibles' : '').'. ' : '')
                    .'Al aprobar, Farmadoc mueve el inventario a '.$this->order()->destinationLabel().'. No se puede deshacer.';
            })
            ->modalSubmitActionLabel('Sí, aprobar')
            ->action(function (): void {
                $this->ensureCanManage();
                $order = $this->order();
                $user = Auth::user();

                if (! $user instanceof User || ! $order->canBeReviewed() || $this->reviewedFingerprint === null) {
                    return;
                }

                if ($order->transfer_fingerprint !== $this->reviewedFingerprint) {
                    $this->changedNotice();

                    return;
                }

                $lock = Cache::lock('farmadoc-transfer-order-review:'.$order->getKey(), 60);

                if (! $lock->get()) {
                    Notification::make()->title('Ya se está procesando')->body('Espere unos segundos.')->warning()->send();

                    return;
                }

                try {
                    $data = app(FarmadocMeneGrandeOrdersClient::class)->approve($order->order_number, $this->reviewedFingerprint, (string) ($user->name ?: $user->email));
                    FarmadocTransferOrderSync::apply($order, $data);
                    $order->forceFill([
                        'approved_at' => $order->approved_at ?? now(),
                        'approved_by_user_id' => $order->approved_by_user_id ?? $user->getKey(),
                        'approved_by_name' => $order->approved_by_name ?? mb_substr((string) ($user->name ?: $user->email), 0, 255),
                    ])->save();
                } catch (FarmadocException $exception) {
                    $this->handleRemoteError($exception, 'No se pudo aprobar');

                    return;
                } finally {
                    $lock->release();
                }

                $this->reload();

                Notification::make()
                    ->title('Traslado aprobado')
                    ->body('Farmadoc ya movió el inventario a '.$this->order()->destinationLabel().' y emitió la nota de recibido'.(($receipt = $this->order()->activeDocument(FarmadocTransferOrder::DOCUMENT_RECEIPT)) !== null ? ' '.$receipt['number'] : '').'. Puede imprimirla desde «Nota de recibido».')
                    ->success()
                    ->send();
            });
    }

    /**
     * Abre en otra pestaña la nota vigente (entrega o recibido) emitida por Farmadoc.
     */
    private function documentAction(string $type): Action
    {
        return Action::make($type === FarmadocTransferOrder::DOCUMENT_RECEIPT ? 'receiptNote' : 'deliveryNote')
            ->label(FarmadocTransferOrderDocument::title($type))
            ->icon($type === FarmadocTransferOrder::DOCUMENT_RECEIPT ? Heroicon::OutlinedDocumentCheck : Heroicon::OutlinedTruck)
            ->color('gray')
            ->tooltip(fn (): ?string => $this->order()->activeDocument($type)['number'] ?? null)
            ->visible(fn (): bool => $this->order()->activeDocument($type) !== null)
            ->url(fn (): ?string => ($document = $this->order()->activeDocument($type)) !== null
                ? route('operations.farmadoc-transfer-orders.document', ['farmadocTransferOrder' => $this->order()->getKey(), 'number' => $document['number']])
                : null)
            ->openUrlInNewTab();
    }

    private function differenceAction(): Action
    {
        return Action::make('reportDifference')
            ->label('Reportar diferencia')
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->color('danger')
            ->visible(fn (): bool => $this->order()->canBeReviewed())
            ->modalHeading('Reportar una diferencia')
            ->modalDescription('El traslado no se completa. Farmadoc verá su nota, corregirá el traslado y usted lo vuelve a validar.')
            ->schema([
                Textarea::make('note')
                    ->label('¿Qué no coincide?')
                    ->placeholder('Ej.: llegaron 8 cajas de Acetaminofén, no 10; falta el Ibuprofeno.')
                    ->rows(3)
                    ->required()
                    ->minLength(5)
                    ->maxLength(1000),
            ])
            ->modalSubmitActionLabel('Enviar a Farmadoc')
            ->action(function (array $data): void {
                $this->ensureCanManage();
                $order = $this->order();
                $user = Auth::user();

                if (! $user instanceof User || ! $order->canBeReviewed() || $this->reviewedFingerprint === null) {
                    return;
                }

                if ($order->transfer_fingerprint !== $this->reviewedFingerprint) {
                    $this->changedNotice();

                    return;
                }

                try {
                    FarmadocTransferOrderSync::apply($order, app(FarmadocMeneGrandeOrdersClient::class)->reportDifference(
                        $order->order_number,
                        $this->reviewedFingerprint,
                        trim((string) $data['note']),
                        (string) ($user->name ?: $user->email),
                    ));
                } catch (FarmadocException $exception) {
                    $this->handleRemoteError($exception, 'No se pudo reportar la diferencia');

                    return;
                }

                $this->reload();

                Notification::make()->title('Diferencia enviada a Farmadoc')->body('Cuando corrijan el traslado, el pedido vuelve a «Por validar».')->success()->send();
            });
    }

    private function syncNow(bool $force, bool $quiet): void
    {
        $error = FarmadocTransferOrderSync::refresh($this->order(), app(FarmadocMeneGrandeOrdersClient::class), $force);
        $this->reload();

        if ($quiet) {
            return;
        }

        $error === null
            ? Notification::make()->title('Estado actualizado')->success()->send()
            : Notification::make()->title('No se pudo actualizar')->body($error)->danger()->send();
    }

    private function handleRemoteError(FarmadocException $exception, string $title): void
    {
        if ($exception->remoteData !== null) {
            try {
                FarmadocTransferOrderSync::apply($this->order(), $exception->remoteData);
            } catch (FarmadocException) {
                // Datos de otro pedido: se ignoran; el próximo «Actualizar» trae el estado correcto.
            }
        }

        $this->reload();

        Notification::make()->title($title)->body($exception->getMessage())->danger()->persistent()->send();
    }

    private function changedNotice(): void
    {
        $this->reload();

        Notification::make()
            ->title('El traslado cambió')
            ->body('Farmadoc modificó el traslado desde que lo abrió. Revise las líneas otra vez antes de decidir.')
            ->warning()
            ->persistent()
            ->send();
    }

    private function reload(): void
    {
        $this->record = $this->order()->fresh() ?? $this->order();
        $this->reviewedFingerprint = $this->order()->transfer_fingerprint;
    }

    private function ensureCanManage(): void
    {
        abort_unless(FarmadocTransferOrderResource::canAccess(), 403);
    }

    private function order(): FarmadocTransferOrder
    {
        /** @var FarmadocTransferOrder */
        return $this->getRecord();
    }
}
