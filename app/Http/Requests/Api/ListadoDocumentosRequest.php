<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class ListadoDocumentosRequest extends FormRequest
{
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
            'mine'   => ['nullable'],
            'fecha'  => ['nullable', 'date_format:Y-m-d'],
            'desde'  => ['nullable', 'date_format:Y-m-d'],
            'hasta'  => ['nullable', 'date_format:Y-m-d'],
            'estado' => ['nullable', 'string', 'max:30'],
            'limit'  => ['nullable', 'integer', 'min:1', 'max:500'],
        ];
    }
}
