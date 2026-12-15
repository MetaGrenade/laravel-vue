<?php

namespace App\Support\Moderation;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A reply or a comment that a moderator can take down without deleting it.
 *
 * Clearing out a member's content (MemberContent::takeDown) soft-deletes their replies, unpublishes their threads and rejects their blog
 * comments, so the row is still there; the queue restores a soft-deleted model all the same, and a line kept for the morning digest
 * only remembers where the post is. What is told to members later (the notifications about it, the morning email) asks again whether it
 * is still up. See docs/notifications.md ("Telling many people") and docs/email-digests.md.
 */
interface CanBeTakenDown
{
    /**
     * Whether it is, as of now, not to be shown to anybody.
     */
    public function isTakenDown(): bool;

    /**
     * The rows of this kind with what {@see self::isTakenDown()} reads already loaded, so a list of them is checked with one query for
     * each table and not one for each row. A row it does not find is gone: deleted, or left out of every ordinary query, as a held reply
     * is, and counts as taken down.
     *
     * @return Builder<Model&static>
     */
    public static function forTakenDownCheck(): Builder;
}
