<?php

namespace App\Notifications\Concerns;

/**
 * For a notification about a post, a comment or a message: when what it is about is gone by the time the queue gets to it, there is
 * nothing to tell anybody, and the send is dropped instead of failing.
 *
 * A moderator who removes a spammer's post a minute after it was made, with a worker some way behind, otherwise leaves a failed job for
 * every member who follows the thread (the email of each is a job), kept for 30 days, shown in the queue monitor and counted by an alert
 * on failed jobs, for the site doing what it should. The queue restores the models of a job from their ids, finds none and throws
 * `ModelNotFoundException`; this is the framework's own opt-in for that (`$deleteWhenMissingModels`, read by `SendQueuedNotifications`).
 *
 * Only for these. A notice about an order, a payment or a security change is not given it: there a missing row is more likely a row that
 * was not committed yet than one that was deleted, and a failed job can be retried while a dropped one cannot.
 * `NothingToTellAboutTest` holds the list.
 */
trait DroppedWhenItsSubjectIsGone
{
    /** Read by the queue when it builds the job, so the notification need not be restored for it to be known. */
    public bool $deleteWhenMissingModels = true;
}
