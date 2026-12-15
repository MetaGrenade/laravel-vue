<?php

namespace App\Notifications;

use App\Models\DirectMessage;
use App\Models\User;
use App\Notifications\Concerns\DroppedWhenItsSubjectIsGone;
use App\Notifications\Concerns\SendsBroadcastsSynchronously;
use App\Notifications\Contracts\AboutContentThatCanBeTakenDown;
use App\Support\Mail\MailText;
use App\Support\Mail\SwitchableMail;
use App\Support\Notifications\RecordsForDigest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class DirectMessageReceived extends Notification implements AboutContentThatCanBeTakenDown, RecordsForDigest, ShouldQueue
{
    use DroppedWhenItsSubjectIsGone;
    use Queueable;
    use SendsBroadcastsSynchronously;

    /**
     * @param  array<int, string>  $channels
     */
    public function __construct(
        protected User $author,
        protected DirectMessage $message,
        protected array $channels = ['mail', 'database', 'push'],
    ) {}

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
        $name = (string) $this->author->nickname;
        // What somebody typed is made safe for the lines, which are read as Markdown (docs/email.md); the subject is not.
        $shown = MailText::inline($name);

        $message = (new MailMessage)
            ->subject(__('mail.direct_message.title', ['name' => $name]))
            ->greeting(MailText::greeting($notifiable))
            ->line(__('mail.direct_message.title', ['name' => $shown]))
            ->line(MailText::inline($this->excerpt()))
            ->action(__('mail.direct_message.action'), $this->url())
            ->line(__('mail.direct_message.reason', ['name' => $shown]));

        return SwitchableMail::mark($message);
    }

    public function toArray(object $notifiable): array
    {
        return $this->payload();
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->payload());
    }

    /**
     * @param  array<int, string>  $channels
     */
    public function withChannels(array $channels): self
    {
        $clone = clone $this;
        $clone->channels = $channels;

        return $clone;
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(): array
    {
        $name = (string) $this->author->nickname;

        return [
            'message_id' => $this->message->id,
            'author' => $name,
            'excerpt' => $this->excerpt(),
            'title' => __('mail.direct_message.title', ['name' => $name]),
            'url' => $this->url(),
            'created_at' => optional($this->message->created_at)->toIso8601String(),
        ];
    }

    private function url(): string
    {
        return route('messages.show', $this->author);
    }

    private function excerpt(): string
    {
        // The message is kept as text with its tags already taken out, so a `<` in it is one the member typed ("I <3 you"): `strip_tags`
        // would cut the preview there. Mail, bell and digest all escape it.
        $text = trim(preg_replace('/\s+/', ' ', (string) $this->message->body) ?? '');

        return Str::limit($text, 200);
    }
}
