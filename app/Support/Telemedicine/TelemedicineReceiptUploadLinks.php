<?php

declare(strict_types=1);

namespace App\Support\Telemedicine;

use App\Jobs\SendTelemedicineReceiptLinkJob;
use App\Models\ObservationCase;
use App\Models\OperationCoordinationService;
use App\Models\OperationServiceOrder;
use App\Models\OperationServiceOrderItem;
use App\Models\TelemedicineConsultationPatient;
use App\Models\TelemedicinePatientMedications;
use App\Models\TelemedicineReceiptContact;
use App\Models\TelemedicineReceiptUploadLink;
use App\Models\User;
use App\Support\Operations\CoordinationServiceCoveredItemsFinalizer;
use App\Support\Operations\OperationServiceOrderCoordinationSync;
use App\Support\Operations\OperationServiceOrderDocuments;
use App\Support\Operations\PatientWhatsApp\ServiceOrderPatientNotifier;
use App\Support\SecurityAudit;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Link para que un tercero (enfermera, secretaria) cargue el comprobante de entrega de la
 * gestión directa cuando el médico no puede hacerlo.
 *
 * - Al registrar la consulta se generan cotización, orden (EN GESTION) y descuento en Farmadoc;
 *   solo falta el comprobante.
 * - El token es aleatorio (64 caracteres) y solo viaja en la URL; aquí se guarda su hash. Vence
 *   a las {@see VALIDITY_HOURS} horas y se puede regenerar (el anterior deja de servir).
 * - En el link se eligen los medicamentos y se asocia una sola foto. Cada orden se finaliza en
 *   cuanto todos sus medicamentos tienen foto; lo no elegido sigue pendiente en el mismo link.
 * - Si nadie carga la foto, Operaciones finaliza la orden como siempre y el link queda sin efecto.
 */
final class TelemedicineReceiptUploadLinks
{
    public const VALIDITY_HOURS = 48;

    public const MAX_FILE_KB = 10240;

    public const DIRECTORY = 'operation-coordination-services/receipt-links';

    public const FORM_FIELD = 'receipt_link';

    public const ROUTE = 'telemedicine-receipt-upload.show';

    /** @var list<string> */
    public const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf'];

    public const STATE_ACTIVE = 'active';

    public const STATE_EXPIRED = 'expired';

    public const STATE_COMPLETED = 'completed';

    public const STATE_CLOSED = 'closed';

    public static function isAvailable(): bool
    {
        return once(static fn (): bool => Schema::hasTable('telemedicine_receipt_upload_links'));
    }

    /**
     * Persona que cargará el comprobante, validada desde el formulario de la consulta.
     *
     * @param  array<string, mixed>  $data
     * @return array{name: string|null, phone: string|null, email: string|null}
     *
     * @throws ValidationException
     */
    public static function recipientFromFormData(array $data, ?User $user = null): array
    {
        $raw = is_array($data[self::FORM_FIELD] ?? null) ? $data[self::FORM_FIELD] : [];
        $saved = $user instanceof User ? self::contact($user, $raw['contact_id'] ?? null) : null;

        // Persona guardada: se usa tal cual (los campos nuevos solo aplican a «Otra persona»).
        if ($saved instanceof TelemedicineReceiptContact) {
            return ['name' => $saved->name, 'phone' => $saved->phone, 'email' => $saved->email];
        }

        $name = trim((string) ($raw['name'] ?? ''));
        $phoneInput = trim((string) ($raw['phone'] ?? ''));
        $email = mb_strtolower(trim((string) ($raw['email'] ?? '')));
        $phone = $phoneInput !== '' ? ServiceOrderPatientNotifier::normalizePhone($phoneInput) : null;
        $errors = [];

        if ($phoneInput === '' && $email === '') {
            $errors[] = 'Indique el WhatsApp o el correo de la persona que cargará el comprobante.';
        }

        if ($phoneInput !== '' && $phone === null) {
            $errors[] = 'El WhatsApp de la persona que cargará el comprobante no es válido (use un celular, por ejemplo 0414-1234567).';
        }

        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'El correo de la persona que cargará el comprobante no es válido.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(['data.'.self::FORM_FIELD => $errors]);
        }

        return [
            'name' => $name !== '' ? mb_substr($name, 0, 150) : null,
            'phone' => $phone,
            'email' => $email !== '' ? mb_substr($email, 0, 150) : null,
        ];
    }

    /**
     * Personas guardadas del médico, las más usadas primero.
     *
     * @return array<int, string>
     */
    public static function contactOptions(?User $user): array
    {
        if (! $user instanceof User || ! once(static fn (): bool => Schema::hasTable('telemedicine_receipt_contacts'))) {
            return [];
        }

        return TelemedicineReceiptContact::query()
            ->where('user_id', $user->getKey())
            ->orderByDesc('last_used_at')
            ->orderByDesc('use_count')
            ->limit(30)
            ->get()
            ->mapWithKeys(fn (TelemedicineReceiptContact $contact): array => [(int) $contact->getKey() => $contact->label()])
            ->all();
    }

    public static function contact(User $user, mixed $contactId): ?TelemedicineReceiptContact
    {
        if (! is_numeric($contactId) || (int) $contactId <= 0 || ! once(static fn (): bool => Schema::hasTable('telemedicine_receipt_contacts'))) {
            return null;
        }

        // Solo los contactos del propio médico.
        return TelemedicineReceiptContact::query()->where('user_id', $user->getKey())->whereKey((int) $contactId)->first();
    }

    /**
     * Guarda (o actualiza) la persona usada, para elegirla la próxima vez. Nunca frena el envío.
     *
     * @param  array{name: string|null, phone: string|null, email: string|null}  $recipient
     */
    public static function rememberContact(User $user, array $recipient): void
    {
        if (($recipient['phone'] ?? null) === null && ($recipient['email'] ?? null) === null) {
            return;
        }

        try {
            if (! Schema::hasTable('telemedicine_receipt_contacts')) {
                return;
            }

            $contact = TelemedicineReceiptContact::query()
                ->where('user_id', $user->getKey())
                ->where(function ($query) use ($recipient): void {
                    $query->when($recipient['phone'] ?? null, fn ($inner) => $inner->orWhere('phone', $recipient['phone']))
                        ->when($recipient['email'] ?? null, fn ($inner) => $inner->orWhere('email', $recipient['email']));
                })
                ->first() ?? new TelemedicineReceiptContact(['user_id' => $user->getKey(), 'use_count' => 0]);

            $contact->fill([
                'name' => $recipient['name'] ?: $contact->name,
                'phone' => $recipient['phone'] ?: $contact->phone,
                'email' => $recipient['email'] ?: $contact->email,
                'use_count' => (int) $contact->use_count + 1,
                'last_used_at' => now(),
            ])->save();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Crea el link (dentro de la transacción de la gestión directa) y programa su envío al confirmar.
     *
     * @param  list<int>  $orderIds
     * @param  list<int>  $medicationIds
     * @param  array{name: string|null, phone: string|null, email: string|null}  $recipient
     * @return array{link: TelemedicineReceiptUploadLink, url: string}
     */
    public static function create(
        TelemedicineConsultationPatient $consultation,
        OperationCoordinationService $coordination,
        array $orderIds,
        array $medicationIds,
        array $recipient,
        User $actor,
        string $actorName,
    ): array {
        $token = self::newToken();

        $link = TelemedicineReceiptUploadLink::query()->create([
            'token_hash' => self::hash($token),
            'telemedicine_consultation_patient_id' => $consultation->getKey(),
            'operation_coordination_service_id' => $coordination->getKey(),
            'telemedicine_case_id' => $coordination->telemedicine_case_id,
            'order_ids' => array_values(array_unique(array_map('intval', $orderIds))),
            'medication_ids' => array_values(array_unique(array_map('intval', $medicationIds))),
            'uploads' => [],
            'recipient_name' => $recipient['name'],
            'recipient_phone' => $recipient['phone'],
            'recipient_email' => $recipient['email'],
            'created_by_user_id' => $actor->getKey(),
            'created_by_name' => mb_substr($actorName, 0, 200),
            'status' => TelemedicineReceiptUploadLink::STATUS_PENDING,
            'expires_at' => now()->addHours(self::VALIDITY_HOURS),
        ]);

        self::rememberContact($actor, $recipient);
        $url = self::url($token);
        self::queueSend($link, $url);

        return ['link' => $link, 'url' => $url];
    }

    /**
     * Nuevo token y nueva vigencia; el link anterior deja de servir. Lo usan el médico y Operaciones.
     *
     * @param  array{name?: string|null, phone?: string|null, email?: string|null}  $recipient  datos nuevos (vacíos = se conservan)
     * @return array{link: TelemedicineReceiptUploadLink, url: string}
     *
     * @throws ValidationException
     */
    public static function regenerate(TelemedicineReceiptUploadLink $link, User $actor, array $recipient = []): array
    {
        return DB::transaction(function () use ($link, $actor, $recipient): array {
            $locked = TelemedicineReceiptUploadLink::query()->lockForUpdate()->findOrFail($link->getKey());
            $state = self::state($locked);

            if (in_array($state, [self::STATE_COMPLETED, self::STATE_CLOSED], true)) {
                throw ValidationException::withMessages(['link' => 'Este comprobante ya fue gestionado: no hace falta otro link.']);
            }

            $token = self::newToken();
            $locked->forceFill(array_filter([
                'token_hash' => self::hash($token),
                'expires_at' => now()->addHours(self::VALIDITY_HOURS),
                'status' => TelemedicineReceiptUploadLink::STATUS_PENDING,
                'resend_count' => (int) $locked->resend_count + 1,
                'recipient_name' => filled($recipient['name'] ?? null) ? mb_substr((string) $recipient['name'], 0, 150) : null,
                'recipient_phone' => filled($recipient['phone'] ?? null) ? (string) $recipient['phone'] : null,
                'recipient_email' => filled($recipient['email'] ?? null) ? (string) $recipient['email'] : null,
            ], static fn (mixed $value): bool => $value !== null) + ['send_error' => null, 'whatsapp_sent_at' => null, 'email_sent_at' => null])->save();

            $url = self::url($token);
            self::appendLog($locked, 'Link de carga del comprobante reenviado por '.($actor->name ?: 'un analista').' a '.self::recipientLabel($locked).'. Vence el '.$locked->expires_at?->format('d/m/Y h:i A').'; el link anterior quedó sin efecto.', (string) ($actor->name ?: 'SISTEMA'));
            self::queueSend($locked, $url);

            SecurityAudit::log('AUDIT_TELEMEDICINE_RECEIPT_LINK_REGENERATED', 'telemedicine.receipt-link.regenerate', [
                'link_id' => $locked->getKey(),
                'operation_coordination_service_id' => $locked->operation_coordination_service_id,
            ]);

            return ['link' => $locked, 'url' => $url];
        });
    }

    public static function findByToken(?string $token): ?TelemedicineReceiptUploadLink
    {
        if (! is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1 || ! self::isAvailable()) {
            return null;
        }

        return TelemedicineReceiptUploadLink::query()->where('token_hash', self::hash($token))->first();
    }

    /**
     * @return self::STATE_*
     */
    public static function state(TelemedicineReceiptUploadLink $link): string
    {
        if ($link->status === TelemedicineReceiptUploadLink::STATUS_COMPLETED) {
            return self::STATE_COMPLETED;
        }

        if (self::pendingMedicationIds($link) === []) {
            return self::uploadedMedicationIds($link) !== [] ? self::STATE_COMPLETED : self::STATE_CLOSED;
        }

        if ($link->expires_at === null || now()->greaterThan($link->expires_at)) {
            return self::STATE_EXPIRED;
        }

        return self::STATE_ACTIVE;
    }

    /**
     * Medicamentos del link que siguen esperando foto: su orden está EN GESTION y nadie los cubrió.
     *
     * @return list<int>
     */
    public static function pendingMedicationIds(TelemedicineReceiptUploadLink $link): array
    {
        $uploaded = self::uploadedMedicationIds($link);
        $open = self::openMedicationIdsByOrder($link);

        return array_values(array_diff(array_merge([], ...array_values($open)), $uploaded));
    }

    /**
     * @return list<int>
     */
    public static function uploadedMedicationIds(TelemedicineReceiptUploadLink $link): array
    {
        $ids = [];

        foreach ((array) ($link->uploads ?? []) as $upload) {
            foreach ((array) ($upload['medication_ids'] ?? []) as $id) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Lo que ve el tercero en el link: medicamentos con su estado, sin datos clínicos.
     *
     * @return array{patient: string, doctor: string, orders: list<string>, expires_at: Carbon|null, items: list<array{id: int, name: string, quantity: int, status: 'pending'|'uploaded'|'closed'}>}
     */
    public static function viewModel(TelemedicineReceiptUploadLink $link): array
    {
        $pending = self::pendingMedicationIds($link);
        $uploaded = self::uploadedMedicationIds($link);
        $medications = TelemedicinePatientMedications::query()
            ->whereIn('id', array_map('intval', (array) $link->medication_ids))
            ->orderBy('id')
            ->get(['id', 'medicine', 'quantity']);

        return [
            'patient' => self::shortPatientName($link),
            'doctor' => (string) ($link->created_by_name ?: 'Médico tratante'),
            'orders' => OperationServiceOrder::query()->whereIn('id', array_map('intval', (array) $link->order_ids))->orderBy('id')->pluck('order_number')->map(fn (mixed $number): string => (string) $number)->all(),
            'expires_at' => $link->expires_at,
            'items' => $medications->map(fn (TelemedicinePatientMedications $medication): array => [
                'id' => (int) $medication->getKey(),
                'name' => trim((string) $medication->medicine),
                'quantity' => max(1, (int) $medication->quantity),
                'status' => match (true) {
                    in_array((int) $medication->getKey(), $uploaded, true) => 'uploaded',
                    in_array((int) $medication->getKey(), $pending, true) => 'pending',
                    default => 'closed',
                },
            ])->values()->all(),
        ];
    }

    public static function recordOpen(TelemedicineReceiptUploadLink $link): void
    {
        TelemedicineReceiptUploadLink::query()->whereKey($link->getKey())->update([
            'open_count' => DB::raw('open_count + 1'),
            'last_opened_at' => now(),
        ]);
    }

    /**
     * Registra una foto para los medicamentos elegidos y finaliza las órdenes que quedan completas.
     *
     * @param  list<int>  $medicationIds
     * @return array{finalized_orders: list<string>, completed: bool, pending: int, uploaded_now: list<string>}
     *
     * @throws ValidationException
     */
    public static function registerUpload(TelemedicineReceiptUploadLink $link, UploadedFile $file, array $medicationIds, ?string $ip = null, ?string $userAgent = null): array
    {
        $mime = (string) $file->getMimeType();

        if (! in_array($mime, self::ALLOWED_MIMES, true)) {
            throw ValidationException::withMessages(['photo' => 'El archivo debe ser una foto (JPG, PNG, HEIC) o un PDF.']);
        }

        if (($file->getSize() ?: 0) > self::MAX_FILE_KB * 1024) {
            throw ValidationException::withMessages(['photo' => 'El archivo no puede superar los 10 MB.']);
        }

        $medicationIds = array_values(array_unique(array_filter(array_map('intval', $medicationIds), fn (int $id): bool => $id > 0)));

        if ($medicationIds === []) {
            throw ValidationException::withMessages(['selected' => 'Marque al menos un medicamento que aparece en la foto.']);
        }

        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/heic' => 'heic',
            'image/heif' => 'heif',
            default => 'pdf',
        };
        $path = $file->storeAs(self::DIRECTORY.'/'.now()->format('Y/m'), 'comprobante-'.Str::random(40).'.'.$extension, 'public');

        if (! is_string($path) || $path === '') {
            throw ValidationException::withMessages(['photo' => 'No se pudo guardar la foto. Intente de nuevo.']);
        }

        try {
            $result = DB::transaction(function () use ($link, $medicationIds, $path, $ip, $userAgent): array {
                $locked = TelemedicineReceiptUploadLink::query()->lockForUpdate()->findOrFail($link->getKey());
                $state = self::state($locked);

                if ($state !== self::STATE_ACTIVE) {
                    throw ValidationException::withMessages(['photo' => self::stateMessage($state)]);
                }

                $pending = self::pendingMedicationIds($locked);
                $chosen = array_values(array_intersect($medicationIds, $pending));

                if ($chosen === [] || count($chosen) !== count($medicationIds)) {
                    throw ValidationException::withMessages(['selected' => 'Alguno de los medicamentos elegidos ya tiene comprobante o ya no está pendiente. Recargue la página.']);
                }

                $uploads = (array) ($locked->uploads ?? []);
                $uploads[] = [
                    'file_path' => $path,
                    'medication_ids' => $chosen,
                    'uploaded_at' => now()->toDateTimeString(),
                    'ip' => $ip !== null ? mb_substr($ip, 0, 45) : null,
                    'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
                ];
                $locked->forceFill(['uploads' => $uploads])->save();

                $finalized = self::finalizeCompletedOrders($locked);
                $remaining = self::pendingMedicationIds($locked);
                $completed = $remaining === [];

                if ($completed) {
                    $locked->forceFill(['status' => TelemedicineReceiptUploadLink::STATUS_COMPLETED, 'completed_at' => now()])->save();
                }

                $names = TelemedicinePatientMedications::query()->whereIn('id', $chosen)->orderBy('id')->pluck('medicine')->map(fn (mixed $name): string => trim((string) $name))->all();

                self::appendLog(
                    $locked,
                    'Comprobante de entrega cargado por link por '.self::recipientLabel($locked).' para: '.implode(', ', $names).'.'
                        .($finalized !== [] ? ' Orden(es) '.implode(', ', $finalized).' finalizada(s).' : ' La orden se finaliza cuando todos sus medicamentos tengan comprobante.')
                        .($completed ? ' Todos los medicamentos del link quedaron con comprobante.' : ' Quedan '.count($remaining).' medicamento(s) pendientes en el mismo link.'),
                    (string) ($locked->created_by_name ?: 'SISTEMA'),
                );

                return ['link' => $locked, 'finalized_orders' => $finalized, 'completed' => $completed, 'pending' => count($remaining), 'uploaded_now' => $names];
            });
        } catch (Throwable $exception) {
            Storage::disk('public')->delete($path);

            throw $exception;
        }

        SecurityAudit::log('AUDIT_TELEMEDICINE_RECEIPT_LINK_UPLOAD', 'telemedicine.receipt-link.upload', [
            'link_id' => $result['link']->getKey(),
            'operation_coordination_service_id' => $result['link']->operation_coordination_service_id,
            'orders_finalized' => $result['finalized_orders'],
            'ip' => $ip,
        ]);

        self::notifyDoctor($result['link'], $result['uploaded_now'], $result['finalized_orders'], $result['completed']);

        unset($result['link']);

        return $result;
    }

    public static function stateMessage(string $state): string
    {
        return match ($state) {
            self::STATE_EXPIRED => 'Este link venció por seguridad. Pida al médico o a Operaciones un link nuevo.',
            self::STATE_COMPLETED => 'El comprobante ya fue cargado y el caso quedó finalizado.',
            self::STATE_CLOSED => 'Este comprobante ya fue gestionado por el equipo de Operaciones. No hace falta hacer nada más.',
            default => 'El link no es válido.',
        };
    }

    public static function url(string $token): string
    {
        return route(self::ROUTE, ['token' => $token]);
    }

    /**
     * Link vigente o vencido (no completado) de una orden: para el aviso y el reenvío en Operaciones.
     */
    public static function openLinkForOrder(OperationServiceOrder $order): ?TelemedicineReceiptUploadLink
    {
        if (! self::isAvailable() || ! filled($order->operation_coordination_service_id)) {
            return null;
        }

        return TelemedicineReceiptUploadLink::query()
            ->where('operation_coordination_service_id', $order->operation_coordination_service_id)
            ->where('status', TelemedicineReceiptUploadLink::STATUS_PENDING)
            ->latest('id')
            ->get()
            ->first(fn (TelemedicineReceiptUploadLink $link): bool => in_array((int) $order->getKey(), array_map('intval', (array) $link->order_ids), true)
                && in_array(self::state($link), [self::STATE_ACTIVE, self::STATE_EXPIRED], true));
    }

    /**
     * @return list<TelemedicineReceiptUploadLink>
     */
    public static function openLinksForConsultation(TelemedicineConsultationPatient $consultation): array
    {
        if (! self::isAvailable()) {
            return [];
        }

        return TelemedicineReceiptUploadLink::query()
            ->where('telemedicine_consultation_patient_id', $consultation->getKey())
            ->where('status', TelemedicineReceiptUploadLink::STATUS_PENDING)
            ->latest('id')
            ->get()
            ->filter(fn (TelemedicineReceiptUploadLink $link): bool => in_array(self::state($link), [self::STATE_ACTIVE, self::STATE_EXPIRED], true))
            ->values()
            ->all();
    }

    public static function recipientLabel(TelemedicineReceiptUploadLink $link): string
    {
        $contact = array_filter([$link->recipient_phone ? '+'.$link->recipient_phone : null, $link->recipient_email]);

        return trim(($link->recipient_name ?: 'un tercero').($contact !== [] ? ' ('.implode(' · ', $contact).')' : ''));
    }

    /**
     * Notificación del médico al registrar: el link, para copiarlo o abrirlo.
     */
    public static function linkNotification(string $url, TelemedicineReceiptUploadLink $link): Notification
    {
        return Notification::make()
            ->title('Link de carga del comprobante enviado')
            ->body('Se envió a '.self::recipientLabel($link).'. Vence el '.$link->expires_at?->format('d/m/Y h:i A').'. Cuando carguen la foto, la orden se finaliza sola. Link: '.$url)
            ->icon(Heroicon::OutlinedLink)
            ->info()
            ->persistent()
            ->actions([
                Action::make('copyReceiptLink')
                    ->label('Copiar link')
                    ->button()
                    ->extraAttributes(['x-on:click' => 'navigator.clipboard.writeText('.json_encode($url).'); $tooltip(\'Link copiado\')']),
                Action::make('openReceiptLink')
                    ->label('Abrir')
                    ->link()
                    ->url($url, shouldOpenInNewTab: true),
            ]);
    }

    /**
     * Medicamentos del link aún en gestión, por orden abierta.
     *
     * @return array<int, list<int>>
     */
    private static function openMedicationIdsByOrder(TelemedicineReceiptUploadLink $link): array
    {
        $linkMedicationIds = array_map('intval', (array) $link->medication_ids);
        $openOrderIds = OperationServiceOrder::query()
            ->whereIn('id', array_map('intval', (array) $link->order_ids))
            ->whereRaw('UPPER(TRIM(status)) = ?', ['EN GESTION'])
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if ($openOrderIds === [] || $linkMedicationIds === []) {
            return [];
        }

        /** @var Collection<int, OperationServiceOrderItem> $items */
        $items = OperationServiceOrderItem::query()
            ->whereIn('operation_service_order_id', $openOrderIds)
            ->whereIn('telemedicine_patient_medication_id', $linkMedicationIds)
            ->get(['operation_service_order_id', 'telemedicine_patient_medication_id']);

        $byOrder = [];

        foreach ($items as $item) {
            $byOrder[(int) $item->operation_service_order_id][] = (int) $item->telemedicine_patient_medication_id;
        }

        return array_map(static fn (array $ids): array => array_values(array_unique($ids)), $byOrder);
    }

    /**
     * Finaliza las órdenes cuyos medicamentos ya tienen todos foto, con esas fotos como comprobante.
     *
     * @return list<string> números de las órdenes finalizadas
     */
    private static function finalizeCompletedOrders(TelemedicineReceiptUploadLink $link): array
    {
        $uploaded = self::uploadedMedicationIds($link);
        $actor = User::query()->find($link->created_by_user_id) ?? new User(['name' => (string) ($link->created_by_name ?: 'Comprobante por link')]);
        $typeIds = TelemedicineDirectMedicationDelivery::defaultDocumentTypeIds();
        $finalized = [];

        foreach (self::openMedicationIdsByOrder($link) as $orderId => $medicationIds) {
            if (array_diff($medicationIds, $uploaded) !== []) {
                continue;
            }

            $files = [];

            foreach ((array) ($link->uploads ?? []) as $upload) {
                if (array_intersect(array_map('intval', (array) ($upload['medication_ids'] ?? [])), $medicationIds) !== []) {
                    $files[(string) $upload['file_path']] = $upload;
                }
            }

            $order = OperationServiceOrder::query()->findOrFail($orderId);

            OperationServiceOrderDocuments::finalize(
                $order,
                array_values(array_map(fn (array $upload): array => [
                    'document_name' => 'Comprobante de entrega (cargado por link)',
                    'file_path' => (string) $upload['file_path'],
                    'document_type_ids' => $typeIds,
                    'document_types' => [CoordinationServiceCoveredItemsFinalizer::MEDICATION_DELIVERY_RECEIPT_DOCUMENT_NAME],
                    'uploaded_at' => (string) ($upload['uploaded_at'] ?? now()->toDateTimeString()),
                ], $files)),
                $actor,
                OperationServiceOrderDocuments::ORIGIN_RECEIPT_LINK.' ('.self::recipientLabel($link).')',
                null,
                authorizedBySystemFlow: true,
            );

            $finalized[] = (string) $order->order_number;
        }

        return $finalized;
    }

    private static function notifyDoctor(TelemedicineReceiptUploadLink $link, array $names, array $finalizedOrders, bool $completed): void
    {
        $doctor = User::query()->find($link->created_by_user_id);

        if (! $doctor instanceof User) {
            return;
        }

        try {
            Notification::make()
                ->title($completed ? 'Comprobante recibido: caso finalizado' : 'Comprobante recibido')
                ->body(self::recipientLabel($link).' cargó el comprobante de '.implode(', ', $names).'.'
                    .($finalizedOrders !== [] ? ' Orden(es) '.implode(', ', $finalizedOrders).' finalizada(s).' : '')
                    .($completed ? '' : ' Aún faltan medicamentos por comprobar en el mismo link.'))
                ->icon(Heroicon::OutlinedCheckBadge)
                ->success()
                ->sendToDatabase($doctor);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private static function appendLog(TelemedicineReceiptUploadLink $link, string $description, string $actorName): void
    {
        $coordination = OperationCoordinationService::query()->lockForUpdate()->find($link->operation_coordination_service_id);

        if (! $coordination instanceof OperationCoordinationService) {
            return;
        }

        $previous = trim((string) ($coordination->observations ?? ''));
        $coordination->observations = $previous !== '' ? $previous."\n\n".$description : $description;
        $coordination->save();

        if (filled($coordination->telemedicine_case_id)) {
            ObservationCase::query()->create([
                'telemedicine_case_id' => $coordination->telemedicine_case_id,
                'description' => $description,
                'created_by' => mb_substr($actorName, 0, 255),
            ]);
        }

        OperationServiceOrderCoordinationSync::refreshCoordinationStatus($coordination->fresh() ?? $coordination);
    }

    private static function queueSend(TelemedicineReceiptUploadLink $link, string $url): void
    {
        $linkId = (int) $link->getKey();

        DB::afterCommit(static function () use ($linkId, $url): void {
            SendTelemedicineReceiptLinkJob::dispatch($linkId, $url);
        });
    }

    private static function shortPatientName(TelemedicineReceiptUploadLink $link): string
    {
        $coordination = OperationCoordinationService::query()->find($link->operation_coordination_service_id);
        $full = $coordination instanceof OperationCoordinationService ? trim((string) TelemedicinePatientDisplayName::forCoordination($coordination)) : '';
        $parts = array_values(array_filter(preg_split('/\s+/u', $full) ?: []));

        if ($parts === []) {
            return 'Paciente';
        }

        $first = mb_convert_case(mb_strtolower($parts[0]), MB_CASE_TITLE);
        $initial = isset($parts[1]) ? ' '.mb_strtoupper(mb_substr($parts[1], 0, 1)).'.' : '';

        return $first.$initial;
    }

    private static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
