<?php

declare(strict_types=1);

namespace CorePanel\Http\Requests;

use CorePanel\Support\Notifications\PersonalNotifications;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdatePersonalNotificationPreferencesRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $gotifyServer = app(PersonalNotifications::class)->gotifyServerUrl();
        $rules = [
            'gotify_token' => ['nullable', 'string', 'max:4096', 'not_regex:/\s/', Rule::prohibitedIf(
                $gotifyServer === null,
            )],
            'gotify_server' => ['exclude_without:gotify_token', 'required_with:gotify_token', 'string', Rule::in([$gotifyServer])],
            'clear_gotify_token' => ['sometimes', 'boolean'],
        ];

        foreach (PersonalNotifications::EVENTS as $event) {
            $rules[$event] = ['required', 'array:in_app,mail,gotify'];
            $rules[$event.'.in_app'] = ['required', 'boolean'];
            $rules[$event.'.mail'] = ['required', 'boolean'];
            $rules[$event.'.gotify'] = ['sometimes', 'boolean'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['gotify_server.in' => __('core-panel::notifications.gotify_server_changed')];
    }

    protected function failedValidation(Validator $validator): void
    {
        foreach ([$this, request()] as $request) {
            $request->request->remove('gotify_token');
            $request->json()->remove('gotify_token');
            $request->query->remove('gotify_token');
        }
        parent::failedValidation($validator);
    }
}
