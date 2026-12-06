<?php

declare(strict_types=1);

namespace CorePanel\Support\FormBuilder;

use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

final class FormSubmissionValidator
{
    /**
     * @param  list<array<string, mixed>>  $schema
     * @return array<string, list<string>>
     */
    public function rules(array $schema): array
    {
        return $this->rulesForFields($schema);
    }

    /**
     * @param  list<array<string, mixed>>  $schema
     * @return array<string, string>
     */
    public function messages(array $schema, ?string $locale = null): array
    {
        return $this->messagesForFields($schema, $locale);
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, list<string>>
     */
    private function rulesForFields(array $fields, ?string $prefix = null): array
    {
        $rules = [];

        foreach ($fields as $field) {
            $name = (string) ($field['name'] ?? '');

            if ($name === '') {
                continue;
            }

            $key = $prefix === null ? $name : $prefix.'.'.$name;
            $type = (string) ($field['type'] ?? 'text');

            $customRules = array_values(array_map('strval', Arr::wrap($field['rules'] ?? [])));
            $required = ($field['required'] ?? false) === true || in_array('required', $customRules, true);
            $presence = $required ? 'required' : 'nullable';
            $multipleFiles = $type === 'file' && (bool) data_get($field, 'meta.multiple', false);

            if ($multipleFiles) {
                $containerRules = array_values(array_filter($customRules, $this->isContainerRule(...)));
                $rules[$key] = array_values(array_unique(['array', 'list', $presence, ...$containerRules]));
                $rules[$key.'.*'] = array_values(array_unique([
                    'required',
                    'file',
                    'max:'.(int) config('core-panel.files.max_upload_size', 10240),
                    ...array_diff($customRules, $containerRules, ['file']),
                ]));
            } else {
                $rules[$key] = array_values(array_unique([
                    ...$this->baseRulesForType($type, $field),
                    ...$customRules,
                    $presence,
                ]));
            }

            if ($type === 'multi-select') {
                $options = $this->optionValues($field);
                $rules[$key.'.*'] = $options !== [] ? ['required', (string) Rule::in($options)] : ['required', 'string'];
            }

            $nestedSchema = $field['schema'] ?? null;

            if (! is_array($nestedSchema)) {
                continue;
            }

            if ($type === 'group') {
                $rules = [...$rules, ...$this->rulesForFields($nestedSchema, $key)];

                continue;
            }

            if ($type === 'repeater') {
                $rules[$key] = array_values(array_unique([
                    ...($rules[$key] ?? []),
                    'array',
                ]));

                $rules[$key.'.*'] = ['array'];
                $rules = [...$rules, ...$this->rulesForFields($nestedSchema, $key.'.*')];
            }
        }

        return $rules;
    }

    private function isContainerRule(string $rule): bool
    {
        $name = strtolower(explode(':', $rule, 2)[0]);

        foreach (['required', 'present', 'missing', 'prohibited', 'exclude'] as $prefix) {
            if ($name === $prefix || str_starts_with($name, $prefix.'_')) {
                return true;
            }
        }

        return in_array($name, ['array', 'list', 'nullable', 'sometimes', 'filled', 'prohibits', 'bail'], true);
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, string>
     */
    private function messagesForFields(array $fields, ?string $locale = null, ?string $prefix = null): array
    {
        $messages = [];

        foreach ($fields as $field) {
            $name = (string) ($field['name'] ?? '');

            if ($name === '') {
                continue;
            }

            $key = $prefix === null ? $name : $prefix.'.'.$name;

            foreach ((array) ($field['validationMessageTranslations'] ?? []) as $rule => $translation) {
                $messages[$key.'.'.$rule] = $this->resolveTranslation($translation, $locale);
            }

            $nestedSchema = $field['schema'] ?? null;

            if (! is_array($nestedSchema)) {
                continue;
            }

            $type = (string) ($field['type'] ?? 'text');
            $nestedPrefix = $type === 'repeater' ? $key.'.*' : $key;

            $messages = [...$messages, ...$this->messagesForFields($nestedSchema, $locale, $nestedPrefix)];
        }

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return list<string>
     */
    private function baseRulesForType(string $type, array $field): array
    {
        $options = $this->optionValues($field);

        return match ($type) {
            'checkbox' => ['boolean'],
            'date', 'datetime' => ['date'],
            'email' => ['email'],
            'file' => ['file', 'max:'.(int) config('core-panel.files.max_upload_size', 10240)],
            'group' => ['array'],
            'multi-select' => ['array', 'list'],
            'number' => ['numeric'],
            'radio', 'select' => $options !== [] ? [(string) Rule::in($options)] : ['string'],
            'repeater' => ['array', 'list'],
            'text', 'textarea', 'password', 'hidden' => ['string'],
            default => ['string'],
        };
    }

    /**
     * @param  array<string, mixed>  $field
     * @return list<string>
     */
    private function optionValues(array $field): array
    {
        $options = $field['options'] ?? [];

        if (! is_array($options)) {
            return [];
        }

        if (array_is_list($options)) {
            return array_map(
                static fn (mixed $option): string => is_array($option)
                    ? (string) ($option['value'] ?? '')
                    : (string) $option,
                $options
            );
        }

        return array_map('strval', array_keys($options));
    }

    private function resolveTranslation(mixed $translation, ?string $locale = null): string
    {
        if (is_string($translation)) {
            return $translation;
        }

        if (! is_array($translation)) {
            return '';
        }

        $activeLocale = $locale ?? app()->getLocale();
        $defaultLocale = (string) config('core-panel.i18n.default_locale', 'de');
        $fallbackLocale = (string) config('core-panel.i18n.fallback_locale', 'en');

        return (string) ($translation[$activeLocale]
            ?? $translation[$defaultLocale]
            ?? $translation[$fallbackLocale]
            ?? reset($translation)
            ?? '');
    }
}
