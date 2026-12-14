<?php

declare(strict_types=1);

namespace App\Support\Affiliations\Certificates;

use App\Models\Affiliation;
use App\Models\AffiliationCorporate;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Schema;

/**
 * Contactos del reverso del carnet: teléfono de MediChat, de Coordinación y el
 * correo 24 h. Cada afiliación puede tener los suyos (los edita el analista en
 * el generador); sin editar, salen los de siempre. La emisión guarda la foto de
 * lo que imprimió.
 */
final class CarnetContacts
{
    public const MEDICHAT = 'medichat';

    public const COORDINATION = 'coordination';

    public const EMAIL = 'email';

    /** @var array{medichat: string, coordination: string, email: string} */
    public const DEFAULTS = [
        self::MEDICHAT => '+58 414-200 92 29',
        self::COORDINATION => '+58 424-213 21 12',
        self::EMAIL => '24h@tudrencasa.com',
    ];

    /** Teléfono legible: dígitos, espacios, guiones, paréntesis y un «+» inicial. */
    public const PHONE_REGEX = '/^\+?[0-9(][0-9 ()\-]{6,23}$/';

    public const PHONE_MAX = 24;

    public const EMAIL_MAX = 60;

    /**
     * Contactos completos a imprimir: lo guardado encima de los de siempre.
     *
     * @return array{medichat: string, coordination: string, email: string}
     */
    public static function resolve(mixed $stored): array
    {
        if (is_string($stored) && $stored !== '') {
            $stored = json_decode($stored, true);
        }
        $stored = is_array($stored) ? $stored : [];
        $out = self::DEFAULTS;

        foreach (array_keys(self::DEFAULTS) as $key) {
            $value = self::clean($stored[$key] ?? null);
            if ($value !== '') {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * Lo que se guarda en la afiliación: null si coincide con los de siempre, así
     * un cambio futuro de los números por defecto la alcanza.
     *
     * @return array{medichat: string, coordination: string, email: string}|null
     */
    public static function forStorage(mixed $input): ?array
    {
        $resolved = self::resolve($input);

        return $resolved === self::DEFAULTS ? null : $resolved;
    }

    /**
     * Valida lo que llega del formulario (el cliente no es confiable).
     *
     * @return list<string> mensajes en español; vacío si todo está bien
     */
    public static function errors(mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $errors = [];

        foreach ([self::MEDICHAT => 'MediChat', self::COORDINATION => 'Coordinación'] as $key => $label) {
            $phone = self::clean($input[$key] ?? null);
            if ($phone !== '' && (mb_strlen($phone) > self::PHONE_MAX || preg_match(self::PHONE_REGEX, $phone) !== 1)) {
                $errors[] = 'El teléfono de '.$label.' no es válido. Use solo números, espacios y guiones, por ejemplo +58 414-200 92 29.';
            }
        }

        $email = self::clean($input[self::EMAIL] ?? null);
        if ($email !== '' && (mb_strlen($email) > self::EMAIL_MAX || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $errors[] = 'El correo del carnet no es válido.';
        }

        return $errors;
    }

    /**
     * Valores para llenar el formulario al elegir la afiliación.
     *
     * @return array{medichat: string, coordination: string, email: string}
     */
    public static function forAffiliation(Affiliation|AffiliationCorporate|null $affiliation): array
    {
        if ($affiliation === null || ! self::columnExists($affiliation->getTable())) {
            return self::DEFAULTS;
        }

        return self::resolve($affiliation->getAttribute('carnet_contacts'));
    }

    /**
     * Guarda en la afiliación lo que se imprimió, sin tocar updated_at ni disparar
     * observers: no es un cambio de la afiliación en sí.
     */
    public static function rememberOn(Affiliation|AffiliationCorporate $affiliation, mixed $input): void
    {
        if (! self::columnExists($affiliation->getTable())) {
            return;
        }

        $value = self::forStorage($input);
        $current = self::forStorage($affiliation->getAttribute('carnet_contacts'));

        if ($value === $current) {
            return;
        }

        $affiliation->newQuery()->whereKey($affiliation->getKey())->update([
            'carnet_contacts' => $value === null ? null : json_encode($value, JSON_UNESCAPED_UNICODE),
        ]);
        $affiliation->setAttribute('carnet_contacts', $value);
        $affiliation->syncOriginalAttribute('carnet_contacts');
    }

    /**
     * Columna de la emisión, solo si ya existe: subir el código antes que la
     * migración no rompe el generador.
     *
     * @return array<string, array{medichat: string, coordination: string, email: string}>
     */
    public static function issueColumn(mixed $input): array
    {
        return self::columnExists('affiliation_certificate_issues')
            ? ['carnet_contacts' => self::resolve($input)]
            : [];
    }

    /**
     * Sección «Contactos del carnet» de los dos generadores. Los campos viven en
     * `carnet_contacts.*` del estado del formulario.
     */
    public static function formSection(callable $onChange): Section
    {
        $phone = fn (string $key, string $label): TextInput => TextInput::make('carnet_contacts.'.$key)
            ->label($label)
            ->tel()
            ->telRegex(self::PHONE_REGEX)
            ->maxLength(self::PHONE_MAX)
            ->placeholder(self::DEFAULTS[$key])
            ->required()
            ->live(onBlur: true)
            ->afterStateUpdated($onChange)
            ->validationMessages([
                'required' => 'Escriba el teléfono de '.$label.'.',
                'regex' => 'Use solo números, espacios y guiones, por ejemplo '.self::DEFAULTS[$key].'.',
            ]);

        return Section::make('Contactos del carnet')
            ->description('Salen en el reverso de cada carnet. Si los cambia, quedan guardados para esta afiliación.')
            ->icon(Heroicon::OutlinedPhone)
            ->columnSpanFull()
            ->collapsible()
            ->columns(3)
            ->visible(fn (Get $get): bool => filled($get('affiliation_id')))
            ->schema([
                $phone(self::MEDICHAT, 'MediChat'),
                $phone(self::COORDINATION, 'Coordinación'),
                TextInput::make('carnet_contacts.'.self::EMAIL)
                    ->label('Correo')
                    ->email()
                    ->maxLength(self::EMAIL_MAX)
                    ->placeholder(self::DEFAULTS[self::EMAIL])
                    ->required()
                    ->live(onBlur: true)
                    ->afterStateUpdated($onChange)
                    ->validationMessages([
                        'required' => 'Escriba el correo del carnet.',
                        'email' => 'Escriba un correo válido, por ejemplo '.self::DEFAULTS[self::EMAIL].'.',
                    ]),
            ]);
    }

    private static function clean(mixed $value): string
    {
        return is_scalar($value) ? trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '') : '';
    }

    private static function columnExists(string $table): bool
    {
        static $cache = [];

        return $cache[$table] ??= Schema::hasColumn($table, 'carnet_contacts');
    }
}
