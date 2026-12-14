<?php

namespace App\Http\Requests\Admin;

use App\Models\SupportTicket;
use App\Support\SupportAttachmentStorage;
use Illuminate\Foundation\Http\FormRequest;

class StoreSupportTicketMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $ticket = $this->route('ticket');

        return $ticket instanceof SupportTicket
            && $this->user()
            && $this->user()->can('support.acp.reply');
    }

    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'min:3', 'max:5000'],
            ...SupportAttachmentStorage::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return SupportAttachmentStorage::messages();
    }
}
