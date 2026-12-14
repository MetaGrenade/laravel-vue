<?php

namespace App\Http\Requests;

use App\Models\SupportTicket;
use App\Rules\TextThatShows;
use App\Support\SupportAttachmentStorage;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class StorePublicSupportTicketMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $ticket = $this->route('ticket');

        return $ticket instanceof SupportTicket
            && (bool) $this->user()?->can('reply', $ticket);
    }

    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'min:3', 'max:5000', new TextThatShows],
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

    /**
     * A closed ticket has no reply form on its page (`canReply`), so a reply to one is refused here too: it would be a message on a ticket
     * that stays closed (so not among the open ones agents work through), while the people on it are mailed about it. The member
     * reopens the ticket first.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $ticket = $this->route('ticket');

            if ($ticket instanceof SupportTicket && $ticket->status === 'closed') {
                $validator->errors()->add('body', __('forms.support.closed_reply'));
            }
        });
    }
}
