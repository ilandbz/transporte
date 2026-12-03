<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'admin';
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->filled('username')) {
            $merge['username'] = strtolower(trim((string) $this->input('username')));
        }
        if ($this->filled('email')) {
            $merge['email'] = strtolower(trim((string) $this->input('email')));
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name'      => ['required', 'string', 'max:200'],
            'username'  => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9._-]+$/', 'unique:users,username'],
            'email'     => ['nullable', 'email', 'max:255', 'unique:users,email'],
            'password'  => ['required', 'string', 'min:8'],
            'role'      => ['required', 'in:admin,conductor,counter'],
            'branch_id' => ['nullable', 'exists:branches,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'username.regex'  => 'El nombre de usuario solo puede contener letras, números, punto, guion y guion bajo (sin espacios).',
            'username.unique' => 'Ese nombre de usuario ya está en uso.',
            'email.unique'    => 'Ese correo electrónico ya está registrado.',
        ];
    }
}
