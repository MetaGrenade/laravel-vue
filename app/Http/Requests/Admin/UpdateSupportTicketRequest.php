<?php

namespace App\Http\Requests\Admin;

use App\Rules\SupportAgent;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSupportTicketRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('support_ticket_category_id')) {
            $category = $this->input('support_ticket_category_id');

            if ($category === '' || $category === 'null') {
                $category = null;
            }

            $this->merge([
                'support_ticket_category_id' => $category !== null ? (int) $category : null,
            ]);
        }
    }

    public function authorize()
    {
        return $this->user()->can('support.acp.edit');
    }

    public function rules()
    {
        // Who may be given a ticket is only looked at for somebody who may give one: the rest are refused for that, and not told who is an agent.
        $assignee = ['nullable', 'integer', 'exists:users,id'];

        if ($this->user()?->can('support.acp.assign')) {
            $assignee[] = new SupportAgent($this->route('ticket')?->assigned_to);
        }

        return [
            'subject' => 'sometimes|required|string|max:255',
            'body' => 'sometimes|required|string|max:16000',
            'status' => 'sometimes|required|in:open,pending,closed',
            'priority' => 'in:low,medium,high',
            'assigned_to' => $assignee,
            'user_id' => 'sometimes|nullable|integer|exists:users,id',
            'support_ticket_category_id' => 'sometimes|nullable|integer|exists:support_ticket_categories,id',
            // etc...
        ];
    }
}
