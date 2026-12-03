<?php

namespace App\Http\Requests\Api;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'admin';
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('username') && $this->input('username') !== null) {
            $merge['username'] = strtolower(trim((string) $this->input('username')));
        }
        if ($this->has('email') && $this->input('email') !== null && trim((string) $this->input('email')) !== '') {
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
        $routeUser = $this->route('user');
        $userId = $routeUser instanceof User ? $routeUser->id : $routeUser;

        return [
            'name'      => ['sometimes', 'required', 'string', 'max:200'],
            'username'  => [
                'sometimes',
                'required',
                'string',
                'min:3',
                'max:60',
                'regex:/^[a-z0-9._-]+$/',
                Rule::unique('users', 'username')->ignore($userId),
            ],
            'email'     => [
                'sometimes',
                'nullable',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($userId),
            ],
            'password'  => ['nullable', 'string', 'min:8'],
            'role'      => ['sometimes', 'required', 'in:admin,conductor,counter'],
            'branch_id' => ['sometimes', 'nullable', 'exists:branches,id'],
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
