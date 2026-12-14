<?php

namespace App\Notifications;

use App\Events\SupportTicketDiscordMirror;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Notifications\Concerns\SendsBroadcastsSynchronously;
use App\Support\Mail\MailText;
use App\Support\Mail\SwitchableMail;
use App\Support\Text\PlainText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class TicketReplied extends Notification implements ShouldQueue
{
    use Queueable;
    use SendsBroadcastsSynchronously;

    /**
     * @param  array<int, string>  $channels
     */
    public function __construct(
        protected SupportTicket $ticket,
        protected SupportTicketMessage $message,
        protected string $audience = 'owner',
        protected array $channels = ['mail', 'database', 'push'],
    ) {
        $this->message->setRelation('ticket', $this->ticket);
        $this->message->loadMissing('author');
    }

    public function supportMirrorEvent(): SupportTicketDiscordMirror
    {
        return new SupportTicketDiscordMirror($this->ticket, 'reply', $this->message);
    }

    public function via(object $notifiable): array
    {
        return array_map(
            static fn (string $channel) => $channel === 'push' ? 'broadcast' : $channel,
            $this->channels,
        );
    }

    public function viaQueues(): array
    {
        return [
            'mail' => 'mail',
            'database' => 'default',
            'broadcast' => 'default',
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $authorName = $this->authorName();

        $subject = match ($this->audience) {
            'agent', 'team' => __('mail.support.replied.subject_agent', ['subject' => $this->ticket->subject]),
            default => __('mail.support.replied.subject_owner', ['subject' => $this->ticket->subject]),
        };

        $greeting = MailText::greeting($notifiable);

        $messageLines = match ($this->audience) {
            'agent', 'team' => [
                __('mail.support.replied.agent'),
                __('mail.support.from_line', ['from' => MailText::inline($authorName)]),
            ],
            default => [
                __('mail.support.replied.owner'),
                __('mail.support.replied.owner_follow_up'),
            ],
        };

        $mailMessage = (new MailMessage)
            ->subject($subject)
            ->greeting($greeting);

        foreach ($messageLines as $line) {
            $mailMessage->line($line);
        }

        if ($excerpt = $this->messageExcerpt()) {
            $mailMessage->line(__('mail.support.message_line', ['excerpt' => MailText::inline($excerpt)]));
        }

        $mailMessage
            ->action(__('mail.support.view_conversation'), $this->conversationUrlFor($notifiable))
            ->line(__('mail.support.thanks'));

        return SwitchableMail::mark($mailMessage);
    }

    public function toArray(object $notifiable): array
    {
        return $this->payload($notifiable);
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->payload($notifiable));
    }

    /**
     * @param  array<int, string>  $channels
     */
    public function withChannels(array $channels): self
    {
        $this->channels = $channels;

        return $this;
    }

    public function forAudience(string $audience): self
    {
        $this->audience = $audience;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(object $notifiable): array
    {
        return [
            'ticket_id' => $this->ticket->id,
            'ticket_subject' => $this->ticket->subject,
            'message_id' => $this->message->id,
            'message_author_id' => $this->message->user_id,
            'message_author_name' => $this->authorName(),
            'audience' => $this->audience,
            'title' => $this->title(),
            'thread_title' => $this->title(),
            'excerpt' => $this->databaseExcerpt(),
            'url' => $this->conversationUrlFor($notifiable),
            'created_at' => optional($this->message->created_at)->toIso8601String(),
        ];
    }

    protected function title(): string
    {
        return match ($this->audience) {
            'agent', 'team' => __('mail.support.replied.title_agent', ['subject' => $this->ticket->subject]),
            default => __('mail.support.replied.title_owner', ['subject' => $this->ticket->subject]),
        };
    }

    protected function databaseExcerpt(): string
    {
        if ($excerpt = $this->messageExcerpt()) {
            return $excerpt;
        }

        return match ($this->audience) {
            'agent', 'team' => __('mail.support.replied.excerpt_agent', ['name' => $this->authorName()]),
            default => __('mail.support.replied.owner'),
        };
    }

    protected function authorName(): string
    {
        $author = $this->message->author;

        return $author?->nickname ?? $author?->email ?? __('mail.support.support_member');
    }

    protected function messageExcerpt(): ?string
    {
        $body = $this->message->body;

        if (! $body) {
            return null;
        }

        $normalized = trim(preg_replace('/\s+/', ' ', PlainText::withoutTags($body)) ?? '');

        return $normalized !== '' ? Str::limit($normalized, 140) : null;
    }

    protected function conversationUrlFor(object $notifiable): string
    {
        $route = $notifiable instanceof User && $notifiable->can('support.acp.view')
            ? route('acp.support.tickets.show', ['ticket' => $this->ticket->id])
            : route('support.tickets.show', $this->ticket);

        return $route.'#message-'.$this->message->id;
    }
}
