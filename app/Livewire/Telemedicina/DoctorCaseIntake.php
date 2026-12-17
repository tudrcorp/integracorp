<?php

declare(strict_types=1);

namespace App\Livewire\Telemedicina;

use App\Filament\Telemedicina\Resources\TelemedicineCases\TelemedicineCaseResource;
use App\Models\City;
use App\Models\Country;
use App\Models\State;
use App\Models\User;
use App\Support\Telemedicine\DoctorCaseIntake as Intake;
use App\Support\Telemedicine\TelemedicinePatientDataEditor;
use App\Support\Telemedicine\TelemedicinePatientIdentity;
use Filament\Schemas\Components\Actions;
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

    /** @var array<string, array<string, mixed>> lo elegido en el buscador, resuelto (por petición) */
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
            ->modalDescription('Busque al paciente por cédula o por nombre. Si no existe, regístrelo; luego cree el caso y asígnelo a usted o a un médico de su equipo.')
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
                Select::make('selection')
                    ->label('Paciente')
                    ->placeholder('Cédula o nombre del paciente')
                    ->searchable()
                    ->allowHtml()
                    ->native(false)
                    ->searchDebounce(400)
                    ->getSearchResultsUsing(fn (?string $search): array => Intake::searchOptions($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => ($label = Intake::selectionLabel($value)) !== null ? e($label) : null)
                    ->searchPrompt('Escriba la cédula o el nombre (mínimo 3 caracteres).')
                    ->searchingMessage('Buscando en pacientes, afiliados y Nuevos Negocios…')
                    ->noSearchResultsMessage('Sin resultados. Si es un paciente nuevo, escriba su cédula para registrarlo.')
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Set $set, mixed $state) => $this->prefillFromSelection($set, $state))
                    ->helperText('Busca en pacientes de telemedicina, afiliados individuales, corporativos y Nuevos Negocios. El nombre puede ir en cualquier orden.')
                    ->validationMessages(['required' => 'Busque y elija al paciente.']),
                Html::make(fn (Get $get): HtmlString => $this->lookupHtml($get('selection'))),

                Select::make('affiliate_sex')
                    ->label('Sexo del paciente')
                    ->options(TelemedicinePatientIdentity::canonicalSexOptions())
                    ->native(false)
                    ->required()
                    ->visible(fn (Get $get): bool => ($this->lookup($get('selection'))['affiliate']['needs_sex'] ?? false) === true)
                    ->helperText('La afiliación no tiene el sexo registrado.'),

                $this->patientDataSection(),

                Section::make('Datos del paciente nuevo')
                    ->description(fn (Get $get): string => $this->status($get('selection')) === 'inactive'
                        ? 'Su afiliación no está vigente: quedará registrado como paciente particular. Revise los datos traídos de la afiliación y complete los que faltan.'
                        : 'Quedará registrado como paciente particular (sin afiliación).')
                    ->icon(Heroicon::OutlinedUser)
                    ->visible(fn (Get $get): bool => in_array($this->status($get('selection')), ['new', 'inactive'], true))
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
                    ->visible(fn (Get $get): bool => $this->canCreateCase($get('selection')))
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

        if (! $this->canCreateCase($data['selection'] ?? null)) {
            Notification::make()->title('No se puede crear el caso')->body('Busque y elija al paciente, o escriba una cédula válida para registrarlo.')->danger()->send();
            $action->halt();

            return;
        }

        if ($this->status($data['selection'] ?? null) === 'affiliate') {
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
                .(($result['data_changes'] ?? []) !== [] ? 'Datos corregidos: '.implode(', ', array_column($result['data_changes'], 'label')).'. ' : '')
                .(($result['other_open_cases'] ?? []) !== [] ? 'El paciente tiene otros casos abiertos: '.implode(', ', $result['other_open_cases']).'. ' : '')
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
    private function lookup(mixed $selection): array
    {
        $selection = is_string($selection) ? trim($selection) : '';

        if ($selection === '') {
            return ['status' => 'empty'];
        }

        return $this->lookups[$selection] ??= Intake::resolve($selection);
    }

    private function status(mixed $selection): string
    {
        return (string) $this->lookup($selection)['status'];
    }

    private function canCreateCase(mixed $selection): bool
    {
        return in_array($this->status($selection), ['new', 'affiliate', 'patient', 'inactive'], true);
    }

    /**
     * Afiliación no vigente: trae sus datos al formulario de paciente nuevo para no reescribirlos.
     */
    private function prefillFromSelection(Set $set, mixed $selection): void
    {
        $lookup = $this->lookup($selection);
        $prefill = match ($lookup['status']) {
            'patient' => TelemedicinePatientDataEditor::prefillForPatient($lookup['patient']),
            'affiliate' => TelemedicinePatientDataEditor::prefillForAffiliate($lookup['affiliate']),
            default => array_fill_keys(TelemedicinePatientDataEditor::FIELDS, null),
        };

        foreach ($prefill as $field => $value) {
            $set($field, $value);
        }

        if ($lookup['status'] !== 'inactive') {
            return;
        }

        foreach ($lookup['prefill'] as $field => $value) {
            if ($value !== null) {
                $set($field, $value);
            }
        }
    }

    private function lookupHtml(mixed $selection): HtmlString
    {
        $lookup = $this->lookup($selection);
        $box = fn (string $tone, string $html): HtmlString => new HtmlString('<div role="status" style="padding: 12px 14px; border-radius: 12px; border: 1px solid color-mix(in oklab, var(--'.$tone.'-500) 35%, transparent); background: color-mix(in oklab, var(--'.$tone.'-500) 8%, transparent); font-size: 14px; line-height: 1.45">'.$html.'</div>');
        $sources = ['individual' => 'individual', 'corporate' => 'corporativo', 'associate' => 'de Nuevos Negocios'];

        return match ($lookup['status']) {
            'empty' => new HtmlString(''),
            'invalid' => $box('warning', 'No se encontró ese registro. Búsquelo de nuevo, o escriba una cédula válida (al menos 5 números) para registrarlo.'),
            'new' => $box('primary', '<strong>No hay paciente ni afiliado con la cédula '.e($lookup['document']).'.</strong> Complete sus datos para registrarlo.'),
            'inactive' => $box('warning', '<strong>'.e($lookup['prefill']['full_name']).'</strong> · C.I. '.e($lookup['document'])
                .'<br>Su afiliación '.e($sources[$lookup['source']] ?? '').' no está vigente ('.e($lookup['affiliation_status']).'): se registrará como paciente particular.'),
            'affiliate' => $box('success', '<strong>'.e($lookup['affiliate']['name']).'</strong> es afiliado '.e($sources[$lookup['affiliate']['type']] ?? '').' activo'
                .(filled($lookup['affiliate']['plan']) ? ($lookup['affiliate']['type'] === 'associate' ? ' · '.e($lookup['affiliate']['plan']) : ' · Plan '.e($lookup['affiliate']['plan'])) : '')
                .'.<br>Se registrará como paciente con su afiliación; solo falta el caso.'),
            'patient' => $box($lookup['open_cases']->isEmpty() ? 'success' : 'warning', '<strong>'.e($lookup['patient']->full_name).'</strong> · C.I. '.e($lookup['patient']->nro_identificacion)
                .(filled($lookup['patient']->age) ? ' · '.e((string) $lookup['patient']->age).' años' : '')
                .(filled($lookup['patient']->type_affiliation) ? ' · '.e($lookup['patient']->type_affiliation) : ' · Particular')
                .'<br>Paciente registrado: solo falta el caso.'
                .$this->openCasesHtml($lookup['open_cases'])),
            default => new HtmlString(''),
        };
    }

    /**
     * Aviso (no bloqueo) de los casos que el paciente ya tiene abiertos, con enlace a cada uno.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\TelemedicineCase>  $cases
     */
    private function openCasesHtml(\Illuminate\Support\Collection $cases): string
    {
        if ($cases->isEmpty()) {
            return '';
        }

        $items = $cases->take(5)->map(fn ($case): string => '<li><a href="'.e(TelemedicineCaseResource::getUrl('view', ['record' => $case->id])).'" style="font-weight: 600; text-decoration: underline">'.e($case->code).'</a> · '.e($case->status)
            .(filled($case->telemedicineDoctor?->full_name) ? ' · '.e($case->telemedicineDoctor->full_name) : '')
            .' · '.e($case->created_at?->format('d/m/Y') ?? '').'</li>')->implode('');
        $more = $cases->count() > 5 ? '<li>y '.($cases->count() - 5).' más</li>' : '';

        return '<div style="margin-top: 8px"><strong>Tiene '.$cases->count().' caso'.($cases->count() === 1 ? '' : 's').' abierto'.($cases->count() === 1 ? '' : 's').'.</strong> Puede crear otro; si es el mismo motivo, gestione el existente.'
            .'<ul style="margin: 4px 0 0 18px; list-style: disc">'.$items.$more.'</ul></div>';
    }

    /**
     * «Datos del paciente»: lo encontrado (paciente o afiliado), para que el médico lo corrija. Solo
     * datos de la persona; la afiliación no se toca.
     */
    private function patientDataSection(): Section
    {
        return Section::make('Datos del paciente')
            ->description('Revíselos y corrija lo que haga falta. Se guardan con el caso o con «Guardar datos del paciente», y cada cambio queda en la bitácora.')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->collapsible()
            ->visible(fn (Get $get): bool => in_array($this->status($get('selection')), ['patient', 'affiliate'], true))
            ->schema([
                Grid::make(['default' => 1, 'md' => 3])->schema([
                    TextInput::make('pd_full_name')->label('Nombre y apellido')->maxLength(255)->columnSpan(['md' => 2]),
                    TextInput::make('pd_nro_identificacion')->label('Cédula')->maxLength(20),
                    DatePicker::make('pd_birth_date')->label('Fecha de nacimiento')->native(false)->displayFormat('d/m/Y')->maxDate(now())->live(),
                    Select::make('pd_sex')->label('Sexo')->options(TelemedicinePatientIdentity::canonicalSexOptions())->native(false)
                        ->visible(fn (Get $get): bool => ($this->lookup($get('selection'))['affiliate']['needs_sex'] ?? false) !== true),
                    TextInput::make('pd_phone')->label('Teléfono')->tel()->maxLength(255),
                    TextInput::make('pd_email')->label('Correo')->email()->maxLength(255),
                    TextInput::make('pd_phone_contact')->label('Teléfono de contacto')->tel()->maxLength(255),
                    TextInput::make('pd_email_contact')->label('Correo de contacto')->email()->maxLength(255),
                    Select::make('pd_country_id')->label('País')->options(fn (): array => $this->countries())->searchable()->live()->afterStateUpdated(function (Set $set): void {
                        $set('pd_state_id', null);
                        $set('pd_city_id', null);
                    }),
                    Select::make('pd_state_id')->label('Estado')->options(fn (Get $get): array => $this->states($get('pd_country_id')))->searchable()->live()->afterStateUpdated(fn (Set $set) => $set('pd_city_id', null)),
                    Select::make('pd_city_id')->label('Ciudad')->options(fn (Get $get): array => $this->cities($get('pd_country_id'), $get('pd_state_id')))->searchable(),
                    Textarea::make('pd_address')->label('Dirección')->rows(2)->maxLength(2000)->columnSpanFull(),
                ]),
                Section::make('Representante')
                    ->description('Obligatorio si el paciente es menor de edad.')
                    ->compact()
                    ->visible(fn (Get $get): bool => TelemedicinePatientDataEditor::representativesEnabled() && ($this->isMinor($get('pd_birth_date')) || filled($get('pd_re_full_name'))))
                    ->schema([
                        Grid::make(['default' => 1, 'md' => 2])->schema([
                            TextInput::make('pd_re_full_name')->label('Nombre y apellido')->maxLength(255),
                            TextInput::make('pd_re_nro_identificacion')->label('Cédula')->maxLength(30),
                            TextInput::make('pd_re_phone')->label('Teléfono')->tel()->maxLength(255),
                            Select::make('pd_re_relationship')->label('Parentesco')->options(TelemedicinePatientDataEditor::RELATIONSHIPS)->native(false),
                            TextInput::make('pd_re_email')->label('Correo (opcional)')->email()->maxLength(255),
                        ]),
                    ]),
                Actions::make([
                    Action::make('savePatientData')
                        ->label('Guardar datos del paciente')
                        ->icon(Heroicon::OutlinedCheck)
                        ->color('gray')
                        ->action(fn (Get $get, Set $set) => $this->savePatientData($get, $set)),
                ])->key('patientDataActions')->alignEnd(),
            ]);
    }

    /**
     * Guarda solo las correcciones, sin crear caso. La ventana sigue abierta.
     */
    private function savePatientData(Get $get, Set $set): void
    {
        $user = $this->user();

        if (! $user instanceof User || Intake::doctorFor($user) === null) {
            abort(403);
        }

        $data = ['selection' => $get('selection'), 'sex' => $get('affiliate_sex')];

        foreach (TelemedicinePatientDataEditor::FIELDS as $field) {
            $data[$field] = $get($field);
        }

        try {
            $result = Intake::savePatientData($user, $data);
        } catch (ValidationException $exception) {
            Notification::make()->title('No se guardaron los datos')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

            return;
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->title('No se guardaron los datos')->body('Ocurrió un error inesperado y no se guardó nada. Intente de nuevo.')->danger()->send();

            return;
        }

        $this->lookups = [];

        if ($result['changes'] === [] && ! $result['patient_created']) {
            Notification::make()->title('Sin cambios')->body('Los datos del paciente ya estaban así.')->info()->send();

            return;
        }

        // Si era un afiliado, ahora es paciente: se elige su ficha y se recargan sus datos.
        $set('selection', 'patient:'.$result['patient']->id);
        $this->prefillFromSelection($set, 'patient:'.$result['patient']->id);

        Notification::make()
            ->title('Datos del paciente guardados')
            ->body(($result['patient_created'] ? 'Paciente registrado con su afiliación. ' : '')
                .($result['changes'] !== [] ? 'Corregido: '.implode(', ', array_column($result['changes'], 'label')).'. Quedó en la bitácora.' : ''))
            ->success()
            ->send();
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
