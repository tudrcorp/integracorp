<?php

declare(strict_types=1);

namespace App\Http\Requests\ApiPartners;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Urgente nocturno que FarmaChat pasa a la guardia de MediChat. La autenticación del aliado ya la hizo el middleware.
 */
class FarmaChatUrgentRequest extends FormRequest
{
    public const REFERENCE_PATTERN = '/^FC-[A-Za-z0-9][A-Za-z0-9-]{0,59}$/';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reference' => ['required', 'string', 'regex:'.self::REFERENCE_PATTERN],
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+\s().-]{8,30}$/'],
            'name' => ['nullable', 'string', 'max:160'],
            'document_number' => ['nullable', 'string', 'regex:/^[0-9]{5,10}$/'],
            'summary' => ['nullable', 'string', 'max:3000'],
            'conversation_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reference.required' => 'Falta la referencia del caso de FarmaChat.',
            'reference.regex' => 'La referencia del caso no tiene el formato esperado (FC-…).',
            'phone.*' => 'El teléfono del paciente no es válido.',
            'document_number.regex' => 'La cédula debe tener solo números (5 a 10 dígitos).',
            'summary.max' => 'El resumen no puede pasar de 3000 caracteres.',
        ];
    }

    /**
     * Error en el mismo formato que el resto del API de aliados: {error, mensaje, campos}.
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'error' => 'datos_invalidos',
            'mensaje' => (string) $validator->errors()->first(),
            'campos' => $validator->errors()->toArray(),
        ], 422));
    }
}
