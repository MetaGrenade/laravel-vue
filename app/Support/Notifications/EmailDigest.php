<?php

namespace App\Support\Notifications;

use App\Models\EmailDigestItem;
use App\Models\User;
use App\Notifications\Contracts\AboutContentThatCanBeTakenDown;
use App\Notifications\DailyDigest;
use App\Support\Localization\Locales;
use App\Support\Moderation\CanBeTakenDown;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Holds community emails for members who asked for one a day, and sends that email (docs/email-digests.md).
 */
class EmailDigest
{
    public const PER_CATEGORY = 100;

    /**
     * Keep the email for the morning batch. Returns false when this notice has nothing the digest can show,
     * so the caller sends the email at once instead.
     */
    public function hold(User $user, string $category, RecordsForDigest $notification): bool
    {
        // The line is kept in the language of the person it is for, the one their email will be in: it is made now, while the request
        // that caused it may be in another.
        $payload = Locales::within($user->preferredLocale(), fn () => $notification->toArray($user));
        $title = $payload['title'] ?? null;
        $url = $payload['url'] ?? null;

        if (! is_string($title) || trim($title) === '' || ! is_string($url)) {
            return false;
        }

        $url = $this->acceptableUrl($url);

        if ($url === null) {
            return false;
        }

        $waiting = EmailDigestItem::query()
            ->where('user_id', $user->id)
            ->where('category', $category)
            ->count();

        if ($waiting >= self::PER_CATEGORY) {
            return true;
        }

        $excerpt = $payload['excerpt'] ?? null;
        $excerpt = is_string($excerpt) ? trim($excerpt) : '';

        // What it is about, so that the morning job can ask again whether a moderator took it down in the meantime: the line is kept for
        // up to a day, and what it holds is the excerpt of a post.
        $content = $notification instanceof AboutContentThatCanBeTakenDown ? $notification->contentThatCanBeTakenDown() : null;

        EmailDigestItem::query()->create([
            'user_id' => $user->id,
            'category' => $category,
            'title' => Str::limit(trim($title), 180),
            'excerpt' => $excerpt === '' ? null : Str::limit($excerpt, 180),
            'url' => $url,
            'subject_type' => $content?->getMorphClass(),
            'subject_id' => $content?->getKey(),
        ]);

        return true;
    }

    /**
     * The next members who have something waiting, lowest id first: at most `$limit` of them, all with an id above `$after`. The morning
     * job walks the list with this, a page at a time, so it never holds more than a page of ids and is not disturbed by the lines the
     * jobs it queues are deleting.
     *
     * @return list<int>
     */
    public function waitingMemberIds(int $after, int $limit): array
    {
        return EmailDigestItem::query()
            ->where('user_id', '>', $after)
            ->distinct()
            ->orderBy('user_id')
            ->limit($limit)
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Send one email to each of these members who has something waiting, then drop those lines. Returns how many were emailed.
     *
     * A member whose delivery fails (a bad row, a mail error that is raised while the email is queued) is reported and left with their
     * lines for the next morning; it does not stop the members after them.
     *
     * @param  list<int>  $userIds
     */
    public function deliverTo(array $userIds): int
    {
        $sent = 0;

        foreach ($userIds as $userId) {
            try {
                if ($this->deliver($userId)) {
                    $sent++;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $sent;
    }

    /**
     * Claim this member's waiting lines and queue their email. A second run finds nothing left to send.
     */
    private function deliver(int $userId): bool
    {
        try {
            return DB::transaction(function () use ($userId): bool {
                // The lock is taken before the email is queued. Two jobs then cannot both send the same lines.
                $items = EmailDigestItem::query()
                    ->where('user_id', $userId)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $user = User::query()->find($userId);

                if (! $user instanceof User || $user->is_banned) {
                    $this->deleteClaimed($items);

                    return false;
                }

                if (! $user->hasVerifiedEmail()) {
                    EmailDigestItem::query()
                        ->where('user_id', $user->id)
                        ->where('created_at', '<', now()->subDays(14))
                        ->delete();

                    return false;
                }

                $lines = [];
                $drop = [];
                $takenDown = $this->takenDown($items);

                foreach ($items as $item) {
                    // Dropped for good, not kept for another morning: a moderator who puts the reply back does not make members want the
                    // line about it days later.
                    if (isset($takenDown[$item->id])) {
                        $drop[] = $item->id;

                        continue;
                    }

                    $channels = $user->preferredNotificationChannelsFor($item->category, ['mail']);

                    if (! in_array('mail', $channels, true)) {
                        $drop[] = $item->id;

                        continue;
                    }

                    $lines[] = [
                        'category' => $item->category,
                        'title' => $item->title,
                        'excerpt' => $item->excerpt,
                        'url' => $item->url,
                    ];
                    $drop[] = $item->id;
                }

                if ($drop === []) {
                    return false;
                }

                $deleted = EmailDigestItem::query()->whereIn('id', $drop)->delete();

                if ($deleted !== count($drop)) {
                    throw new EmailDigestClaimMissed;
                }

                if ($lines !== []) {
                    $user->notify(new DailyDigest($lines));
                }

                return $lines !== [];
            });
        } catch (EmailDigestClaimMissed) {
            return false;
        }
    }

    /**
     * The lines about a reply or a comment that has been taken down, or deleted, since the line was kept: asked now, in the morning, one
     * query for each kind (and one more for the threads of the replies), whatever the number of lines. A line without a subject (a
     * message, or one kept before lines had one) and one whose kind this site no longer has are not in it: they are sent as they were kept.
     *
     * @param  Collection<int, EmailDigestItem>  $items
     * @return array<int, true> Keyed by the id of the line.
     */
    private function takenDown(Collection $items): array
    {
        $takenDown = [];

        foreach ($items->whereNotNull('subject_type')->whereNotNull('subject_id')->groupBy('subject_type') as $type => $group) {
            $class = (string) $type;

            if (! is_subclass_of($class, Model::class) || ! is_subclass_of($class, CanBeTakenDown::class)) {
                continue;
            }

            /** @var class-string<Model&CanBeTakenDown> $class */
            $found = $class::forTakenDownCheck()->whereKey($group->pluck('subject_id')->unique()->all())->get()->keyBy(fn (Model $model): mixed => $model->getKey());

            foreach ($group as $item) {
                $subject = $found->get($item->subject_id);

                if (! $subject instanceof CanBeTakenDown || $subject->isTakenDown()) {
                    $takenDown[$item->id] = true;
                }
            }
        }

        return $takenDown;
    }

    /**
     * @param  Collection<int, EmailDigestItem>  $items
     */
    private function deleteClaimed(Collection $items): void
    {
        if ($items->isEmpty()) {
            return;
        }

        EmailDigestItem::query()->whereKey($items->modelKeys())->delete();
    }

    private function acceptableUrl(string $url): ?string
    {
        $parts = parse_url($url);
        $app = parse_url((string) config('app.url'));

        if (! is_array($parts) || ! is_array($app)) {
            return null;
        }

        $scheme = $parts['scheme'] ?? '';

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        if (($parts['host'] ?? null) !== ($app['host'] ?? null)) {
            return null;
        }

        $port = $parts['port'] ?? null;
        $appPort = $app['port'] ?? null;

        if ($port !== $appPort) {
            return null;
        }

        return $url;
    }
}

/**
 * Another morning job already took these lines, so this attempt must not queue an email.
 */
final class EmailDigestClaimMissed extends \RuntimeException {}
