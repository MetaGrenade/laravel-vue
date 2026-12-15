<?php

namespace App\Models;

use App\Support\Moderation\CanBeTakenDown;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A comment on a blog post.
 *
 * @property-read int|null $pending_reports_count How many reports on it are waiting; only there when the query asked (`withCount`).
 */
class BlogComment extends Model implements CanBeTakenDown
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'blog_id',
        'user_id',
        'body',
        'status',
        'is_flagged',
        'like_count',
        'dislike_count',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'is_flagged' => 'bool',
        'like_count' => 'int',
        'dislike_count' => 'int',
    ];

    /**
     * A comment that is not approved is not shown: one a moderator rejected (a member's content cleared out, MemberContent::takeDown)
     * keeps its row, and one that is still waiting for a moderator was never up.
     */
    public function isTakenDown(): bool
    {
        return $this->status !== self::STATUS_APPROVED;
    }

    /**
     * @return Builder<static>
     */
    public static function forTakenDownCheck(): Builder
    {
        return static::query();
    }

    /**
     * `updated_at` is when the words last changed, and not when anything about the comment last did: the page and the API say a comment was
     * "edited" when it is not the same as `created_at`, and a like, a report, or staff approving a comment all used to move it.
     *
     * Timestamps are switched off for the one save, and not left out of the changes: the query that saves them puts `updated_at` in itself when
     * the model uses timestamps and it was not among them. They are switched on again once it is done.
     */
    protected static function booted(): void
    {
        static::updating(function (BlogComment $comment): void {
            if (! $comment->isDirty('body')) {
                $comment->timestamps = false;
            }
        });

        static::updated(function (BlogComment $comment): void {
            $comment->timestamps = true;
        });
    }

    /**
     * @return BelongsTo<Blog, $this>
     */
    public function blog(): BelongsTo
    {
        return $this->belongsTo(Blog::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<BlogCommentReport, $this>
     */
    public function reports(): HasMany
    {
        return $this->hasMany(BlogCommentReport::class);
    }

    /**
     * @return HasMany<BlogCommentReaction, $this>
     */
    public function reactions(): HasMany
    {
        return $this->hasMany(BlogCommentReaction::class);
    }
}
