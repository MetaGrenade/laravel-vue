<?php

namespace App\Notifications\Contracts;

use App\Support\Moderation\CanBeTakenDown;
use Illuminate\Database\Eloquent\Model;

/**
 * A notification about something a member wrote, which a moderator can take down after it was made (and before the queue has told
 * everybody): a reply, a blog comment.
 *
 * Taking down does not delete the row. A member's content is cleared out (MemberContent::takeDown) by soft-deleting the replies,
 * unpublishing the threads and rejecting the blog comments, and a queued job restores its models from their ids without the soft-delete
 * scope, so it finds all of them. Asked by `NotifyMembers` before it tells anybody, and by the framework (`shouldSend()`) before each
 * send, in the worker for a queued one, so what a moderator took down is neither put in a member's bell nor in their mailbox.
 */
interface AboutContentThatCanBeTakenDown
{
    /**
     * Whether what this is about is, as of now, not to be shown to anybody.
     */
    public function contentWasTakenDown(): bool;

    /**
     * The reply or comment this is about, or null when it is about nothing a moderator can take down (a direct message). A line kept for
     * the morning digest remembers it, and the morning job asks it again (EmailDigest).
     *
     * @return (Model&CanBeTakenDown)|null
     */
    public function contentThatCanBeTakenDown(): ?Model;
}
