<?php

namespace App\Http\Requests\Admin;

use App\Rules\ValidDateInterval;
use App\Support\SupportSlaConfiguration;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSupportSlaRequest extends FormRequest
{
    protected const PRIORITY_ORDER = [
        'low' => 0,
        'medium' => 1,
        'high' => 2,
    ];

    public function authorize(): bool
    {
        return (bool) $this->user()?->can('support.acp.edit');
    }

    protected function prepareForValidation(): void
    {
        $input = $this->all();

        foreach (SupportSlaConfiguration::PRIORITIES as $priority) {
            foreach (["priority_escalations.$priority.after", "priority_escalations.$priority.to", "reassign_after.$priority"] as $field) {
                $value = data_get($input, $field);

                // A list is left as it was sent, for the rules to refuse.
                if ($value !== null && ! is_array($value)) {
                    $value = trim((string) $value);
                    data_set($input, $field, $value === '' ? null : $value);
                }
            }
        }

        $this->replace($input);
    }

    public function rules(): array
    {
        $rules = [
            'priority_escalations' => ['required', 'array'],
            'reassign_after' => ['required', 'array'],
        ];

        foreach (SupportSlaConfiguration::PRIORITIES as $priority) {
            $afterKey = "priority_escalations.$priority.after";
            $toKey = "priority_escalations.$priority.to";
            $reassignKey = "reassign_after.$priority";

            $rules[$afterKey] = ['nullable', 'string', 'max:255', 'required_with:'.$toKey, new ValidDateInterval];

            $allowedTargets = array_filter(
                array_keys(self::PRIORITY_ORDER),
                fn (string $candidate) => self::PRIORITY_ORDER[$candidate] > self::PRIORITY_ORDER[$priority]
            );

            $targetRules = ['nullable'];
            if (! empty($allowedTargets)) {
                $targetRules[] = Rule::in($allowedTargets);
                $targetRules[] = 'required_with:'.$afterKey;
            } else {
                $targetRules[] = Rule::prohibitedIf(fn () => filled($this->input($afterKey)));
            }

            $rules[$toKey] = $targetRules;

            $rules[$reassignKey] = ['nullable', 'string', 'max:255', new ValidDateInterval];
        }

        return $rules;
    }
}
