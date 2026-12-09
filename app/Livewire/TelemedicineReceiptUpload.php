<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\TelemedicineReceiptUploadLink;
use App\Support\Telemedicine\TelemedicineReceiptUploadLinks;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportFileUploads\WithFileUploads;
use Throwable;

/**
 * Página pública (móvil y tablet) donde un tercero carga la foto del comprobante de entrega.
 * Sin usuario: la autorización es el token del link (hash en base, vencimiento, un uso por foto).
 */
class TelemedicineReceiptUpload extends Component
{
    use WithFileUploads;

    /** Intentos de carga por IP y link en un minuto. */
    private const MAX_ATTEMPTS_PER_MINUTE = 8;

    #[Locked]
    public string $token = '';

    /** @var list<int> */
    public array $selected = [];

    /** @var TemporaryUploadedFile|null */
    public $photo = null;

    /** @var array{uploaded_now: list<string>, finalized_orders: list<string>, completed: bool, pending: int}|null */
    public ?array $lastResult = null;

    public function mount(string $token): void
    {
        $this->token = $token;
        $link = $this->link();

        if ($link instanceof TelemedicineReceiptUploadLink) {
            TelemedicineReceiptUploadLinks::recordOpen($link);
            $this->selected = TelemedicineReceiptUploadLinks::pendingMedicationIds($link);
        }
    }

    public function updatedPhoto(): void
    {
        $this->resetErrorBag('photo');
        $this->validateOnly('photo', $this->photoRules());
    }

    public function removePhoto(): void
    {
        $this->photo = null;
        $this->resetErrorBag('photo');
    }

    public function uploadAnother(): void
    {
        $this->lastResult = null;
        $this->photo = null;
        $link = $this->link();
        $this->selected = $link instanceof TelemedicineReceiptUploadLink ? TelemedicineReceiptUploadLinks::pendingMedicationIds($link) : [];
    }

    public function submit(): void
    {
        $link = $this->link();

        if (! $link instanceof TelemedicineReceiptUploadLink) {
            return;
        }

        $key = 'receipt-link-upload:'.request()->ip().':'.substr(hash('sha256', $this->token), 0, 16);

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS_PER_MINUTE)) {
            $this->addError('photo', 'Demasiados intentos. Espere un minuto e intente de nuevo.');

            return;
        }

        RateLimiter::hit($key, 60);

        $this->validate([
            ...$this->photoRules(),
            'selected' => ['required', 'array', 'min:1'],
            'selected.*' => ['integer'],
        ], [
            'photo.required' => 'Tome la foto del comprobante o elija un archivo.',
            'photo.max' => 'El archivo no puede superar los 10 MB.',
            'photo.mimetypes' => 'El archivo debe ser una foto (JPG, PNG, HEIC) o un PDF.',
            'selected.required' => 'Marque al menos un medicamento que aparece en la foto.',
            'selected.min' => 'Marque al menos un medicamento que aparece en la foto.',
        ]);

        try {
            $result = TelemedicineReceiptUploadLinks::registerUpload(
                $link,
                $this->photo,
                array_map('intval', $this->selected),
                request()->ip(),
                (string) request()->userAgent(),
            );
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError(in_array($field, ['photo', 'selected'], true) ? $field : 'photo', (string) ($messages[0] ?? 'No se pudo cargar el comprobante.'));
            }

            return;
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('photo', 'No se pudo cargar el comprobante. Revise su conexión e intente de nuevo; no se cambió nada.');

            return;
        }

        $this->photo = null;
        $this->lastResult = $result;
        $this->selected = [];
    }

    public function render(): View
    {
        $link = $this->link();
        $state = $link instanceof TelemedicineReceiptUploadLink ? TelemedicineReceiptUploadLinks::state($link) : 'invalid';

        return view('livewire.telemedicine-receipt-upload', [
            'state' => $state,
            'view' => $link instanceof TelemedicineReceiptUploadLink ? TelemedicineReceiptUploadLinks::viewModel($link) : null,
            'stateMessage' => TelemedicineReceiptUploadLinks::stateMessage($state),
            'isImage' => $this->photo instanceof TemporaryUploadedFile && in_array((string) $this->photo->getMimeType(), ['image/jpeg', 'image/png', 'image/webp'], true),
        ])->layout('layouts.receipt-upload');
    }

    private function link(): ?TelemedicineReceiptUploadLink
    {
        // Siempre fresco: después de cargar una foto el estado cambia en la misma petición.
        return TelemedicineReceiptUploadLinks::findByToken($this->token);
    }

    /**
     * @return array<string, list<string>>
     */
    private function photoRules(): array
    {
        return [
            'photo' => ['required', 'file', 'max:'.TelemedicineReceiptUploadLinks::MAX_FILE_KB, 'mimetypes:'.implode(',', TelemedicineReceiptUploadLinks::ALLOWED_MIMES)],
        ];
    }
}
