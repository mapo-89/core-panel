<?php

declare(strict_types=1);

namespace CorePanel\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateMailServerSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('settings.update') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'host' => ['required', 'string', 'max:253', 'not_regex:/[\s\/@?#]/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'encryption' => ['required', 'in:starttls,tls,none'],
            'username' => ['nullable', 'string', 'max:255', 'not_regex:/[\r\n]/'],
            'password' => ['nullable', 'string', 'max:4096'],
            'clear_password' => ['sometimes', 'boolean'],
            'from_address' => ['required', 'email', 'max:254'],
            'from_name' => ['nullable', 'string', 'max:255', 'not_regex:/[\r\n]/'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        $this->request->remove('password');
        $this->json()->remove('password');
        request()->request->remove('password');
        request()->json()->remove('password');
        parent::failedValidation($validator);
    }
}
