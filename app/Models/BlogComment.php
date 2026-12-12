<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A comment on a blog post.
 *
 * @property-read int|null $pending_reports_count How many reports on it are waiting; only there when the query asked (`withCount`).
 */
class BlogComment extends Model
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
