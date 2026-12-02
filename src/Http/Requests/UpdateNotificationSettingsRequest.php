<?php

declare(strict_types=1);

namespace CorePanel\Http\Requests;

use CorePanel\Support\Notifications\NotificationSettings;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class UpdateNotificationSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('settings.update') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'in_app_enabled' => ['sometimes', 'boolean'],
            'gotify_enabled' => ['required', 'boolean'],
            'gotify_url' => ['nullable', 'required_if:gotify_enabled,true', 'url:http,https', 'max:2048', 'not_regex:/[?#@]/'],
            'gotify_token' => ['nullable', 'string', 'max:4096'],
            'clear_gotify_token' => ['sometimes', 'boolean'],
            'mail_enabled' => ['required', 'boolean'],
            'mail_recipients' => ['present', 'array', 'max:20', 'required_if:mail_enabled,true'],
            'mail_recipients.*' => ['required', 'email', 'max:254', 'distinct'],
        ];
    }

    protected function failedValidation(ValidatorContract $validator): void
    {
        $this->request->remove('gotify_token');
        $this->json()->remove('gotify_token');
        request()->request->remove('gotify_token');
        request()->json()->remove('gotify_token');
        parent::failedValidation($validator);
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->boolean('gotify_enabled') && ($this->boolean('clear_gotify_token')
                || (blank($this->input('gotify_token')) && ! app(NotificationSettings::class)->payload()['has_gotify_token']))) {
                $validator->errors()->add('gotify_token', __('core-panel::notifications.token_required'));
            }
        }];
    }
}
