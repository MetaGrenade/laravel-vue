<?php

namespace App\Events;

use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Support\Text\PlainText;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A reply is out in the thread: the people reading it are told so live.
 *
 * It is sent in the request that posted the reply, and it is a nicety: the reply is in the thread, and in the notices and the
 * reputation that follow it, whether or not this reaches anyone. `ShouldRescue` lets a live update that fails (Pusher cannot be reached,
 * does not answer, or refuses the call) be reported instead of ending that request in an error page, after the reply was saved and
 * before the files, the reputation and the Discord crosspost that come after it (docs/realtime.md).
 */
class ForumPostCreated implements ShouldBroadcastNow, ShouldRescue
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(
        public ForumThread $thread,
        public ForumPost $post,
    ) {
        $this->thread->loadMissing('board:id,slug');
        $this->post->loadMissing('author:id,nickname,avatar_path');
    }

    public function broadcastOn(): array
    {
        return [
            new PresenceChannel('forum.threads.'.$this->thread->id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'ForumPostCreated';
    }

    public function broadcastWith(): array
    {
        $boardSlug = $this->thread->board?->slug ?? $this->thread->board->slug;

        return [
            'thread_id' => $this->thread->id,
            'thread_title' => $this->thread->title,
            'post' => [
                'id' => $this->post->id,
                'author' => [
                    'id' => $this->post->author?->id,
                    'nickname' => $this->post->author?->nickname,
                    'avatar_url' => $this->post->author?->avatar_url,
                ],
                'excerpt' => PlainText::excerpt($this->post->body, 160),
                'created_at' => optional($this->post->created_at)->toIso8601String(),
                'url' => route('forum.threads.show', [
                    'board' => $boardSlug,
                    'thread' => $this->thread->slug,
                ]).'#post-'.$this->post->id,
            ],
        ];
    }
}
