<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class AnularTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('motivo'))) {
            $this->merge([
                'motivo' => trim((string) $this->input('motivo')),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'motivo' => ['required', 'string', 'min:5', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'motivo.required' => 'El motivo de anulación es obligatorio.',
            'motivo.string'   => 'El motivo de anulación debe ser texto válido.',
            'motivo.min'      => 'El motivo de anulación debe tener al menos 5 caracteres.',
            'motivo.max'      => 'El motivo de anulación no puede superar los 255 caracteres.',
        ];
    }
}
