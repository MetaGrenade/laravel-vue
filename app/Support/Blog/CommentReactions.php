<?php

namespace App\Support\Blog;

use App\Models\BlogComment;
use App\Models\BlogCommentReaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A member's like or dislike of a blog comment, and the two counts the comment carries for them.
 *
 * The site and the API both did this by reading the counts off the comment they had loaded before anything was locked, adding or taking
 * one, and writing the sum back: two members reacting at the same moment each started from the same count and the second write
 * threw the first away, and the counts then said something other than the reactions did for good. A member tapping twice quickly had the
 * second tap fail on the unique index (a 500). The counts are now worked out from the reactions themselves, with the comment's row
 * locked so that whoever reacts to it waits for the one before: whatever went wrong before is put right by the next reaction.
 */
final class CommentReactions
{
    /**
     * @var list<string>
     */
    public const REACTIONS = ['like', 'dislike'];

    /**
     * Whether a comment can be reacted to: the readers of the post see it, and so only an approved one. A comment staff have rejected or are
     * still looking at is not in any list, and answering a reaction to it with the comment itself showed its words to whoever tried its number.
     */
    public static function canBeReactedTo(BlogComment $comment): bool
    {
        return $comment->status === BlogComment::STATUS_APPROVED;
    }

    /**
     * Make the member's reaction `$reaction` (`like`, `dislike`, or `none` to take it back); the same one again changes nothing.
     */
    public static function set(BlogComment $comment, User $user, string $reaction): void
    {
        DB::transaction(function () use ($comment, $user, $reaction): void {
            // The first thing in the transaction, so that what is read after the wait is what the one before left.
            BlogComment::query()->whereKey($comment->getKey())->lockForUpdate()->firstOrFail();

            $mine = BlogCommentReaction::query()
                ->where('blog_comment_id', $comment->getKey())
                ->where('user_id', $user->getKey());

            if ($reaction === 'none') {
                $mine->delete();
            } else {
                // Not a read and then an insert: a second tap that got in between would meet the unique index.
                BlogCommentReaction::query()->updateOrCreate(
                    ['blog_comment_id' => $comment->getKey(), 'user_id' => $user->getKey()],
                    ['reaction' => $reaction],
                );
            }

            $counts = BlogCommentReaction::query()
                ->where('blog_comment_id', $comment->getKey())
                ->selectRaw('reaction, count(*) as total')
                ->groupBy('reaction')
                ->pluck('total', 'reaction');

            // Straight to the table: a count is not the comment having been changed, and the page says "(edited)" of a comment whose
            // `updated_at` has moved.
            BlogComment::query()->whereKey($comment->getKey())->toBase()->update([
                'like_count' => (int) ($counts['like'] ?? 0),
                'dislike_count' => (int) ($counts['dislike'] ?? 0),
            ]);
        });
    }
}
