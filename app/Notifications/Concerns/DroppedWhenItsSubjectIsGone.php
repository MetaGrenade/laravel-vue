<?php

namespace App\Notifications\Concerns;

use App\Support\Moderation\CanBeTakenDown;
use Illuminate\Database\Eloquent\Model;

/**
 * For a notification about a post, a comment or a message: when what it is about is gone by the time the queue gets to it, there is
 * nothing to tell anybody, and the send is dropped instead of failing.
 *
 * Two ways for it to be gone:
 *
 * - **Deleted.** A moderator who removes a spammer's post a minute after it was made, with a worker some way behind, otherwise leaves a
 *   failed job for every member who follows the thread (the email of each is a job), kept for 30 days, shown in the queue monitor and
 *   counted by an alert on failed jobs, for the site doing what it should. The queue restores the models of a job from their ids, finds
 *   none and throws `ModelNotFoundException`; `$deleteWhenMissingModels` is the framework's own opt-in for that (read by
 *   `SendQueuedNotifications`).
 * - **Taken down.** The more usual way to remove a member's content does not delete it: replies are soft-deleted, threads unpublished,
 *   comments rejected, and the queue restores a soft-deleted model all the same. So `shouldSend()`, which the framework asks before every
 *   send (in the worker, for a queued one), says no for what {@see AboutContentThatCanBeTakenDown::contentWasTakenDown()} says was taken down.
 *
 * Only for these. A notice about an order, a payment or a security change is not given it: there a missing row is more likely a row that
 * was not committed yet than one that was deleted, and a failed job can be retried while a dropped one cannot.
 * `NothingToTellAboutTest` holds the list.
 */
trait DroppedWhenItsSubjectIsGone
{
    /** Read by the queue when it builds the job, so the notification need not be restored for it to be known. */
    public bool $deleteWhenMissingModels = true;

    /**
     * Nothing to take down, unless the class says so: a direct message is not moderated, it goes when the sender's account does.
     *
     * @return (Model&CanBeTakenDown)|null
     */
    public function contentThatCanBeTakenDown(): ?Model
    {
        return null;
    }

    public function contentWasTakenDown(): bool
    {
        $content = $this->contentThatCanBeTakenDown();

        return $content instanceof CanBeTakenDown && $content->isTakenDown();
    }

    /**
     * Asked by the framework before each send, in the worker for a queued one.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return ! $this->contentWasTakenDown();
    }
}
