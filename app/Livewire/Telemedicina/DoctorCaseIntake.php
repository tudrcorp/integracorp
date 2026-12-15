<?php

declare(strict_types=1);

namespace App\Livewire\Telemedicina;

use App\Filament\Telemedicina\Resources\TelemedicineCases\TelemedicineCaseResource;
use App\Models\City;
use App\Models\Country;
use App\Models\State;
use App\Models\User;
use App\Support\Telemedicine\DoctorCaseIntake as Intake;
use App\Support\Telemedicine\TelemedicinePatientIdentity;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;
use Throwable;

/**
 * Ventana «Crear/Asignar Paciente» del panel de Telemedicina (óvalo de la barra superior, solo
 * médicos). La lógica y las reglas viven en {@see Intake}.
 */
class DoctorCaseIntake extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    /** @var array<string, array<string, mixed>> búsqueda por cédula (por petición) */
    private array $lookups = [];

    #[On('telemedicine-doctor-intake-open')]
    public function open(): void
    {
        if (Intake::doctorFor($this->user()) === null) {
            return;
        }

        $this->mountAction('intake');
    }

    public function intakeAction(): Action
    {
        return Action::make('intake')
            ->label('Crear/Asignar Paciente')
            ->modalHeading('Crear/Asignar Paciente')
            ->modalDescription('Busque al paciente por cédula. Si no existe, regístrelo; luego cree el caso y asígnelo a usted o a un médico de su equipo.')
            ->modalIcon(Heroicon::OutlinedUserPlus)
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel('Crear caso')
            ->visible(fn (): bool => Intake::doctorFor($this->user()) !== null)
            ->fillForm(fn (): array => [
                'doctor_id' => Intake::doctorFor($this->user())?->id,
                'address_mode' => 'patient',
                'country_id' => 189,
                'attention_country_id' => 189,
                'ambulanceParking' => false,
            ])
            ->schema([
                TextInput::make('document')
                    ->label('Cédula del paciente')
                    ->placeholder('Ej.: 12345678')
                    ->prefixIcon(Heroicon::OutlinedIdentification)
                    ->required()
                    ->maxLength(20)
                    ->autofocus()
                    ->live(debounce: 500)
                    ->helperText('Búsqueda por cédula exacta, sin puntos.')
                    ->validationMessages(['required' => 'Escriba la cédula.']),
                Html::make(fn (Get $get): HtmlString => $this->lookupHtml($get('document'))),

                Select::make('affiliate_sex')
                    ->label('Sexo del paciente')
                    ->options(TelemedicinePatientIdentity::canonicalSexOptions())
                    ->native(false)
                    ->required()
                    ->visible(fn (Get $get): bool => ($this->lookup($get('document'))['affiliate']['needs_sex'] ?? false) === true)
                    ->helperText('La afiliación no tiene el sexo registrado.'),

                Section::make('Datos del paciente nuevo')
                    ->description('Quedará registrado como paciente particular (sin afiliación).')
                    ->icon(Heroicon::OutlinedUser)
                    ->visible(fn (Get $get): bool => $this->status($get('document')) === 'new')
                    ->schema([
                        Grid::make(['default' => 1, 'md' => 3])->schema([
                            TextInput::make('full_name')->label('Nombre y apellido')->required()->maxLength(255)->columnSpan(['md' => 2]),
                            DatePicker::make('birth_date')->label('Fecha de nacimiento')->native(false)->displayFormat('d/m/Y')->maxDate(now())->required()->live(),
                            Select::make('sex')->label('Sexo')->options(TelemedicinePatientIdentity::canonicalSexOptions())->native(false)->required(),
                            TextInput::make('phone')->label('Teléfono')->tel()->required()->maxLength(30)->placeholder('Ej.: +584141234567'),
                            TextInput::make('email')->label('Correo (opcional)')->email()->maxLength(255),
                            Select::make('country_id')->label('País')->options(fn (): array => $this->countries())->searchable()->required()->live()->afterStateUpdated(function (Set $set): void {
                                $set('state_id', null);
                                $set('city_id', null);
                            }),
                            Select::make('state_id')->label('Estado')->options(fn (Get $get): array => $this->states($get('country_id')))->searchable()->required()->live()->afterStateUpdated(fn (Set $set) => $set('city_id', null)),
                            Select::make('city_id')->label('Ciudad')->options(fn (Get $get): array => $this->cities($get('country_id'), $get('state_id')))->searchable()->required(),
                            Textarea::make('address')->label('Dirección')->rows(2)->required()->maxLength(2000)->columnSpanFull(),
                        ]),
                        Section::make('Representante (paciente menor de edad)')
                            ->visible(fn (Get $get): bool => $this->isMinor($get('birth_date')))
                            ->schema([
                                Grid::make(['default' => 1, 'md' => 2])->schema([
                                    TextInput::make('re_full_name')->label('Nombre y apellido')->required()->maxLength(255),
                                    TextInput::make('re_nro_identificacion')->label('Cédula')->required()->maxLength(20),
                                    TextInput::make('re_phone')->label('Teléfono')->tel()->required()->maxLength(30),
                                    Select::make('re_relationship')->label('Parentesco')->options(['MADRE' => 'MADRE', 'PADRE' => 'PADRE', 'TUTOR LEGAL' => 'TUTOR LEGAL', 'ABUELO' => 'ABUELO', 'ABUELA' => 'ABUELA', 'OTRO' => 'OTRO'])->native(false)->required(),
                                    TextInput::make('re_email')->label('Correo (opcional)')->email()->maxLength(255),
                                ]),
                            ]),
                    ]),

                Section::make('Caso')
                    ->icon(Heroicon::OutlinedClipboardDocumentList)
                    ->visible(fn (Get $get): bool => $this->canCreateCase($get('document')))
                    ->schema([
                        Textarea::make('reason')
                            ->label('Motivo de la consulta')
                            ->rows(3)
                            ->required()
                            ->minLength(5)
                            ->maxLength(2000)
                            ->validationMessages(['required' => 'Escriba el motivo.', 'min' => 'Explique un poco más (mínimo 5 caracteres).']),
                        Select::make('doctor_id')
                            ->label('Asignar a')
                            ->options(fn (): array => ($doctor = Intake::doctorFor($this->user())) !== null ? Intake::assignableDoctors($doctor) : [])
                            ->searchable()
                            ->native(false)
                            ->required()
                            ->helperText('Usted o un médico de su equipo. Si es otro médico, le llega el aviso de caso asignado.'),
                        Radio::make('address_mode')
                            ->label('Dirección de atención')
                            ->options(['patient' => 'La registrada del paciente', 'other' => 'Otra dirección'])
                            ->inline()
                            ->required()
                            ->live(),
                        Grid::make(['default' => 1, 'md' => 3])
                            ->visible(fn (Get $get): bool => $get('address_mode') === 'other')
                            ->schema([
                                Select::make('attention_country_id')->label('País')->options(fn (): array => $this->countries())->searchable()->required()->live()->afterStateUpdated(function (Set $set): void {
                                    $set('attention_state_id', null);
                                    $set('attention_city_id', null);
                                }),
                                Select::make('attention_state_id')->label('Estado')->options(fn (Get $get): array => $this->states($get('attention_country_id')))->searchable()->required()->live()->afterStateUpdated(fn (Set $set) => $set('attention_city_id', null)),
                                Select::make('attention_city_id')->label('Ciudad')->options(fn (Get $get): array => $this->cities($get('attention_country_id'), $get('attention_state_id')))->searchable()->required(),
                                Textarea::make('attention_address')->label('Dirección de atención')->rows(2)->required()->maxLength(2000)->columnSpan(['md' => 2]),
                                TextInput::make('attention_phone')->label('Teléfono en esa dirección')->tel()->required()->maxLength(30),
                            ]),
                        Toggle::make('ambulanceParking')->label('Hay estacionamiento para ambulancia'),
                    ]),
            ])
            ->action(function (array $data, Action $action): void {
                $this->submit($data, $action);
            });
    }

    public function render(): View
    {
        return view('livewire.telemedicina.doctor-case-intake');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function submit(array $data, Action $action): void
    {
        $user = $this->user();

        if (! $user instanceof User || Intake::doctorFor($user) === null) {
            abort(403);
        }

        $limiterKey = 'doctor-case-intake:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($limiterKey, 10)) {
            Notification::make()->title('Espere un momento')->body('Creó varios casos seguidos. Intente de nuevo en '.RateLimiter::availableIn($limiterKey).' s.')->warning()->send();
            $action->halt();

            return;
        }

        if (! $this->canCreateCase($data['document'] ?? null)) {
            Notification::make()->title('No se puede crear el caso')->body($this->blockedMessage($data['document'] ?? null))->danger()->send();
            $action->halt();

            return;
        }

        if ($this->status($data['document'] ?? null) === 'affiliate') {
            $data['sex'] = $data['affiliate_sex'] ?? null;
        }

        try {
            $result = Intake::register($user, $data);
        } catch (ValidationException $exception) {
            Notification::make()->title('Revise los datos')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();
            $action->halt();

            return;
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->title('No se pudo crear el caso')->body('Ocurrió un error inesperado y no se guardó nada. Intente de nuevo.')->danger()->send();
            $action->halt();

            return;
        }

        RateLimiter::hit($limiterKey, 60);

        $case = $result['case'];
        $doctor = Intake::doctorFor($user);
        $toSelf = (int) $case->telemedicine_doctor_id === (int) $doctor?->id;

        Notification::make()
            ->title('Caso '.$case->code.' creado')
            ->body(($result['patient_created'] ? ($result['linked_affiliation'] ? 'Paciente registrado con su afiliación. ' : 'Paciente registrado. ') : '')
                .($toSelf ? 'El caso quedó asignado a usted.' : 'El caso quedó asignado a '.($case->telemedicineDoctor?->full_name ?? 'el médico elegido').' y se le envió el aviso.'))
            ->success()
            ->send();

        if ($toSelf) {
            $this->redirect(TelemedicineCaseResource::getUrl('view', ['record' => $case]), navigate: true);
        }
    }

    private function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function lookup(mixed $document): array
    {
        $document = is_string($document) ? trim($document) : '';

        if ($document === '') {
            return ['status' => 'empty'];
        }

        return $this->lookups[$document] ??= Intake::lookup($document);
    }

    private function status(mixed $document): string
    {
        return (string) $this->lookup($document)['status'];
    }

    private function canCreateCase(mixed $document): bool
    {
        $lookup = $this->lookup($document);

        return match ($lookup['status']) {
            'new', 'affiliate' => true,
            'patient' => ($lookup['open_case'] ?? null) === null,
            default => false,
        };
    }

    private function blockedMessage(mixed $document): string
    {
        $lookup = $this->lookup($document);

        return match ($lookup['status']) {
            'patient' => 'El paciente ya tiene el caso abierto '.($lookup['open_case']->code ?? '').'. Gestione ese caso.',
            'invalid' => 'Escriba una cédula válida.',
            default => 'Escriba la cédula del paciente.',
        };
    }

    private function lookupHtml(mixed $document): HtmlString
    {
        $lookup = $this->lookup($document);
        $box = fn (string $tone, string $html): HtmlString => new HtmlString('<div role="status" style="padding: 12px 14px; border-radius: 12px; border: 1px solid color-mix(in oklab, var(--'.$tone.'-500) 35%, transparent); background: color-mix(in oklab, var(--'.$tone.'-500) 8%, transparent); font-size: 14px; line-height: 1.45">'.$html.'</div>');

        return match ($lookup['status']) {
            'empty' => new HtmlString(''),
            'invalid' => $box('warning', 'Escriba una cédula válida (al menos 5 números).'),
            'new' => $box('primary', '<strong>No hay paciente ni afiliado con la cédula '.e($lookup['document']).'.</strong> Complete sus datos para registrarlo.'),
            'affiliate' => $box('success', '<strong>'.e($lookup['affiliate']['name']).'</strong> es afiliado '.($lookup['affiliate']['type'] === 'individual' ? 'individual' : 'corporativo').' activo'
                .(filled($lookup['affiliate']['plan']) ? ' · Plan '.e($lookup['affiliate']['plan']) : '')
                .'.<br>Se registrará como paciente con su afiliación; solo falta el caso.'),
            'patient' => $lookup['open_case'] !== null
                ? $box('danger', '<strong>'.e($lookup['patient']->full_name).'</strong> ya tiene el caso abierto <strong>'.e($lookup['open_case']->code).'</strong> ('.e($lookup['open_case']->status).'). '
                    .'No se crea otro: <a href="'.e(TelemedicineCaseResource::getUrl('view', ['record' => $lookup['open_case']->id])).'" style="font-weight: 600; text-decoration: underline">abrir ese caso</a>.')
                : $box('success', '<strong>'.e($lookup['patient']->full_name).'</strong> · C.I. '.e($lookup['patient']->nro_identificacion)
                    .(filled($lookup['patient']->age) ? ' · '.e((string) $lookup['patient']->age).' años' : '')
                    .(filled($lookup['patient']->type_affiliation) ? ' · '.e($lookup['patient']->type_affiliation) : ' · Particular')
                    .'<br>Paciente registrado: solo falta el caso.'),
            default => new HtmlString(''),
        };
    }

    private function isMinor(mixed $birthDate): bool
    {
        if (blank($birthDate)) {
            return false;
        }

        try {
            return \Illuminate\Support\Carbon::parse((string) $birthDate)->age < 18;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<int, string>
     */
    private function countries(): array
    {
        return once(fn (): array => Country::query()->orderBy('name')->pluck('name', 'id')->all());
    }

    /**
     * @return array<int, string>
     */
    private function states(mixed $countryId): array
    {
        return blank($countryId) ? [] : State::query()->where('country_id', (int) $countryId)->orderBy('definition')->pluck('definition', 'id')->all();
    }

    /**
     * @return array<int, string>
     */
    private function cities(mixed $countryId, mixed $stateId): array
    {
        return blank($stateId) ? [] : City::query()->where('country_id', (int) $countryId)->where('state_id', (int) $stateId)->orderBy('definition')->limit(1000)->pluck('definition', 'id')->all();
    }
}
