<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\ObservationCase;
use App\Models\OperationMedicationInvoice;
use App\Models\OperationMedicationInvoiceEvent;
use App\Models\TelemedicineCase;
use App\Models\User;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use App\Support\SecurityAudit;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * N.º de siniestro del caso de telemedicina. La factura a pacientes lo imprime en
 * «NRO. DE SINIESTRO» y lo copia al emitirse. Al aprobar una cotización que factura al paciente
 * o al grupo corporativo no es obligatorio: si el caso aún no lo tiene, la factura sale sin él y
 * el analista recibe el aviso de que falta. En «Gestionar servicio» sigue siendo obligatorio.
 *
 * Se registra o corrige desde la ficha del caso o desde cualquier factura del caso; en ambos
 * casos el número es del caso y se copia a todas sus facturas no anuladas. Corregirlo exige una
 * nota, que queda en la bitácora del caso, en el historial de cada factura y en la auditoría.
 */
final class TelemedicineCaseClaimNumber
{
    public const MAX_LENGTH = 60;

    public const AUDIT = 'AUDIT_TELEMEDICINE_CASE_CLAIM_NUMBER_SET';

    public const AUDIT_ROUTE = 'operations.telemedicine-cases.claim-number';

    public const NOTE_MIN_LENGTH = 5;

    public const NOTE_MAX_LENGTH = 500;

    public static function canManage(): bool
    {
        return BusinessFilamentActionAccess::userCan(BusinessFilamentActionPermissionRegistry::SET_TELEMEDICINE_CASE_CLAIM_NUMBER);
    }

    public static function normalize(mixed $number): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', is_scalar($number) ? (string) $number : '')));
    }

    public static function problem(string $number): ?string
    {
        if ($number === '') {
            return 'Escriba el número de siniestro.';
        }

        if (mb_strlen($number) > self::MAX_LENGTH) {
            return 'El número no puede pasar de '.self::MAX_LENGTH.' caracteres.';
        }

        if (preg_match('/^[A-Z0-9][A-Z0-9 .\/-]*$/u', $number) !== 1) {
            return 'Use solo letras, números, guion, barra, punto o espacio, empezando por una letra o un número.';
        }

        return null;
    }

    /**
     * El N.º de siniestro del caso para copiarlo a la factura, o null si aún no lo tiene (la
     * factura se emite igual). Sin caso no hay a quién registrarle el siniestro: eso sí bloquea.
     *
     * @throws MedicationInvoiceException
     */
    public static function forCase(mixed $telemedicineCaseId): ?string
    {
        $case = filled($telemedicineCaseId)
            ? TelemedicineCase::query()->whereKey((int) $telemedicineCaseId)->first(['id', 'claim_number'])
            : null;

        if (! $case instanceof TelemedicineCase) {
            throw new MedicationInvoiceException('El servicio no tiene un caso de telemedicina asociado: sin caso no hay N.º de siniestro y no se puede facturar.');
        }

        $number = self::normalize($case->claim_number);

        return $number !== '' ? $number : null;
    }

    /**
     * Aviso para el analista cuando se emitieron facturas sin siniestro.
     *
     * @param  iterable<OperationMedicationInvoice|null>  $invoices
     */
    public static function notifyMissing(iterable $invoices): void
    {
        $missing = [];

        foreach ($invoices as $invoice) {
            if ($invoice instanceof OperationMedicationInvoice && blank($invoice->claim_number)) {
                $missing[(string) ($invoice->case_code ?: '#'.$invoice->telemedicine_case_id)][] = $invoice->displayNumber();
            }
        }

        if ($missing === []) {
            return;
        }

        $parts = [];
        foreach ($missing as $case => $numbers) {
            $parts[] = (count($numbers) === 1 ? 'la factura ' : 'las facturas ').implode(', ', $numbers).' (caso '.$case.')';
        }

        Notification::make()
            ->title('Factura creada: falta el N.º de siniestro')
            ->body('Se creó '.implode('; ', $parts).' sin N.º de siniestro. Regístrelo desde la factura («Registrar N.º de siniestro») o desde la ficha del caso.')
            ->warning()
            ->persistent()
            ->send();
    }

    /**
     * El N.º de siniestro del caso, obligatorio en «Gestionar servicio» (facturas de medicamentos
     * del inventario y de servicios). La aprobación de cotizaciones usa {@see forCase()}.
     *
     * @throws MedicationInvoiceException
     */
    public static function requireForCase(mixed $telemedicineCaseId): string
    {
        $case = filled($telemedicineCaseId)
            ? TelemedicineCase::query()->whereKey((int) $telemedicineCaseId)->first(['id', 'code', 'claim_number'])
            : null;

        if (! $case instanceof TelemedicineCase) {
            throw new MedicationInvoiceException('El servicio no tiene un caso de telemedicina asociado: sin caso no hay N.º de siniestro y no se puede facturar.');
        }

        if (blank($case->claim_number)) {
            throw new MedicationInvoiceException('Registre el N.º de siniestro del caso '.($case->code ?: '#'.$case->getKey()).' antes de facturar (ficha del caso → «Registrar N.º de siniestro»).');
        }

        return (string) $case->claim_number;
    }

    /**
     * Registra o corrige el número del caso y lo copia a todas sus facturas no anuladas.
     * Corregirlo exige nota; al registrarlo por primera vez es opcional. Queda en la bitácora
     * del caso, en el historial de cada factura y en la auditoría.
     *
     * @param  string|null  $origin  desde dónde se hizo, p. ej. «la factura FAC-000123»
     *
     * @throws MedicationInvoiceException
     */
    public static function set(TelemedicineCase $case, mixed $number, ?string $note = null, ?User $user = null, ?string $origin = null): TelemedicineCase
    {
        $user ??= Auth::user();
        $userName = filled($user?->name) ? (string) $user->name : 'SISTEMA';
        $number = self::normalize($number);
        $note = trim((string) preg_replace('/\s+/u', ' ', (string) $note));
        $origin = trim((string) $origin) !== '' ? trim((string) $origin) : 'la ficha del caso';

        if (($problem = self::problem($number)) !== null) {
            throw new MedicationInvoiceException($problem);
        }

        if (mb_strlen($note) > self::NOTE_MAX_LENGTH) {
            throw new MedicationInvoiceException('La nota no puede pasar de '.self::NOTE_MAX_LENGTH.' caracteres.');
        }

        [$previous, $updated] = DB::transaction(function () use ($case, $number, $note, $userName, $user, $origin): array {
            $locked = TelemedicineCase::query()->whereKey($case->getKey())->lockForUpdate()->first(['id', 'code', 'claim_number']);

            if (! $locked instanceof TelemedicineCase) {
                throw new MedicationInvoiceException('El caso ya no existe.');
            }

            $previous = filled($locked->claim_number) ? self::normalize($locked->claim_number) : null;

            if ($previous === $number) {
                throw new MedicationInvoiceException('El caso ya tiene el N.º de siniestro '.$number.'.');
            }

            if ($previous !== null && mb_strlen($note) < self::NOTE_MIN_LENGTH) {
                throw new MedicationInvoiceException('Escriba la nota de la edición (mínimo '.self::NOTE_MIN_LENGTH.' caracteres): por qué se cambia el N.º de siniestro.');
            }

            /** Sin pasar por los observadores del caso: solo cambia el siniestro. */
            TelemedicineCase::query()->whereKey($locked->getKey())->update([
                'claim_number' => $number,
                'claim_number_set_at' => now(),
                'claim_number_set_by_name' => $userName,
            ]);

            $updated = self::syncInvoices((int) $locked->getKey(), $number, $previous, $note, $origin, $userName, $user);

            $description = $previous === null
                ? 'N.º de siniestro '.$number.' registrado por '.$userName.' desde '.$origin.'.'
                : 'N.º de siniestro editado por '.$userName.' desde '.$origin.': '.$previous.' → '.$number.'.';

            if ($note !== '') {
                $description .= ' Nota: '.$note.'.';
            }

            if ($updated !== []) {
                $description .= ' Actualizado en '.(count($updated) === 1 ? 'la factura ' : 'las facturas ').implode(', ', $updated).'.';
            }

            ObservationCase::query()->create([
                'telemedicine_case_id' => $locked->getKey(),
                'description' => $description,
                'created_by' => $user?->getKey() !== null ? (string) $user->getKey() : $userName,
            ]);

            return [$previous, $updated];
        });

        SecurityAudit::log(self::AUDIT, self::AUDIT_ROUTE, [
            'telemedicine_case_id' => $case->getKey(),
            'previous' => $previous,
            'number' => $number,
            'note' => $note !== '' ? $note : null,
            'origin' => $origin,
            'invoices' => $updated,
        ], $user);

        return $case->refresh();
    }

    /**
     * Copia el siniestro a las facturas no anuladas del caso que no lo tienen o tienen otro,
     * con un evento en el historial de cada una. Debe llamarse dentro de una transacción.
     *
     * @return list<string> números de las facturas actualizadas
     */
    public static function syncInvoices(int $telemedicineCaseId, string $number, ?string $previous, string $note, string $origin, string $userName, ?User $user = null): array
    {
        $invoices = OperationMedicationInvoice::query()
            ->where('telemedicine_case_id', $telemedicineCaseId)
            ->where('status', '!=', OperationMedicationInvoice::STATUS_ANNULLED)
            ->where(fn ($query) => $query->whereNull('claim_number')->orWhere('claim_number', '!=', $number))
            ->lockForUpdate()
            ->get(['id', 'invoice_number', 'manual_invoice_number', 'claim_number']);

        foreach ($invoices as $invoice) {
            $old = filled($invoice->claim_number) ? (string) $invoice->claim_number : null;

            OperationMedicationInvoice::query()->whereKey($invoice->getKey())->update(['claim_number' => $number]);

            $description = $old === null
                ? 'N.º de siniestro '.$number.' registrado por '.$userName.' desde '.$origin.' (la factura se emitió sin siniestro).'
                : 'N.º de siniestro editado por '.$userName.' desde '.$origin.': '.$old.' → '.$number.'.';

            if ($note !== '') {
                $description .= ' Nota: '.$note.'.';
            }

            OperationMedicationInvoiceEvent::query()->create([
                'operation_medication_invoice_id' => $invoice->getKey(),
                'event' => OperationMedicationInvoiceEvent::EVENT_CLAIM_SET,
                'description' => mb_substr($description, 0, 1000),
                'payload' => ['claim_number' => $number, 'previous' => $old, 'case_previous' => $previous, 'note' => $note !== '' ? $note : null],
                'user_id' => $user?->getKey(),
                'user_name' => $userName,
            ]);
        }

        return $invoices->map(fn (OperationMedicationInvoice $invoice): string => $invoice->displayNumber())->values()->all();
    }

    /**
     * @deprecated Usar {@see syncInvoices()}: hoy el siniestro se copia a todas las facturas no anuladas.
     *
     * @return list<string>
     */
    public static function completePendingInvoices(int $telemedicineCaseId, string $number, string $userName, ?User $user = null): array
    {
        return self::syncInvoices($telemedicineCaseId, $number, null, '', 'la ficha del caso', $userName, $user);
    }

    /**
     * «Registrar / Editar N.º de siniestro» en la ficha del caso.
     */
    public static function action(): Action
    {
        return self::configureAction(
            Action::make('set_claim_number'),
            fn (TelemedicineCase $record): ?TelemedicineCase => $record,
            fn (): string => 'la ficha del caso',
        )->visible(fn (): bool => self::canManage());
    }

    /**
     * El mismo botón desde una factura a pacientes: edita el siniestro de su caso (y con él,
     * el de todas las facturas no anuladas del caso).
     */
    public static function invoiceAction(): Action
    {
        return self::configureAction(
            Action::make('set_invoice_claim_number'),
            fn (OperationMedicationInvoice $record): ?TelemedicineCase => self::caseOfInvoice($record),
            fn (OperationMedicationInvoice $record): string => 'la factura '.$record->displayNumber(),
        )->visible(fn (OperationMedicationInvoice $record): bool => self::canManage()
            && filled($record->telemedicine_case_id)
            && $record->status !== OperationMedicationInvoice::STATUS_ANNULLED);
    }

    public static function caseOfInvoice(OperationMedicationInvoice $invoice): ?TelemedicineCase
    {
        if (blank($invoice->telemedicine_case_id)) {
            return null;
        }

        // La tabla lo trae con eager load; en la ficha se carga una vez y se refresca tras guardar.
        $invoice->loadMissing('telemedicineCase:id,code,claim_number,claim_number_set_at,claim_number_set_by_name');

        return $invoice->telemedicineCase;
    }

    /**
     * @param  \Closure(mixed): ?TelemedicineCase  $resolveCase
     * @param  \Closure(mixed): string  $origin
     */
    private static function configureAction(Action $action, \Closure $resolveCase, \Closure $origin): Action
    {
        $hasNumber = fn (mixed $record): bool => filled($resolveCase($record)?->claim_number);

        return $action
            ->label(fn (mixed $record): string => $hasNumber($record) ? 'Editar N.º de siniestro' : 'Registrar N.º de siniestro')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color(fn (mixed $record): string => $hasNumber($record) ? 'gray' : 'warning')
            ->modalHeading(fn (mixed $record): string => ($hasNumber($record) ? 'Editar' : 'Registrar').' el N.º de siniestro del caso '.($resolveCase($record)?->code ?? ''))
            ->modalDescription(fn (mixed $record): string => $hasNumber($record)
                ? 'Actual: '.$resolveCase($record)?->claim_number.'. El nuevo número se copia al caso y a todas sus facturas no anuladas. La nota es obligatoria y queda en la bitácora del caso.'
                : 'Se imprime en las facturas como «NRO. DE SINIESTRO». Se guarda en el caso y se copia a todas sus facturas no anuladas.')
            ->modalIcon(Heroicon::OutlinedShieldCheck)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel(fn (mixed $record): string => $hasNumber($record) ? 'Guardar cambio' : 'Registrar')
            ->fillForm(fn (mixed $record): array => ['number' => $resolveCase($record)?->claim_number])
            ->schema(fn (mixed $record): array => [
                TextInput::make('number')
                    ->label('N.º de siniestro')
                    ->placeholder('Ej.: 2026-00123456')
                    ->helperText('Tal como lo indica la aseguradora o el cliente.')
                    ->required()
                    ->maxLength(self::MAX_LENGTH)
                    ->autofocus()
                    ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                        if (($problem = self::problem(self::normalize($value))) !== null) {
                            $fail($problem);
                        }
                    }),
                Textarea::make('note')
                    ->label($hasNumber($record) ? 'Nota de la edición' : 'Nota (opcional)')
                    ->placeholder($hasNumber($record)
                        ? 'Ej.: la aseguradora asignó otro número; se transcribió mal…'
                        : 'Ej.: número enviado por la aseguradora por correo.')
                    ->helperText($hasNumber($record) ? 'Obligatoria: explique por qué se cambia. Queda en la bitácora del caso.' : null)
                    ->rows(2)
                    ->minLength($hasNumber($record) ? self::NOTE_MIN_LENGTH : null)
                    ->maxLength(self::NOTE_MAX_LENGTH)
                    ->required($hasNumber($record)),
            ])
            ->action(function (mixed $record, array $data, Action $action) use ($resolveCase, $origin): void {
                if (! self::canManage()) {
                    Notification::make()->title('Sin permiso')->body('No tiene permiso para registrar el N.º de siniestro.')->danger()->send();
                    $action->halt();
                }

                $case = $resolveCase($record);

                if (! $case instanceof TelemedicineCase) {
                    Notification::make()->title('Sin caso')->body('La factura no tiene un caso de telemedicina asociado.')->danger()->send();
                    $action->halt();

                    return;
                }

                $hadNumber = filled($case->claim_number);

                try {
                    $updated = self::set($case, $data['number'] ?? '', $data['note'] ?? null, null, $origin($record));
                } catch (MedicationInvoiceException $exception) {
                    Notification::make()->title('No se guardó el N.º de siniestro')->body($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                if ($record instanceof OperationMedicationInvoice) {
                    $record->refresh();
                    $record->setRelation('telemedicineCase', $updated);
                }

                Notification::make()
                    ->title($hadNumber ? 'N.º de siniestro editado' : 'N.º de siniestro registrado')
                    ->body('Caso '.$updated->code.': siniestro '.$updated->claim_number.'. Se actualizó en sus facturas no anuladas y quedó en la bitácora del caso.')
                    ->success()
                    ->send();
            });
    }
}
