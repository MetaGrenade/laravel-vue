<?php

namespace App\Http\Requests\Admin;

use App\Rules\SupportAgent;
use App\Support\Http\RequestText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSupportTeamRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('name')) {
            $this->merge([
                'name' => trim(RequestText::input($this, 'name')),
            ]);
        }

        if ($this->has('member_ids')) {
            $this->merge([
                'member_ids' => $this->normalizeIdsArray($this->input('member_ids')),
            ]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()->can('support_teams.acp.edit');
    }

    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('support_teams', 'name')->ignore($this->route('team')),
            ],
            // Who is in the team already stays, whatever they can do today; only who is added has to be an agent.
            'member_ids' => ['array', new SupportAgent($this->route('team')?->members()->pluck('users.id')->all() ?? [])],
            'member_ids.*' => ['integer', 'exists:users,id'],
        ];
    }

    /**
     * @return array<int, int>
     */
    private function normalizeIdsArray(mixed $value): array
    {
        if ($value === null || $value === '' || $value === 'null') {
            return [];
        }

        if (! is_array($value)) {
            $value = [$value];
        }

        return collect($value)
            ->filter(fn ($id) => $id !== null && $id !== '' && $id !== 'null')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
