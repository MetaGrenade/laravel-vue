<?php

namespace App\Models;

use App\Casts\SanitizedHtml;
use App\Support\Forum\ForumAttachments;
use App\Support\Forum\ThreadSolutions;
use App\Support\Moderation\CanBeTakenDown;
use App\Support\Text\PlainText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A reply in a forum thread (the first post of a thread is one too).
 *
 * A reply that automatic moderation has caught is *held* (`held_at`, docs/automod.md): out of sight of everybody but its author and
 * the moderators until one approves it. So that nothing that lists, counts or searches replies has to remember that, a global scope
 * leaves held replies out of every query; what needs them asks `withoutGlobalScope(ForumPost::VISIBLE)`.
 */
class ForumPost extends Model implements CanBeTakenDown
{
    use HasFactory;
    use SoftDeletes;

    /** The name of the global scope that leaves held replies out. */
    public const VISIBLE = 'visible';

    protected $fillable = [
        'forum_thread_id',
        'user_id',
        'body',
        'edited_at',
    ];

    /**
     * `body_text` is for the search to read; no page or API response needs it, and it is as long as the body.
     */
    protected $hidden = ['body_text'];

    protected $casts = [
        'body' => SanitizedHtml::class.':forum',
        'edited_at' => 'datetime',
        'held_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(self::VISIBLE, fn (Builder $query) => $query->whereNull($query->getModel()->qualifyColumn('held_at')));

        // The body is HTML as the sanitiser stores it (`don&#039;t`, `</p><p>`); the search of a board reads the words of it, which are
        // made here, when the body is written.
        static::saving(function (ForumPost $post): void {
            if ($post->isDirty('body')) {
                $post->setAttribute('body_text', PlainText::of($post->body));
            }
        });

        // A soft delete does not clear the thread's foreign key. A query delete skips this and has to call forget() itself.
        static::deleting(function (ForumPost $post): void {
            app(ThreadSolutions::class)->forget([$post->id]);
            app(ForumAttachments::class)->forget([$post->id]);
        });
    }

    public function isHeld(): bool
    {
        return $this->held_at !== null;
    }

    /**
     * Whether this reply is, as of now, not to be shown to anybody: deleted, held for review, or in a thread that is not published (which
     * includes a held thread: publishing one clears it). A moderator clearing out a member's content (MemberContent::takeDown)
     * soft-deletes their replies and unpublishes their threads, so the row is there; the queue restores it for a notification all the
     * same, and this is how the notification knows to say nothing. A thread that is deleted takes its replies with it (the foreign key
     * cascades), so a reply that exists has a thread.
     */
    public function isTakenDown(): bool
    {
        return $this->trashed() || $this->held_at !== null || ! $this->thread->is_published;
    }

    /**
     * With their threads, which {@see self::isTakenDown()} reads. A deleted reply and a held one are not found by it (the soft-delete
     * scope and {@see self::VISIBLE} leave them out), which is the answer to the question too.
     *
     * @return Builder<static>
     */
    public static function forTakenDownCheck(): Builder
    {
        return static::query()->with('thread');
    }

    /**
     * @return BelongsTo<ForumThread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(ForumThread::class, 'forum_thread_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function mentions(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'forum_post_mentions', 'forum_post_id', 'mentioned_user_id')
            ->withTimestamps();
    }

    /**
     * @return HasMany<ForumPostRevision, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany(ForumPostRevision::class, 'forum_post_id');
    }

    /**
     * @return HasMany<ForumAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(ForumAttachment::class)->orderBy('id');
    }
}
