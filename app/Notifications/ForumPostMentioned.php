<?php

namespace App\Notifications;

use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Notifications\Concerns\DroppedWhenItsSubjectIsGone;
use App\Notifications\Concerns\SendsBroadcastsSynchronously;
use App\Notifications\Contracts\AboutContentThatCanBeTakenDown;
use App\Support\Mail\MailText;
use App\Support\Mail\SwitchableMail;
use App\Support\Notifications\RecordsForDigest;
use App\Support\Text\PlainText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ForumPostMentioned extends Notification implements AboutContentThatCanBeTakenDown, RecordsForDigest, ShouldQueue
{
    use DroppedWhenItsSubjectIsGone;
    use Queueable;
    use SendsBroadcastsSynchronously;

    /**
     * @param  array<int, string>  $channels
     */
    public function __construct(
        protected ForumThread $thread,
        protected ForumPost $post,
        protected array $channels = ['mail', 'database', 'push'],
    ) {
        $this->thread->setRelation('latestPost', $this->post);
    }

    public function contentThatCanBeTakenDown(): ?Model
    {
        return $this->post;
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
        $url = route('forum.threads.show', [
            'board' => $this->thread->board?->slug ?? $this->thread->board->slug,
            'thread' => $this->thread->slug,
        ]).'#post-'.$this->post->id;

        $message = (new MailMessage)
            ->subject(__('mail.forum.post_mentioned.title', ['title' => $this->thread->title]))
            ->greeting(MailText::greeting($notifiable))
            ->line(__('mail.forum.post_mentioned.line'))
            ->line(MailText::inline(PlainText::excerpt($this->post->body, 200)))
            ->action(__('mail.forum.post_mentioned.action'), $url);

        return SwitchableMail::mark($message);
    }

    public function toArray(object $notifiable): array
    {
        return $this->payload(__('mail.forum.post_mentioned.title', ['title' => $this->thread->title]));
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->payload(__('mail.forum.post_mentioned.title', ['title' => $this->thread->title])));
    }

    /**
     * Limit the notification delivery channels.
     *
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
    protected function payload(string $title): array
    {
        $excerpt = PlainText::excerpt($this->post->body, 140);

        return [
            'thread_id' => $this->thread->id,
            'thread_title' => $this->thread->title,
            'post_id' => $this->post->id,
            'excerpt' => $excerpt,
            'title' => $title,
            'url' => route('forum.threads.show', [
                'board' => $this->thread->board?->slug ?? $this->thread->board->slug,
                'thread' => $this->thread->slug,
            ]).'#post-'.$this->post->id,
            'created_at' => optional($this->post->created_at)->toIso8601String(),
        ];
    }
}
