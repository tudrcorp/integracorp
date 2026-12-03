<?php

declare(strict_types=1);

namespace App\Filament\Business\Actions;

use App\Filament\Forms\Components\OtpBoxesInput;
use App\Models\Affiliate;
use App\Models\AffiliateCorporate;
use App\Models\Affiliation;
use App\Models\AffiliationCorporate;
use App\Models\AffiliationReactivationOtpChallenge;
use App\Models\User;
use App\Support\Affiliations\Reactivation\AffiliationReactivation as Reactivation;
use App\Support\Affiliations\Reactivation\AffiliationReactivationOtp as Otp;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry as Registry;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use RuntimeException;
use Throwable;

/**
 * «Reactivar»: devuelve a vigencia una afiliación excluida (individual o corporativa) o uno de sus
 * afiliados, con permiso, motivo, vista previa de montos y cuotas, y clave OTP del autorizador.
 *
 * - {@see self::forAffiliation()}: sobre la afiliación dada de baja (tabla o ficha). El analista
 *   elige qué afiliados vuelven.
 * - {@see self::forAffiliate()}: sobre un afiliado excluido (lista de afiliados). Si la afiliación
 *   estaba dada de baja, también se reactiva.
 *
 * Paso 1: «Solicitar clave OTP» (se envía a los autorizadores). Paso 2: escribir la clave y
 * confirmar. La clave queda atada al usuario, a la afiliación y a la selección: si cambia la
 * selección, hay que pedir otra.
 */
final class ReactivateAffiliationAction
{
    /** Desde esta cantidad la lista se reemplaza por «Reactivar todos». */
    public const LIST_LIMIT = 200;

    /**
     * @param  Closure(): Model|null  $ownerResolver  para usarla en la cabecera de una ficha
     */
    public static function forAffiliation(?Closure $ownerResolver = null): Action
    {
        $owner = static function (?Model $record = null) use ($ownerResolver): Model {
            $target = $ownerResolver !== null ? $ownerResolver() : $record;
            abort_unless($target instanceof Affiliation || $target instanceof AffiliationCorporate, 404, 'Afiliación no encontrada.');

            return $target;
        };

        $selection = static function (Closure $read, ?Model $record = null) use ($owner): array {
            $target = $owner($record);
            $candidates = Reactivation::candidates($target);

            if ($candidates->count() > self::LIST_LIMIT && (bool) $read('all')) {
                return $candidates->modelKeys();
            }

            return array_map('intval', (array) ($read('affiliates') ?? []));
        };

        return self::configure(
            Action::make('reactivateAffiliation')->label('Reactivar afiliación'),
            $owner,
            $selection,
            static fn (?Model $record = null): bool => ($target = $owner($record)) !== null
                && ! $target->trashed()
                && Reactivation::isDropped($target)
                && Reactivation::hasCandidates($target),
            static function (?Model $record = null) use ($owner): array {
                $candidates = Reactivation::candidates($owner($record));
                $many = $candidates->count() > self::LIST_LIMIT;

                return [
                    Toggle::make('all')
                        ->label('Reactivar a todos los afiliados excluidos ('.number_format($candidates->count(), 0, ',', '.').')')
                        ->default(true)
                        ->live()
                        ->visible($many),
                    CheckboxList::make('affiliates')
                        ->label('Afiliados que vuelven')
                        ->helperText('Vienen marcados todos los excluidos. Desmarque a quien no deba volver.')
                        ->options($candidates->mapWithKeys(fn (Model $affiliate): array => [
                            $affiliate->getKey() => Reactivation::personName($affiliate).' · C.I. '.$affiliate->nro_identificacion.' · '.$affiliate->status.' · US$ '.number_format((float) $affiliate->fee, 2, ',', '.').' anual',
                        ])->all())
                        ->default($candidates->modelKeys())
                        ->bulkToggleable()
                        ->searchable()
                        ->columns(1)
                        ->live()
                        ->required(fn (Get $get): bool => ! $many || ! (bool) $get('all'))
                        ->visible(fn (Get $get): bool => ! $many || ! (bool) $get('all')),
                ];
            },
        );
    }

    public static function forAffiliate(): Action
    {
        $owner = static function (?Model $record = null): Model {
            $target = match (true) {
                $record instanceof Affiliate => $record->affiliation()->withTrashed()->first(),
                $record instanceof AffiliateCorporate => $record->affiliationCorporate()->withTrashed()->first(),
                default => null,
            };
            abort_unless($target instanceof Affiliation || $target instanceof AffiliationCorporate, 404, 'Afiliación no encontrada.');

            return $target;
        };

        return self::configure(
            Action::make('reactivateAffiliate')->label('Reactivar afiliado'),
            $owner,
            static fn (Closure $read, ?Model $record = null): array => $record !== null ? [(int) $record->getKey()] : [],
            static fn (?Model $record = null): bool => $record !== null
                && in_array(strtoupper(trim((string) $record->getAttribute('status'))), Reactivation::REACTIVABLE_STATUSES, true)
                && ! $owner($record)->trashed(),
            static fn (): array => [],
        );
    }

    /**
     * @param  Closure(?Model): Model  $owner
     * @param  Closure(Closure(string): mixed, ?Model): list<int>  $selection  el primer argumento lee un campo del formulario
     * @param  Closure(?Model): bool  $visible
     * @param  Closure(?Model): array<int, mixed>  $selectionFields
     */
    private static function configure(Action $action, Closure $owner, Closure $selection, Closure $visible, Closure $selectionFields): Action
    {
        $challengeFor = static function (Model $target, array $ids): ?AffiliationReactivationOtpChallenge {
            $user = Auth::user();

            if (! $user instanceof User || $ids === []) {
                return null;
            }

            $challenge = AffiliationReactivationOtpChallenge::query()
                ->where('user_id', $user->getKey())
                ->where('affiliation_type', Otp::type($target))
                ->where('affiliation_id', $target->getKey())
                ->where('selection_hash', Reactivation::selectionHash($target, $ids))
                ->whereNull('consumed_at')
                ->latest('id')
                ->first();

            return $challenge?->isActive() ? $challenge : null;
        };

        return $action
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('success')
            ->visible(static fn (?Model $record = null): bool => BusinessFilamentActionAccess::userCan(Registry::REACTIVATE_AFFILIATIONS) && $visible($record))
            ->modalHeading(static fn (?Model $record = null): string => 'Reactivar · '.$owner($record)->getAttribute('code'))
            ->modalDescription('Retoma el mismo contrato, como si no se hubiera excluido: recalcula población, tarifa y cuota con los afiliados activos, alinea los avisos POR PAGAR del año y restituye las cuotas que anuló la baja. Lo pagado no cambia. Requiere la clave OTP del autorizador.')
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->modalIconColor('success')
            ->modalWidth(Width::FourExtraLarge)
            ->schema(static fn (?Model $record = null): array => [
                ...$selectionFields($record),
                Placeholder::make('preview')
                    ->hiddenLabel()
                    ->content(static function (Get $get, ?Model $record = null) use ($owner, $selection): HtmlString {
                        $target = $owner($record);

                        return new HtmlString(view('filament.business.affiliations.reactivation-preview', [
                            'preview' => Reactivation::preview($target, $selection(static fn (string $key): mixed => $get($key), $record)),
                            'corporate' => Reactivation::isCorporate($target),
                        ])->render());
                    }),
                Textarea::make('reason')
                    ->label('Motivo de la reactivación')
                    ->placeholder('Ej.: El cliente regularizó su pago y pidió volver al plan.')
                    ->rows(2)
                    ->required()
                    ->minLength(Reactivation::REASON_MIN_LENGTH)
                    ->maxLength(1000),
                Placeholder::make('otp_status')
                    ->label('Clave OTP')
                    ->visible(static fn (Get $get, ?Model $record = null): bool => $challengeFor($owner($record), $selection(static fn (string $key): mixed => $get($key), $record)) !== null)
                    ->content('La clave se envió a los autorizadores del centro de notificaciones. Pídasela y escríbala aquí. Vence en '.Otp::ttl().' minutos. Si cambia la selección de afiliados, tendrá que pedir otra.'),
                OtpBoxesInput::make('otp_code')
                    ->label('Clave de 6 dígitos')
                    ->length(6)
                    ->visible(static fn (Get $get, ?Model $record = null): bool => $challengeFor($owner($record), $selection(static fn (string $key): mixed => $get($key), $record)) !== null)
                    ->required(static fn (Get $get, ?Model $record = null): bool => $challengeFor($owner($record), $selection(static fn (string $key): mixed => $get($key), $record)) !== null),
                SchemaActions::make([
                    Action::make('resendReactivationOtp')
                        ->label('Reenviar clave')
                        ->icon(Heroicon::OutlinedArrowPath)
                        ->link()
                        ->color('gray')
                        ->action(static function (Get $get, ?Model $record = null) use ($owner, $selection, $challengeFor): void {
                            $user = Auth::user();
                            abort_unless($user instanceof User && BusinessFilamentActionAccess::userCan(Registry::REACTIVATE_AFFILIATIONS), 403);
                            $target = $owner($record);
                            $ids = $selection(static fn (string $key): mixed => $get($key), $record);
                            $challenge = $challengeFor($target, $ids);

                            if ($challenge === null) {
                                Notification::make()->title('Primero solicite la clave')->body('Pulse «Continuar» para pedirla.')->warning()->send();

                                return;
                            }

                            try {
                                $sent = Otp::resend($challenge, $user, $target, Reactivation::preview($target, $ids));
                                Notification::make()->title('Clave reenviada')->body(self::deliveredText($sent))->success()->send();
                            } catch (RuntimeException $exception) {
                                Notification::make()->title('No se reenvió')->body($exception->getMessage())->warning()->send();
                            }
                        }),
                ])->visible(static fn (Get $get, ?Model $record = null): bool => $challengeFor($owner($record), $selection(static fn (string $key): mixed => $get($key), $record)) !== null),
            ])
            ->modalSubmitActionLabel('Continuar')
            ->action(static function (array $data, Action $action, ?Model $record = null) use ($owner, $selection, $challengeFor): void {
                $user = Auth::user();
                abort_unless($user instanceof User && BusinessFilamentActionAccess::userCan(Registry::REACTIVATE_AFFILIATIONS), 403);

                $target = $owner($record);
                $ids = $selection(static fn (string $key): mixed => $data[$key] ?? null, $record);

                try {
                    $reason = Reactivation::validReason((string) ($data['reason'] ?? ''));
                    $preview = Reactivation::preview($target, $ids);

                    if ($preview['blockers'] !== []) {
                        throw new RuntimeException(implode(' ', $preview['blockers']));
                    }

                    $challenge = $challengeFor($target, $ids);

                    if ($challenge === null) {
                        $sent = Otp::issue($user, $target, $preview);
                        Notification::make()
                            ->title('Clave OTP enviada')
                            ->body(self::deliveredText($sent).' Pídasela al autorizador y escríbala para confirmar.')
                            ->success()
                            ->send();
                        $action->halt();

                        return;
                    }

                    if (! Otp::verifyAndConsume($challenge, (string) ($data['otp_code'] ?? ''), $user, $target, $preview['selection_hash'])) {
                        $challenge->refresh();
                        Notification::make()
                            ->title('Clave incorrecta o vencida')
                            ->body($challenge->isActive()
                                ? 'Revise los 6 dígitos. Le quedan '.max(0, $challenge->max_attempts - $challenge->attempt_count).' intento(s).'
                                : 'Ya no sirve: pulse «Continuar» para pedir una clave nueva.')
                            ->danger()
                            ->send();
                        $action->halt();

                        return;
                    }

                    $result = Reactivation::reactivate($target, $ids, $user, $reason);
                } catch (RuntimeException $exception) {
                    Notification::make()->title('No se reactivó')->body($exception->getMessage())->danger()->persistent()->send();
                    $action->halt();

                    return;
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->title('No se reactivó')->body('Error inesperado. No se cambió nada.')->danger()->persistent()->send();
                    $action->halt();

                    return;
                }

                $money = static fn (float $value): string => 'US$ '.number_format($value, 2, ',', '.');
                Notification::make()
                    ->title($result['owner_reactivated'] ? 'Afiliación reactivada' : 'Afiliado(s) reactivado(s)')
                    ->body($result['affiliates'].' afiliado(s) activo(s) de nuevo. '
                        .'Población '.$result['before']['persons'].' → '.$result['after']['persons']
                        .' · anual '.$money((float) $result['before']['fee_anual']).' → '.$money((float) $result['after']['fee_anual'])
                        .' · cuota '.$money((float) $result['before']['total_amount']).' → '.$money((float) $result['after']['total_amount'])
                        .'. Cuotas restituidas: '.$result['restored'].'. Avisos alineados: '.$result['collections'].'.')
                    ->success()
                    ->persistent()
                    ->send();
            });
    }

    /**
     * @param  array{emails: int, phones: int}  $sent
     */
    private static function deliveredText(array $sent): string
    {
        return 'Se envió a '.$sent['emails'].' correo(s) y '.$sent['phones'].' teléfono(s).';
    }
}
