<?php

declare(strict_types=1);

namespace App\Filament\Business\Pages;

use UnitEnum;
use App\Support\Filament\BusinessPanelNavigationGroups;
use App\Models\CrmDocument;
use App\Models\CrmQuickReply;
use App\Models\CrmTag;
use App\Models\User;
use App\Support\CrmInbox\CrmInboxAreas;
use App\Support\CrmInbox\CrmInboxLibrary;
use App\Support\CrmInbox\CrmInboxSupervisor;
use App\Support\CrmInbox\CrmInboxTags;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;
use Throwable;

/**
 * Biblioteca de Atención WhatsApp: respuestas rápidas y documentos aprobados que el analista usa
 * desde el chat. La administra el supervisor del panel. Sin área: sirve en todas las bandejas.
 */
class BibliotecaAtencion extends Page implements HasTable
{
    use InteractsWithTable;

    /**
     * @var array<string, string>
     */
    public const TABS = [
        'respuestas' => 'Respuestas rápidas',
        'documentos' => 'Documentos',
        'etiquetas' => 'Etiquetas',
    ];

    protected static ?string $navigationLabel = 'Biblioteca de atención';

    protected static ?string $title = 'Biblioteca de atención';

    protected static ?string $slug = 'biblioteca-atencion';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    protected static string|UnitEnum|null $navigationGroup = BusinessPanelNavigationGroups::ARM_CRM;

    protected static ?int $navigationSort = 3;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected string $view = 'filament.crm.pages.biblioteca-atencion';

    #[Url(as: 'tab')]
    public string $tab = 'respuestas';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && CrmInboxSupervisor::can($user, static::panelKey());
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function panelKey(): string
    {
        return 'business';
    }

    public function boot(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function mount(): void
    {
        if (! isset($this->tabs()[$this->tab])) {
            $this->tab = 'respuestas';
        }
    }

    /**
     * Pestañas que ve este usuario. «Etiquetas» solo la administra el SUPERADMIN.
     *
     * @return array<string, string>
     */
    public function tabs(): array
    {
        $tabs = self::TABS;

        if (! CrmInboxTags::canManage(Auth::user() instanceof User ? Auth::user() : null) || ! CrmInboxTags::ready()) {
            unset($tabs['etiquetas']);
        }

        return $tabs;
    }

    public function selectTab(string $tab): void
    {
        $this->tab = isset($this->tabs()[$tab]) ? $tab : 'respuestas';
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        if ($this->tab === 'etiquetas' && isset($this->tabs()['etiquetas'])) {
            return $this->tagsTable($table);
        }

        $documents = $this->tab === 'documentos';
        $areas = CrmInboxAreas::forPanel(static::panelKey());

        return $table
            ->query(fn (): Builder => ($documents ? CrmDocument::query() : CrmQuickReply::query())
                ->where(fn (Builder $query) => $query->whereNull('area')->orWhereIn('area', $areas)))
            ->defaultSort('sort')
            ->paginated([25, 50])
            ->emptyStateHeading($documents ? 'Sin documentos todavía' : 'Sin respuestas rápidas todavía')
            ->emptyStateDescription($documents
                ? 'Sube los PDF que el equipo envía a diario: cuadro de beneficios, red de clínicas, condiciones.'
                : 'Mientras no cargues ninguna, la bandeja usa las tres de respaldo. Carga las frases que el equipo repite.')
            ->columns($documents ? $this->documentColumns() : $this->replyColumns())
            ->headerActions([$documents ? $this->createDocumentAction() : $this->createReplyAction()])
            ->recordActions([
                $documents ? $this->editDocumentAction() : $this->editReplyAction(),
                $this->toggleAction(),
                $this->deleteAction($documents),
            ]);
    }

    /**
     * @return list<TextColumn|IconColumn>
     */
    private function replyColumns(): array
    {
        return [
            TextColumn::make('label')->label('Nombre')->searchable()->weight('bold'),
            TextColumn::make('body')->label('Texto')->searchable()->limit(90)->wrap(),
            TextColumn::make('area')->label('Área')->formatStateUsing(fn (?string $state): string => $state !== null ? CrmInboxAreas::label($state) : 'Todas')->placeholder('Todas'),
            TextColumn::make('uses')->label('Usos')->numeric()->sortable(),
            TextColumn::make('sort')->label('Orden')->numeric()->sortable(),
            IconColumn::make('active')->label('Activa')->boolean(),
        ];
    }

    /**
     * @return list<TextColumn|IconColumn>
     */
    private function documentColumns(): array
    {
        return [
            TextColumn::make('title')->label('Título')->searchable()->weight('bold'),
            TextColumn::make('description')->label('Descripción')->searchable()->limit(80)->wrap()->placeholder('—'),
            TextColumn::make('filename')->label('Archivo')->limit(40),
            TextColumn::make('size')->label('Tamaño')->formatStateUsing(fn (?int $state): string => number_format(max(1, intdiv((int) $state, 1024)), 0, ',', '.').' KB'),
            TextColumn::make('area')->label('Área')->formatStateUsing(fn (?string $state): string => $state !== null ? CrmInboxAreas::label($state) : 'Todas')->placeholder('Todas'),
            TextColumn::make('uses')->label('Envíos')->numeric()->sortable(),
            IconColumn::make('active')->label('Activo')->boolean(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function areaOptions(): array
    {
        $options = [];

        foreach (CrmInboxAreas::forPanel(static::panelKey()) as $area) {
            $options[$area] = CrmInboxAreas::label($area);
        }

        return $options;
    }

    /**
     * @return list<mixed>
     */
    private function replySchema(): array
    {
        return [
            TextInput::make('label')->label('Nombre corto')->helperText('Así la busca el analista al escribir «/».')->required()->maxLength(60),
            Textarea::make('body')->label('Texto')->required()->maxLength(1000)->rows(4)
                ->helperText('Puedes usar {cliente} (primer nombre del cliente), {analista} (tu nombre) y {propuesta} (número y monto de la última propuesta).'),
            Select::make('area')->label('Área')->options($this->areaOptions())->placeholder('Todas las áreas')->native(false),
            TextInput::make('sort')->label('Orden')->numeric()->minValue(0)->maxValue(999)->default(0)->helperText('Menor sale primero.'),
            Toggle::make('active')->label('Activa')->default(true),
        ];
    }

    /**
     * @return list<mixed>
     */
    private function documentSchema(bool $creating): array
    {
        return [
            TextInput::make('title')->label('Título')->helperText('Es el texto que ve el cliente con el PDF.')->required()->maxLength(80),
            TextInput::make('description')->label('Descripción para el analista')->maxLength(200),
            FileUpload::make('path')
                ->label('PDF')
                ->disk(CrmInboxLibrary::DISK)
                ->directory(CrmInboxLibrary::DIRECTORY)
                ->visibility('private')
                ->acceptedFileTypes(['application/pdf'])
                ->maxSize(intdiv(CrmInboxLibrary::MAX_BYTES, 1024))
                ->storeFileNamesIn('filename')
                ->required($creating)
                ->helperText('Solo PDF, hasta 8 MB.'.($creating ? '' : ' Sube uno nuevo solo si quieres reemplazarlo.')),
            Select::make('area')->label('Área')->options($this->areaOptions())->placeholder('Todas las áreas')->native(false),
            TextInput::make('sort')->label('Orden')->numeric()->minValue(0)->maxValue(999)->default(0),
            Toggle::make('active')->label('Activo')->default(true),
        ];
    }

    private function createReplyAction(): Action
    {
        return Action::make('createReply')
            ->label('Nueva respuesta')
            ->icon('heroicon-o-plus')
            ->modalHeading('Nueva respuesta rápida')
            ->schema($this->replySchema())
            ->action(function (array $data): void {
                CrmQuickReply::query()->create([
                    ...$this->replyData($data),
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id(),
                ]);

                Notification::make()->title('Respuesta guardada')->body('Ya aparece en la bandeja al escribir «/».')->success()->send();
            });
    }

    private function editReplyAction(): Action
    {
        return Action::make('editReply')
            ->label('Editar')
            ->icon('heroicon-o-pencil-square')
            ->modalHeading('Editar respuesta rápida')
            ->fillForm(fn (CrmQuickReply $record): array => $record->only(['label', 'body', 'area', 'sort', 'active']))
            ->schema($this->replySchema())
            ->action(function (CrmQuickReply $record, array $data): void {
                $record->update([...$this->replyData($data), 'updated_by' => Auth::id()]);

                Notification::make()->title('Respuesta actualizada')->success()->send();
            });
    }

    private function createDocumentAction(): Action
    {
        return Action::make('createDocument')
            ->label('Subir documento')
            ->icon('heroicon-o-arrow-up-tray')
            ->modalHeading('Nuevo documento aprobado')
            ->schema($this->documentSchema(true))
            ->action(function (array $data): void {
                $file = $this->documentFile($data);

                if ($file === null) {
                    Notification::make()->title('El archivo no es un PDF válido')->body('Súbelo de nuevo.')->danger()->send();

                    return;
                }

                CrmDocument::query()->create([
                    ...$this->documentData($data),
                    ...$file,
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id(),
                ]);

                Notification::make()->title('Documento guardado')->body('El analista ya puede enviarlo desde el chat.')->success()->send();
            });
    }

    private function editDocumentAction(): Action
    {
        return Action::make('editDocument')
            ->label('Editar')
            ->icon('heroicon-o-pencil-square')
            ->modalHeading('Editar documento')
            ->fillForm(fn (CrmDocument $record): array => [...$record->only(['title', 'description', 'area', 'sort', 'active']), 'path' => null])
            ->schema($this->documentSchema(false))
            ->action(function (CrmDocument $record, array $data): void {
                $old = (string) $record->path;
                $file = filled($data['path'] ?? null) ? $this->documentFile($data) : [];

                if ($file === null) {
                    Notification::make()->title('El archivo no es un PDF válido')->body('El documento anterior sigue igual.')->danger()->send();

                    return;
                }

                DB::transaction(fn () => $record->update([...$this->documentData($data), ...$file, 'updated_by' => Auth::id()]));

                if ($file !== [] && $old !== $file['path'] && CrmInboxLibrary::safePath($old)) {
                    Storage::disk(CrmInboxLibrary::DISK)->delete($old);
                }

                Notification::make()->title('Documento actualizado')->success()->send();
            });
    }

    private function toggleAction(): Action
    {
        return Action::make('toggle')
            ->label(fn (Model $record): string => $record->getAttribute('active') ? 'Desactivar' : 'Activar')
            ->icon(fn (Model $record): string => $record->getAttribute('active') ? 'heroicon-o-eye-slash' : 'heroicon-o-eye')
            ->color('gray')
            ->action(function (Model $record): void {
                $record->forceFill(['active' => ! $record->getAttribute('active'), 'updated_by' => Auth::id()])->save();
            });
    }

    private function deleteAction(bool $documents): Action
    {
        return Action::make('delete')
            ->label('Eliminar')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading($documents ? '¿Eliminar este documento?' : '¿Eliminar esta respuesta?')
            ->modalDescription($documents
                ? 'Deja de aparecer en el chat y se borra el PDF. Lo ya enviado a clientes no cambia. Si solo quieres ocultarlo, desactívalo.'
                : 'Deja de aparecer en el chat. Si solo quieres ocultarla, desactívala.')
            ->modalSubmitActionLabel('Eliminar')
            ->action(function (Model $record) use ($documents): void {
                $path = $documents ? (string) $record->getAttribute('path') : '';
                $record->delete();

                if ($documents && CrmInboxLibrary::safePath($path)) {
                    Storage::disk(CrmInboxLibrary::DISK)->delete($path);
                }

                Notification::make()->title('Eliminado')->success()->send();
            });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function replyData(array $data): array
    {
        return [
            'label' => trim((string) $data['label']),
            'body' => trim((string) $data['body']),
            'area' => $this->area($data['area'] ?? null),
            'sort' => max(0, min(999, (int) ($data['sort'] ?? 0))),
            'active' => (bool) ($data['active'] ?? true),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function documentData(array $data): array
    {
        $description = trim((string) ($data['description'] ?? ''));

        return [
            'title' => trim((string) $data['title']),
            'description' => $description !== '' ? $description : null,
            'area' => $this->area($data['area'] ?? null),
            'sort' => max(0, min(999, (int) ($data['sort'] ?? 0))),
            'active' => (bool) ($data['active'] ?? true),
        ];
    }

    private function tagsTable(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => CrmTag::query()->withCount([
                'envelopes as open_count' => fn (Builder $query) => $query->whereNull('closed_at')->whereNull('released_at'),
                'envelopes as total_count',
            ]))
            ->defaultSort('name')
            ->paginated([25, 50])
            ->emptyStateHeading('Sin etiquetas todavía')
            ->emptyStateDescription('Crea las etiquetas que el equipo usará para ubicar conversaciones: «Urgente», «Espera pago», «Récipe vencido»…')
            ->columns([
                TextColumn::make('name')->label('Etiqueta')->searchable()->sortable()
                    ->formatStateUsing(fn (CrmTag $record): HtmlString => self::tagChip((string) $record->name, (string) $record->color)),
                TextColumn::make('color')->label('Color')->formatStateUsing(fn (?string $state): string => CrmInboxTags::COLORS[CrmInboxTags::color($state)]['label']),
                TextColumn::make('open_count')->label('Conversaciones abiertas')->numeric()->sortable(),
                TextColumn::make('total_count')->label('Total (con historial)')->numeric()->sortable(),
                TextColumn::make('updated_at')->label('Actualizada')->since()->sortable(),
            ])
            ->headerActions([$this->createTagAction()])
            ->recordActions([$this->editTagAction(), $this->deleteTagAction()]);
    }

    /**
     * @return list<mixed>
     */
    private function tagSchema(): array
    {
        $options = [];

        foreach (CrmInboxTags::COLORS as $key => $color) {
            $options[$key] = self::tagChip($color['label'], $key);
        }

        return [
            TextInput::make('name')
                ->label('Nombre')
                ->required()
                ->maxLength(CrmInboxTags::NAME_MAX)
                ->placeholder('Urgente, Espera pago, Récipe vencido…')
                ->helperText('Corto y claro: así lo ve el analista en la lista de conversaciones.'),
            Radio::make('color')
                ->label('Color')
                ->options($options)
                ->default('blue')
                ->required()
                ->inline()
                ->in(array_keys(CrmInboxTags::COLORS)),
        ];
    }

    private function createTagAction(): Action
    {
        return Action::make('createTag')
            ->label('Nueva etiqueta')
            ->icon('heroicon-o-plus')
            ->modalHeading('Nueva etiqueta')
            ->modalDescription('Queda disponible para todos los analistas, en las tres bandejas.')
            ->visible(fn (): bool => CrmInboxTags::canManage($this->viewer()))
            ->schema($this->tagSchema())
            ->action(function (array $data, Action $action): void {
                abort_unless(CrmInboxTags::canManage($this->viewer()), 403);
                $name = $this->validTagName($data, null, $action);

                try {
                    CrmTag::query()->create([
                        'name' => $name,
                        'color' => CrmInboxTags::color($data['color'] ?? null),
                        'created_by' => Auth::id(),
                        'updated_by' => Auth::id(),
                    ]);
                } catch (UniqueConstraintViolationException) {
                    $this->duplicateTag($name, $action);
                }

                Notification::make()->title('Etiqueta creada')->body('Los analistas ya pueden ponerla en sus conversaciones.')->success()->send();
            });
    }

    private function editTagAction(): Action
    {
        return Action::make('editTag')
            ->label('Editar')
            ->icon('heroicon-o-pencil-square')
            ->modalHeading('Editar etiqueta')
            ->modalDescription('El cambio se ve al momento en todas las conversaciones que la tienen.')
            ->visible(fn (): bool => CrmInboxTags::canManage($this->viewer()))
            ->fillForm(fn (CrmTag $record): array => ['name' => $record->name, 'color' => CrmInboxTags::color($record->color)])
            ->schema($this->tagSchema())
            ->action(function (CrmTag $record, array $data, Action $action): void {
                abort_unless(CrmInboxTags::canManage($this->viewer()), 403);
                $name = $this->validTagName($data, (int) $record->getKey(), $action);

                try {
                    $record->update([
                        'name' => $name,
                        'color' => CrmInboxTags::color($data['color'] ?? null),
                        'updated_by' => Auth::id(),
                    ]);
                } catch (UniqueConstraintViolationException) {
                    $this->duplicateTag($name, $action);
                }

                Notification::make()->title('Etiqueta actualizada')->success()->send();
            });
    }

    private function deleteTagAction(): Action
    {
        return Action::make('deleteTag')
            ->label('Eliminar')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn (): bool => CrmInboxTags::canManage($this->viewer()))
            ->requiresConfirmation()
            ->modalHeading(fn (CrmTag $record): string => '¿Eliminar la etiqueta «'.$record->name.'»?')
            ->modalDescription(function (CrmTag $record): string {
                $usage = CrmInboxTags::usage((int) $record->getKey());

                if ($usage['total'] === 0) {
                    return 'Nadie la está usando. Deja de aparecer para los analistas.';
                }

                return 'La tienen '.$usage['open'].' '.($usage['open'] === 1 ? 'conversación abierta' : 'conversaciones abiertas')
                    .($usage['total'] > $usage['open'] ? ' y '.($usage['total'] - $usage['open']).' del historial' : '')
                    .'. Se quitará de todas y no se puede deshacer.';
            })
            ->modalSubmitActionLabel('Eliminar')
            ->action(function (CrmTag $record): void {
                abort_unless(CrmInboxTags::canManage($this->viewer()), 403);

                DB::transaction(function () use ($record): void {
                    DB::table('crm_handoff_envelope_tag')->where('crm_tag_id', $record->getKey())->delete();
                    $record->delete();
                });

                Notification::make()->title('Etiqueta eliminada')->body('Se quitó de todas las conversaciones.')->success()->send();
            });
    }

    /**
     * Nombre limpio y sin repetir. Si no sirve, avisa y deja el formulario abierto.
     *
     * @param  array<string, mixed>  $data
     */
    private function validTagName(array $data, ?int $ignoreId, Action $action): string
    {
        $name = CrmInboxTags::name((string) ($data['name'] ?? ''));

        if ($name === '') {
            Notification::make()->title('Escribe el nombre de la etiqueta')->danger()->send();
            $action->halt();
        }

        if (CrmInboxTags::nameTaken($name, $ignoreId)) {
            $this->duplicateTag($name, $action);
        }

        return $name;
    }

    private function duplicateTag(string $name, Action $action): never
    {
        Notification::make()->title('Ya existe una etiqueta «'.$name.'»')->body('Usa otro nombre o edita la que ya existe.')->danger()->send();
        $action->halt();

        throw new \LogicException('halt');
    }

    private function viewer(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    /**
     * Chip con el color de la etiqueta, igual al que ve el analista en la bandeja.
     */
    public static function tagChip(string $name, ?string $color): HtmlString
    {
        return new HtmlString(sprintf(
            '<span style="display:inline-flex;align-items:center;max-width:100%%;padding:2px 10px;border-radius:9999px;background:%s;color:#fff;font-size:12px;font-weight:600;line-height:18px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">%s</span>',
            e(CrmInboxTags::hex($color)),
            e($name),
        ));
    }

    /**
     * Comprueba en el disco que lo subido es un PDF dentro de la carpeta de la biblioteca.
     *
     * @param  array<string, mixed>  $data
     * @return array{path: string, filename: string, size: int}|null
     */
    private function documentFile(array $data): ?array
    {
        $path = is_array($data['path'] ?? null) ? (string) (array_values($data['path'])[0] ?? '') : (string) ($data['path'] ?? '');

        if (! CrmInboxLibrary::safePath($path)) {
            return null;
        }

        try {
            $disk = Storage::disk(CrmInboxLibrary::DISK);
            $size = $disk->size($path);
            $head = substr((string) $disk->get($path), 0, 4);
        } catch (Throwable) {
            return null;
        }

        if ($head !== '%PDF' || $size <= 0 || $size > CrmInboxLibrary::MAX_BYTES) {
            $disk->delete($path);

            return null;
        }

        $filename = trim((string) ($data['filename'] ?? ''));

        return [
            'path' => $path,
            'filename' => mb_substr($filename !== '' ? $filename : basename($path), 0, 120),
            'size' => (int) $size,
        ];
    }

    private function area(mixed $value): ?string
    {
        return is_string($value) && in_array($value, CrmInboxAreas::forPanel(static::panelKey()), true) ? $value : null;
    }
}
