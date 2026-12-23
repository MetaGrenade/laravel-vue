<?php

namespace App\Jobs;

use App\Models\Address;
use App\Models\Blog;
use App\Models\BlogCommentReaction;
use App\Models\BlogCommentReport;
use App\Models\BlogView;
use App\Models\DataExport;
use App\Models\DirectMessage;
use App\Models\FaqFeedback;
use App\Models\ForumAttachment;
use App\Models\ForumIgnore;
use App\Models\ForumPost;
use App\Models\ForumPostReport;
use App\Models\ForumPostRevision;
use App\Models\ForumThreadRead;
use App\Models\ForumThreadReport;
use App\Models\ForumThreadSubscription;
use App\Models\MemberFollow;
use App\Models\ModerationAction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Poll;
use App\Models\PollVote;
use App\Models\ProviderSubscription;
use App\Models\Refund;
use App\Models\ReputationEvent;
use App\Models\SubscriptionPlan;
use App\Models\SupportTicketMessage;
use App\Models\UsageEvent;
use App\Models\User;
use App\Models\UserEntitlement;
use App\Models\UserNotificationSetting;
use App\Notifications\UserDataExportReady;
use App\Support\Csv\CsvCell;
use App\Support\Csv\CsvRow;
use App\Support\Json\StreamedObject;
use App\Support\Notifications\SplitDelivery;
use App\Support\Security\BrowserSessions;
use App\Support\Text\PlainText;
use Closure;
use Generator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Cashier\Subscription;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * What a member typed and what they gave the site, as a zip they download: `export.json` (all of it, as typed) and `export.csv` (one row a thing, with
 * a short summary, to read in a spreadsheet). What is left out of it, and why, is named in `DataExportCoversMemberTablesTest` and docs/private-uploads.md.
 *
 * Nothing is held whole. A member who has posted for years has tens of thousands of posts, and the export used to read them all into models, copy them
 * into arrays, encode the lot as one string and hand a copy of that to the zip; at 50,000 posts that did not fit in the 256 MB a worker is given, and
 * PHP's out-of-memory error is not an exception, so nothing here could catch it. Now each list is read a page of rows at a time and written to a file
 * as it goes, and the zip takes the two files as they are.
 */
class GenerateUserDataExport implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * What the member is told when an export fails. They see it on their privacy page, so it is a sentence and not the exception (a query's
     * message has its SQL and values in it); the exception goes to the log and the failed jobs table.
     */
    public const FAILURE_REASON = 'The export could not be made. Please request it again, and contact support if it fails again.';

    /**
     * Rows read at a time. A post can be long, so this is a page of bodies that is held, and not much more.
     */
    protected const PAGE = 200;

    public function __construct(public int $exportId) {}

    public function handle(): void
    {
        $export = DataExport::with('user')->findOrFail($this->exportId);

        $export->update([
            'status' => DataExport::STATUS_PROCESSING,
            'failure_reason' => null,
        ]);

        $user = $export->user;

        if (! $user) {
            throw new RuntimeException('User not found for export.');
        }

        try {
            $disk = Storage::disk('local');
            $disk->makeDirectory(DataExport::DIRECTORY);

            $relativePath = DataExport::filePrefix($user->id).now()->format('Ymd_His').'.zip';

            $this->archive($user, $disk->path($relativePath));

            $export->update([
                'status' => DataExport::STATUS_COMPLETED,
                'file_path' => $relativePath,
                'completed_at' => now(),
            ]);

            $export->refresh();

            $notification = new UserDataExportReady($export);

            $channels = $user->preferredNotificationChannelsFor('privacy', ['database', 'mail', 'push']);

            if (in_array('mail', $channels, true) && ! in_array('broadcast', $channels, true)) {
                $channels[] = 'broadcast';
            }

            app(SplitDelivery::class)->send($user, $channels, fn (array $part): UserDataExportReady => $notification->withChannels($part));
        } catch (Throwable $exception) {
            $this->markFailed();

            throw $exception;
        }
    }

    /**
     * The worker gave up on the job: it timed out, or it was killed (out of memory, a deploy) and the job came round again with no tries left. None
     * of those is an exception in `handle()`, so the catch there never ran, and the export stayed `processing`, which is the one state in which the
     * member cannot ask for another. A finished export is left as it is: a worker that was thought dead may have got to the end after all.
     */
    public function failed(?Throwable $exception = null): void
    {
        DataExport::query()
            ->whereKey($this->exportId)
            ->whereIn('status', [DataExport::STATUS_PENDING, DataExport::STATUS_PROCESSING])
            ->update([
                'status' => DataExport::STATUS_FAILED,
                'failure_reason' => self::FAILURE_REASON,
            ]);
    }

    private function markFailed(): void
    {
        DataExport::query()->whereKey($this->exportId)->update([
            'status' => DataExport::STATUS_FAILED,
            'failure_reason' => self::FAILURE_REASON,
        ]);
    }

    /**
     * Write both files and zip them. The files are `tmpfile()`s, which PHP removes when they are closed, and when the process ends (a fatal error
     * too), so a member's data is not left in the temp directory.
     */
    private function archive(User $user, string $zipPath): void
    {
        $json = $this->scratch();
        $csv = $this->scratch();

        try {
            $this->write($user, $json['handle'], $csv['handle']);

            $zip = new ZipArchive;

            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Unable to create export archive.');
            }

            $zip->addFile($json['path'], 'export.json');
            $zip->addFile($csv['path'], 'export.csv');

            // The zip reads the two files when it is closed, so they must still be there.
            if (! $zip->close()) {
                throw new RuntimeException('Unable to write export archive.');
            }
        } finally {
            fclose($json['handle']);
            fclose($csv['handle']);
        }
    }

    /**
     * @return array{handle: resource, path: string}
     */
    private function scratch(): array
    {
        $handle = tmpfile();

        if ($handle === false) {
            throw new RuntimeException('Unable to open a temporary file for export.');
        }

        return ['handle' => $handle, 'path' => stream_get_meta_data($handle)['uri']];
    }

    /**
     * `export.json` and `export.csv` in one pass. Each list below yields the item of the JSON and, as it does, writes the row of the CSV, so what a
     * thing is in the one and what it is in the other are written side by side. The CSV's rows come in the order of the JSON's lists.
     *
     * @param  resource  $json
     * @param  resource  $csv
     */
    private function write(User $user, $json, $csv): void
    {
        CsvRow::write($csv, ['resource_type', 'resource_id', 'summary', 'created_at', 'updated_at']);

        $document = new StreamedObject($json);

        $document->member('user', [
            'id' => $user->id,
            'nickname' => $user->nickname,
            'email' => $user->email,
            'timezone' => $user->timezone,
            'locale' => $user->locale,
            'created_at' => $user->created_at?->toIso8601String(),
            'updated_at' => $user->updated_at?->toIso8601String(),
        ]);
        $document->member('profile', [
            // Their picture: where it is shown from, and the file on the site's public disk (listed, not copied into the zip).
            'avatar_url' => $user->avatar_url,
            'avatar_file' => $user->avatar_path,
            'profile_bio' => $user->profile_bio,
            'forum_signature' => $user->forum_signature,
            'social_links' => $user->social_links,
        ]);
        $document->list('linked_accounts', $this->linkedAccounts($user, $csv));
        $document->list('sessions', $this->sessions($user, $csv));
        $document->list('notification_settings', $this->notificationSettings($user, $csv));
        $document->list('discord_notifications', $this->discordNotifications($user, $csv));
        $document->list('addresses', $this->addresses($user, $csv));
        $document->list('orders', $this->orders($user, $csv));
        $document->list('shop_subscriptions', $this->shopSubscriptions($user, $csv));
        $document->list('entitlements', $this->entitlements($user, $csv));
        $document->list('subscriptions', $this->subscriptions($user, $csv));
        $document->list('invoices', $this->invoices($user, $csv));
        $document->list('blog_posts', $this->blogPosts($user, $csv));
        $document->list('blog_comments', $this->blogComments($user, $csv));
        $document->list('blog_subscriptions', $this->blogSubscriptions($user, $csv));
        $document->list('blog_views', $this->blogViews($user, $csv));
        $document->list('reactions', $this->reactions($user, $csv));
        $document->list('forum_threads', $this->forumThreads($user, $csv));
        $document->list('forum_posts', $this->forumPosts($user, $csv));
        $document->list('thread_subscriptions', $this->threadSubscriptions($user, $csv));
        $document->list('thread_reads', $this->threadReads($user, $csv));
        $document->list('polls', $this->polls($user, $csv));
        $document->list('poll_votes', $this->pollVotes($user, $csv));
        $document->list('follows', $this->follows($user, $csv));
        $document->list('ignored_members', $this->ignoredMembers($user, $csv));
        $document->list('reports', $this->reports($user, $csv));
        $document->list('direct_messages', $this->directMessages($user, $csv));
        $document->list('support_tickets', $this->supportTickets($user, $csv));
        $document->list('support_messages', $this->supportMessages($user, $csv));
        $document->list('faq_feedback', $this->faqFeedback($user, $csv));
        $document->list('wishlist', $this->wishlist($user, $csv));
        $document->list('product_reviews', $this->productReviews($user, $csv));
        $document->list('badges', $this->badges($user, $csv));
        $document->list('reputation', $this->reputation($user, $csv));
        $document->list('api_keys', $this->apiKeys($user, $csv));
        $document->list('usage', $this->usage($user, $csv));
        $document->list('moderation', $this->moderation($user, $csv));
        $document->finish();
    }

    /**
     * Who the member is at each provider they sign in with. No token of the provider's is kept (docs/social-login.md), so there is none to leave out.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function linkedAccounts(User $user, $csv): Generator
    {
        foreach ($this->inOrder(fn () => $user->socialAccounts(), ['created_at']) as $account) {
            $item = [
                'id' => $account->id,
                'provider' => $account->provider,
                'provider_id' => $account->provider_id,
                'name' => $account->name,
                'nickname' => $account->nickname,
                'email' => $account->email,
                'avatar_url' => $account->avatar,
                'created_at' => $account->created_at?->toIso8601String(),
                'updated_at' => $account->updated_at?->toIso8601String(),
            ];

            $summary = $item['provider'].': '.($item['name'] ?? $item['nickname'] ?? $item['provider_id']);
            $this->csvRow($csv, 'linked_account', $item['id'], Str::limit($summary, 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The browsers the account is signed in on, as the security settings show them: the address, the browser and when it was last used. Never the
     * session's id (it is what the browser's cookie holds) or what is kept in it. Only the `database` session driver keeps them where they can be read,
     * on `SESSION_CONNECTION` and in `SESSION_TABLE` (`BrowserSessions`); with another driver, rows left in the table are from before and are not read.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function sessions(User $user, $csv): Generator
    {
        if (! BrowserSessions::canList()) {
            return;
        }

        $rows = BrowserSessions::table()
            ->where('user_id', $user->id)
            ->select('ip_address', 'user_agent', 'last_activity')
            ->orderBy('last_activity')
            ->cursor();

        $number = 0;

        foreach ($rows as $row) {
            $number++;
            $lastActive = Carbon::createFromTimestamp((int) $row->last_activity)->toIso8601String();

            $item = [
                'ip_address' => $row->ip_address,
                'browser' => $row->user_agent,
                'last_active_at' => $lastActive,
            ];

            $this->csvRow($csv, 'session', $number, Str::limit(($row->ip_address ?? '').' '.($row->user_agent ?? ''), 120), $lastActive, $lastActive);

            yield $item;
        }
    }

    /**
     * What the member chose to be told about each kind of news, and how.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function notificationSettings(User $user, $csv): Generator
    {
        foreach ($this->inOrder(fn () => $user->notificationSettings(), ['category']) as $setting) {
            /** @var UserNotificationSetting $setting */
            $item = [
                'id' => $setting->id,
                'category' => $setting->category,
                'email' => (bool) $setting->channel_mail,
                'push' => (bool) $setting->channel_push,
                'on_the_site' => (bool) $setting->channel_database,
                'team_notifications' => (bool) $setting->team_notifications,
                'daily_digest' => (bool) $setting->daily_digest,
                'created_at' => $setting->created_at?->toIso8601String(),
                'updated_at' => $setting->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'notification_setting', $item['id'], (string) $item['category'], $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * Which news the member chose to be sent on Discord. The table is the Discord companion's, and a site without it has none.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function discordNotifications(User $user, $csv): Generator
    {
        if (! Schema::hasTable('discord_notification_preferences')) {
            return;
        }

        // A row a kind of news, so a handful.
        $rows = DB::table('discord_notification_preferences')
            ->where('user_id', $user->id)
            ->select('id', 'category', 'enabled', 'created_at', 'updated_at')
            ->orderBy('category')
            ->orderBy('id')
            ->cursor();

        foreach ($rows as $row) {
            $item = [
                'id' => (int) $row->id,
                'category' => $row->category,
                'enabled' => (bool) $row->enabled,
                'created_at' => $this->time($row->created_at),
                'updated_at' => $this->time($row->updated_at),
            ];

            $this->csvRow($csv, 'discord_notification', $item['id'], $item['category'].': '.($item['enabled'] ? 'on' : 'off'), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function addresses(User $user, $csv): Generator
    {
        $fields = ['label', 'name', 'company', 'line1', 'line2', 'city', 'region', 'postal_code', 'country', 'phone', 'is_default'];

        foreach ($this->inOrder(fn () => Address::query()->visibleTo($user), ['created_at']) as $address) {
            $item = [
                'id' => $address->id,
                ...$address->only($fields),
                'created_at' => $address->created_at?->toIso8601String(),
                'updated_at' => $address->updated_at?->toIso8601String(),
            ];

            $summary = implode(', ', array_filter([$address->name, $address->line1, $address->city]));
            $summary = filled($address->label) ? $address->label.': '.$summary : $summary;
            $this->csvRow($csv, 'address', $item['id'], Str::limit($summary, 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The orders that are theirs, as their order pages show them, and the name, email and addresses each was placed with, with the payments made for
     * each and the refunds. An order placed as a guest is not tied to the account, even with the same email address. What staff wrote about an order
     * is theirs to keep: a refund's reason and note, and who gave it. What the provider sent about a payment, and the link to pay, are left out too.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function orders(User $user, $csv): Generator
    {
        $orders = $this->inOrder(
            fn () => Order::query()->visibleTo($user),
            ['created_at'],
            fn ($query) => $query->with([
                'items' => fn ($items) => $items->orderBy('id'),
                'payments' => fn ($payments) => $payments->orderBy('id'),
                'refunds' => fn ($refunds) => $refunds->orderBy('id'),
            ]),
        );

        foreach ($orders as $order) {
            // Tebex says which game account bought; it is kept on the payment.
            $buyer = $order->payments->where('provider', 'tebex')->last()?->raw['buyer'] ?? null;

            $item = [
                'id' => $order->id,
                'number' => $order->number,
                'status' => $order->status->value,
                'payment_status' => $order->payment_status->value,
                'payment_provider' => $order->payment_provider,
                'currency' => $order->currency,
                'subtotal' => $order->subtotal,
                'tax_total' => $order->tax_total,
                'shipping_total' => $order->shipping_total,
                'discount_total' => $order->discount_total,
                'coupon_code' => $order->coupon_code,
                'gift_card_total' => $order->gift_card_total,
                'grand_total' => $order->grand_total,
                'refunded_total' => $order->refunded_total,
                'customer_name' => $order->customer_name,
                'customer_email' => $order->customer_email,
                'game_account' => is_array($buyer) && is_string($buyer['username'] ?? null) ? $buyer['username'] : null,
                'shipping_method' => $order->shipping_method,
                'shipping_address' => $order->shipping_address,
                'billing_address' => $order->billing_address,
                'shipment' => $order->metadata['shipment'] ?? null,
                'placed_at' => $order->placed_at?->toIso8601String(),
                'paid_at' => $order->paid_at?->toIso8601String(),
                'fulfilled_at' => $order->fulfilled_at?->toIso8601String(),
                'cancelled_at' => $order->cancelled_at?->toIso8601String(),
                'created_at' => $order->created_at?->toIso8601String(),
                'updated_at' => $order->updated_at?->toIso8601String(),
                'items' => $order->items->map(fn (OrderItem $line): array => $line->only(['description', 'quantity', 'unit_price', 'subtotal']))->all(),
                'payments' => $order->payments->map(fn (Payment $payment): array => [
                    'provider' => $payment->provider,
                    'reference' => $payment->provider_reference,
                    'status' => $payment->status->value,
                    'amount' => $payment->amount,
                    'currency' => $payment->currency,
                    'paid_at' => $payment->paid_at?->toIso8601String(),
                    'created_at' => $payment->created_at?->toIso8601String(),
                ])->values()->all(),
                'refunds' => $order->refunds->map(fn (Refund $refund): array => [
                    'status' => $refund->status->value,
                    'amount' => $refund->amount,
                    'currency' => $refund->currency,
                    'to_gift_card' => $refund->gift_card_id !== null,
                    'processed_at' => $refund->processed_at?->toIso8601String(),
                    'created_at' => $refund->created_at?->toIso8601String(),
                ])->values()->all(),
            ];

            $summary = $item['number'].': '.$item['grand_total'].' '.$item['currency'];
            $this->csvRow($csv, 'order', $item['id'], $summary, $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * Packages bought to renew (Tebex's subscriptions), as the member's subscriptions page shows them. Not what the provider sent, or why one ended.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function shopSubscriptions(User $user, $csv): Generator
    {
        foreach ($this->inOrder(fn () => ProviderSubscription::query()->visibleTo($user), ['created_at']) as $subscription) {
            $item = [
                'id' => $subscription->id,
                'provider' => $subscription->provider,
                'reference' => $subscription->reference,
                'order_id' => $subscription->order_id,
                'package' => $subscription->package_name,
                'status' => $subscription->status->value,
                'amount' => $subscription->amount,
                'currency' => $subscription->currency,
                'renewals' => $subscription->renewals_count,
                'started_at' => $subscription->started_at?->toIso8601String(),
                'last_payment_at' => $subscription->last_payment_at?->toIso8601String(),
                'next_payment_at' => $subscription->next_payment_at?->toIso8601String(),
                'cancellation_requested_at' => $subscription->cancellation_requested_at?->toIso8601String(),
                'cancelled_at' => $subscription->cancelled_at?->toIso8601String(),
                'ended_at' => $subscription->ended_at?->toIso8601String(),
                'created_at' => $subscription->created_at?->toIso8601String(),
                'updated_at' => $subscription->updated_at?->toIso8601String(),
            ];

            $summary = ($item['package'] ?? $item['reference']).': '.$item['status'];
            $this->csvRow($csv, 'shop_subscription', $item['id'], Str::limit($summary, 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * What the member's account has been given (by an order, a plan or staff), and until when. Why one was taken back is what staff wrote.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function entitlements(User $user, $csv): Generator
    {
        $granted = $this->inOrder(
            fn () => UserEntitlement::query()->visibleTo($user),
            ['created_at'],
            fn ($query) => $query->with('entitlement:id,key,label'),
        );

        foreach ($granted as $grant) {
            $item = [
                'id' => $grant->id,
                'entitlement' => $grant->entitlement?->label,
                'key' => $grant->entitlement?->key,
                'source' => $grant->source,
                'order_id' => $grant->order_id,
                'value' => $grant->value,
                'expires_at' => $grant->expires_at?->toIso8601String(),
                'revoked_at' => $grant->revoked_at?->toIso8601String(),
                'created_at' => $grant->created_at?->toIso8601String(),
                'updated_at' => $grant->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'entitlement', $item['id'], Str::limit((string) ($item['entitlement'] ?? $item['key']), 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The site's own plans the member has subscribed to through Stripe (Cashier's table).
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function subscriptions(User $user, $csv): Generator
    {
        // A site has a handful of plans; their names are read once.
        $plans = SubscriptionPlan::query()->whereNotNull('stripe_price_id')->pluck('name', 'stripe_price_id');

        // Not Cashier's relation, which puts the newest first (the export goes oldest first, as every list does) and does not say what it holds.
        foreach ($this->inOrder(fn () => Subscription::query()->where('user_id', $user->id), ['created_at']) as $subscription) {
            $item = [
                'id' => $subscription->id,
                'type' => $subscription->type,
                'plan' => $plans->get((string) $subscription->stripe_price),
                'status' => $subscription->stripe_status,
                'quantity' => $subscription->quantity,
                'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
                'ends_at' => $subscription->ends_at?->toIso8601String(),
                'created_at' => $subscription->created_at?->toIso8601String(),
                'updated_at' => $subscription->updated_at?->toIso8601String(),
            ];

            $summary = ($item['plan'] ?? $item['type']).': '.$item['status'];
            $this->csvRow($csv, 'subscription', $item['id'], Str::limit($summary, 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The invoices for those plans. Amounts are in the currency's smallest unit, as Stripe gives them. Not what Stripe sent about each.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function invoices(User $user, $csv): Generator
    {
        $invoices = $this->inOrder(
            fn () => $user->billingInvoices(),
            ['created_at'],
            fn ($query) => $query->with('plan:id,name'),
        );

        foreach ($invoices as $invoice) {
            $item = [
                'id' => $invoice->id,
                'reference' => $invoice->stripe_id,
                'plan' => $invoice->plan?->name,
                'status' => $invoice->status,
                'currency' => $invoice->currency,
                'subtotal' => $invoice->subtotal,
                'tax' => $invoice->tax,
                'total' => $invoice->total,
                'due_at' => $invoice->due_at?->toIso8601String(),
                'paid_at' => $invoice->paid_at?->toIso8601String(),
                'created_at' => $invoice->created_at?->toIso8601String(),
                'updated_at' => $invoice->updated_at?->toIso8601String(),
            ];

            $summary = $item['reference'].': '.$item['total'].' '.$item['currency'].' '.$item['status'];
            $this->csvRow($csv, 'invoice', $item['id'], Str::limit($summary, 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The articles the member wrote, for a member of staff: what they wrote is theirs, as a member's posts are. Never the preview link's token.
     * Earlier versions of an article are left out: an editor's revisions are often of somebody else's article.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function blogPosts(User $user, $csv): Generator
    {
        $posts = $this->inOrder(
            fn () => Blog::query()->where('user_id', $user->id),
            ['created_at'],
            fn ($query) => $query->select('id', 'title', 'slug', 'excerpt', 'body', 'status', 'published_at', 'scheduled_for', 'created_at', 'updated_at'),
        );

        foreach ($posts as $post) {
            $item = [
                'id' => $post->id,
                'title' => $post->title,
                'slug' => $post->slug,
                'excerpt' => $post->excerpt,
                'body' => $post->body,
                'status' => $post->status,
                'published_at' => $post->published_at?->toIso8601String(),
                'scheduled_for' => $post->scheduled_for?->toIso8601String(),
                'created_at' => $post->created_at?->toIso8601String(),
                'updated_at' => $post->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'blog_post', $item['id'], Str::limit((string) $item['title'], 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function blogComments(User $user, $csv): Generator
    {
        $comments = $this->inOrder(
            fn () => $user->blogComments(),
            ['created_at'],
            fn ($query) => $query->select('id', 'blog_id', 'body', 'created_at', 'updated_at'),
        );

        foreach ($comments as $comment) {
            $item = [
                'id' => $comment->id,
                'blog_id' => $comment->blog_id,
                'body' => $comment->body,
                'created_at' => $comment->created_at?->toIso8601String(),
                'updated_at' => $comment->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'blog_comment', $item['id'], Str::limit((string) $item['body'], 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The articles whose new comments the member asked to be told of. A pivot without a model, and a row an article, so one read.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function blogSubscriptions(User $user, $csv): Generator
    {
        $rows = DB::table('blog_comment_subscriptions')
            ->leftJoin('blogs', 'blogs.id', '=', 'blog_comment_subscriptions.blog_id')
            ->where('blog_comment_subscriptions.user_id', $user->id)
            ->select('blog_comment_subscriptions.id', 'blog_comment_subscriptions.blog_id', 'blogs.title', 'blog_comment_subscriptions.created_at', 'blog_comment_subscriptions.updated_at')
            ->orderBy('blog_comment_subscriptions.created_at')
            ->orderBy('blog_comment_subscriptions.id')
            ->cursor();

        foreach ($rows as $row) {
            $item = [
                'id' => (int) $row->id,
                'blog_id' => (int) $row->blog_id,
                'blog' => $row->title,
                'created_at' => $this->time($row->created_at),
                'updated_at' => $this->time($row->updated_at),
            ];

            $this->csvRow($csv, 'blog_subscription', $item['id'], Str::limit((string) $item['blog'], 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * Which articles the member read, how often and when last, as the site counts it.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function blogViews(User $user, $csv): Generator
    {
        $views = $this->inOrder(
            fn () => BlogView::query()->where('user_id', $user->id),
            ['created_at'],
            fn ($query) => $query->with('blog:id,title'),
        );

        foreach ($views as $view) {
            $item = [
                'id' => $view->id,
                'blog_id' => $view->blog_id,
                'blog' => $view->blog?->title,
                'views' => $view->view_count,
                'last_viewed_at' => $view->last_viewed_at?->toIso8601String(),
                'created_at' => $view->created_at?->toIso8601String(),
                'updated_at' => $view->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'blog_view', $item['id'], Str::limit($item['views'].'x '.($item['blog'] ?? ''), 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The reactions the member gave to comments: which comment, and which reaction.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function reactions(User $user, $csv): Generator
    {
        foreach ($this->inOrder(fn () => BlogCommentReaction::query()->where('user_id', $user->id), ['created_at']) as $reaction) {
            $item = [
                'id' => $reaction->id,
                'blog_comment_id' => $reaction->blog_comment_id,
                'reaction' => $reaction->reaction,
                'created_at' => $reaction->created_at?->toIso8601String(),
                'updated_at' => $reaction->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'reaction', $item['id'], Str::limit($item['reaction'].' on comment '.$item['blog_comment_id'], 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The threads they started: the title is theirs, and the first post is in `forum_posts`.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function forumThreads(User $user, $csv): Generator
    {
        $threads = $this->inOrder(
            fn () => $user->forumThreads(),
            ['created_at'],
            fn ($query) => $query->select('id', 'title', 'held_at', 'created_at', 'updated_at'),
        );

        foreach ($threads as $thread) {
            $item = [
                'id' => $thread->id,
                'title' => $thread->title,
                'held_for_review_at' => $thread->held_at?->toIso8601String(),
                'created_at' => $thread->created_at?->toIso8601String(),
                'updated_at' => $thread->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'forum_thread', $item['id'], Str::limit((string) $item['title'], 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * Every post the site still keeps, the ones nobody else can see too: held for review, or removed (by the member or by staff). With each, the
     * files attached to it (their names, types and sizes: the files open from the post) and its earlier versions, which are the member's words too.
     * Who edited a post is not said, and the earlier versions of somebody else's post a moderator edited are that member's.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function forumPosts(User $user, $csv): Generator
    {
        $posts = $this->inOrder(
            fn () => $user->forumPosts()->withTrashed()->withoutGlobalScope(ForumPost::VISIBLE),
            ['created_at'],
            fn ($query) => $query->select('id', 'forum_thread_id', 'body', 'held_at', 'deleted_at', 'created_at', 'updated_at')->with([
                'attachments' => fn ($attachments) => $attachments->select('id', 'forum_post_id', 'name', 'mime_type', 'size')->orderBy('id'),
                'revisions' => fn ($revisions) => $revisions->select('id', 'forum_post_id', 'body', 'edited_at', 'created_at')->orderBy('id'),
            ]),
        );

        foreach ($posts as $post) {
            $item = [
                'id' => $post->id,
                'forum_thread_id' => $post->forum_thread_id,
                'body' => $post->body,
                'held_for_review_at' => $post->held_at?->toIso8601String(),
                'removed_at' => $post->deleted_at?->toIso8601String(),
                'created_at' => $post->created_at?->toIso8601String(),
                'updated_at' => $post->updated_at?->toIso8601String(),
                'attachments' => $post->attachments->map(fn (ForumAttachment $file): array => [
                    'name' => $file->name,
                    'type' => $file->mime_type,
                    'size' => $file->size,
                ])->values()->all(),
                'earlier_versions' => $post->revisions->map(fn (ForumPostRevision $revision): array => [
                    'body' => $revision->body,
                    'written_at' => ($revision->edited_at ?? $revision->created_at)?->toIso8601String(),
                ])->values()->all(),
            ];

            $this->csvRow($csv, 'forum_post', $item['id'], PlainText::excerpt($item['body'], 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The threads the member follows for new replies.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function threadSubscriptions(User $user, $csv): Generator
    {
        $subscriptions = $this->inOrder(
            fn () => ForumThreadSubscription::query()->where('user_id', $user->id),
            ['created_at'],
            fn ($query) => $query->with('thread:id,title'),
        );

        foreach ($subscriptions as $subscription) {
            $item = [
                'id' => $subscription->id,
                'forum_thread_id' => $subscription->forum_thread_id,
                'thread' => $subscription->thread?->title,
                'created_at' => $subscription->created_at?->toIso8601String(),
                'updated_at' => $subscription->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'thread_subscription', $item['id'], Str::limit((string) $item['thread'], 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * How far the member has read in each thread, which the forum notes down to show what is new.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function threadReads(User $user, $csv): Generator
    {
        $reads = $this->inOrder(
            fn () => ForumThreadRead::query()->where('user_id', $user->id),
            ['created_at'],
            fn ($query) => $query->with('thread:id,title'),
        );

        foreach ($reads as $read) {
            $item = [
                'id' => $read->id,
                'forum_thread_id' => $read->forum_thread_id,
                'thread' => $read->thread?->title,
                'last_read_post_id' => $read->last_read_post_id,
                'last_read_at' => $read->last_read_at?->toIso8601String(),
                'created_at' => $read->created_at?->toIso8601String(),
                'updated_at' => $read->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'thread_read', $item['id'], Str::limit((string) $item['thread'], 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The polls the member made.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function polls(User $user, $csv): Generator
    {
        $polls = $this->inOrder(
            fn () => Poll::query()->where('user_id', $user->id),
            ['created_at'],
            fn ($query) => $query->with(['options' => fn ($options) => $options->select('id', 'poll_id', 'label')->orderBy('sort_order')->orderBy('id')]),
        );

        foreach ($polls as $poll) {
            $item = [
                'id' => $poll->id,
                'title' => $poll->title,
                'description' => $poll->description,
                'options' => $poll->options->pluck('label')->all(),
                'status' => $poll->status,
                'allow_multiple' => $poll->allow_multiple,
                'starts_at' => $poll->starts_at?->toIso8601String(),
                'ends_at' => $poll->ends_at?->toIso8601String(),
                'created_at' => $poll->created_at?->toIso8601String(),
                'updated_at' => $poll->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'poll', $item['id'], Str::limit((string) $item['title'], 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The member's votes: which poll and which answer.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function pollVotes(User $user, $csv): Generator
    {
        $votes = $this->inOrder(
            fn () => PollVote::query()->where('user_id', $user->id),
            ['created_at'],
            fn ($query) => $query->with(['poll:id,title', 'option:id,label']),
        );

        foreach ($votes as $vote) {
            $item = [
                'id' => $vote->id,
                'poll_id' => $vote->poll_id,
                'poll' => $vote->poll?->title,
                'answer' => $vote->option?->label,
                'created_at' => $vote->created_at?->toIso8601String(),
                'updated_at' => $vote->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'poll_vote', $item['id'], Str::limit(($item['poll'] ?? '').': '.($item['answer'] ?? ''), 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The members the member follows. Not who follows them: that is the other member's choice.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function follows(User $user, $csv): Generator
    {
        $follows = $this->inOrder(
            fn () => MemberFollow::query()->where('user_id', $user->id),
            ['created_at'],
            fn ($query) => $query->with('followed:id,nickname'),
        );

        foreach ($follows as $follow) {
            $item = [
                'id' => $follow->id,
                'member' => $follow->followed?->nickname,
                'created_at' => $follow->created_at?->toIso8601String(),
                'updated_at' => $follow->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'follow', $item['id'], Str::limit((string) $item['member'], 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The members whose posts the member hides. Not who hides theirs, which nobody is told.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function ignoredMembers(User $user, $csv): Generator
    {
        $ignores = $this->inOrder(
            fn () => ForumIgnore::query()->where('user_id', $user->id),
            ['created_at'],
            fn ($query) => $query->with('ignored:id,nickname'),
        );

        foreach ($ignores as $ignore) {
            $item = [
                'id' => $ignore->id,
                'member' => $ignore->ignored?->nickname,
                'created_at' => $ignore->created_at?->toIso8601String(),
                'updated_at' => $ignore->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'ignored_member', $item['id'], Str::limit((string) $item['member'], 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * What the member reported, with the reason they gave and where the report stands. Which moderator looked at it is not said, and the thing
     * reported is named by its id: it is somebody else's.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function reports(User $user, $csv): Generator
    {
        yield from $this->reportsOf('forum_thread', 'forum_thread_id', $this->inOrder(fn () => ForumThreadReport::query()->where('reporter_id', $user->id), ['created_at']), $csv);
        yield from $this->reportsOf('forum_post', 'forum_post_id', $this->inOrder(fn () => ForumPostReport::query()->where('reporter_id', $user->id), ['created_at']), $csv);
        yield from $this->reportsOf('blog_comment', 'blog_comment_id', $this->inOrder(fn () => BlogCommentReport::query()->where('reporter_id', $user->id), ['created_at']), $csv);
    }

    /**
     * The three kinds of report have the same columns but the one that says what was reported.
     *
     * @param  iterable<ForumThreadReport|ForumPostReport|BlogCommentReport>  $reports
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function reportsOf(string $about, string $column, iterable $reports, $csv): Generator
    {
        foreach ($reports as $report) {
            $item = [
                'id' => $report->id,
                'about' => $about,
                'about_id' => $report->getAttribute($column),
                'reason_category' => $report->reason_category,
                'reason' => $report->reason,
                'evidence_url' => $report->evidence_url,
                'status' => $report->status,
                'created_at' => $report->created_at?->toIso8601String(),
                'updated_at' => $report->updated_at?->toIso8601String(),
            ];

            $summary = $about.' '.$item['about_id'].': '.($item['reason'] ?? $item['reason_category']);
            $this->csvRow($csv, 'report_'.$about, $item['id'], Str::limit($summary, 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The messages they sent. The ones sent to them are what somebody else wrote.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function directMessages(User $user, $csv): Generator
    {
        $messages = $this->inOrder(
            fn () => DirectMessage::query()->where('user_id', $user->id),
            ['created_at'],
            fn ($query) => $query->with(['conversation.low:id,nickname', 'conversation.high:id,nickname']),
        );

        foreach ($messages as $message) {
            $conversation = $message->conversation;
            $other = $conversation?->user_low_id === $user->id ? $conversation->high : $conversation?->low;

            $item = [
                'id' => $message->id,
                'to' => $other?->nickname,
                'body' => $message->body,
                'created_at' => $message->created_at?->toIso8601String(),
                'updated_at' => $message->updated_at?->toIso8601String(),
            ];

            $summary = 'to '.$item['to'].': '.$item['body'];
            $this->csvRow($csv, 'direct_message', $item['id'], Str::limit($summary, 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function supportTickets(User $user, $csv): Generator
    {
        $tickets = $this->inOrder(
            fn () => $user->supportTickets(),
            ['created_at'],
            fn ($query) => $query->select('id', 'subject', 'body', 'status', 'priority', 'customer_satisfaction_rating', 'created_at', 'updated_at'),
        );

        foreach ($tickets as $ticket) {
            $item = [
                'id' => $ticket->id,
                'subject' => $ticket->subject,
                'body' => $ticket->body,
                'status' => $ticket->status,
                'priority' => $ticket->priority,
                'rating' => $ticket->customer_satisfaction_rating,
                'created_at' => $ticket->created_at?->toIso8601String(),
                'updated_at' => $ticket->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'support_ticket', $item['id'], Str::limit((string) $item['subject'], 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * What was written in the member's tickets after the first message, on both sides, as their ticket page shows it; a ticket's conversation is kept
     * together. Which member of staff answered is not said, and a member of staff's answers to other people's tickets are not their own data.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function supportMessages(User $user, $csv): Generator
    {
        $messages = $this->inOrder(
            fn () => SupportTicketMessage::query()->whereIn('support_ticket_id', $user->supportTickets()->select('id')),
            ['support_ticket_id', 'created_at'],
            fn ($query) => $query->with(['attachments' => fn ($attachments) => $attachments->orderBy('id')]),
        );

        foreach ($messages as $message) {
            $item = [
                'id' => $message->id,
                'support_ticket_id' => $message->support_ticket_id,
                'from' => $message->user_id === $user->id ? 'you' : 'support',
                'body' => $message->body,
                'attachments' => $message->attachments->pluck('name')->all(),
                'created_at' => $message->created_at?->toIso8601String(),
                'updated_at' => $message->updated_at?->toIso8601String(),
            ];

            $summary = $item['from'].': '.$item['body'];
            $this->csvRow($csv, 'support_message', $item['id'], Str::limit($summary, 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * Whether the member found an answer in the help pages useful.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function faqFeedback(User $user, $csv): Generator
    {
        $feedback = $this->inOrder(
            fn () => FaqFeedback::query()->where('user_id', $user->id),
            ['created_at'],
            fn ($query) => $query->with('faq:id,question'),
        );

        foreach ($feedback as $answer) {
            $item = [
                'id' => $answer->id,
                'faq_id' => $answer->faq_id,
                'question' => $answer->faq?->question,
                'helpful' => $answer->is_helpful,
                'created_at' => $answer->created_at?->toIso8601String(),
                'updated_at' => $answer->updated_at?->toIso8601String(),
            ];

            $summary = ($item['helpful'] ? 'helpful: ' : 'not helpful: ').($item['question'] ?? '');
            $this->csvRow($csv, 'faq_feedback', $item['id'], Str::limit($summary, 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function wishlist(User $user, $csv): Generator
    {
        $items = $this->inOrder(
            fn () => $user->wishlistItems(),
            ['created_at'],
            fn ($query) => $query->with('product:id,name'),
        );

        foreach ($items as $wished) {
            $item = [
                'id' => $wished->id,
                'product_id' => $wished->product_id,
                'product' => $wished->product?->name,
                'created_at' => $wished->created_at?->toIso8601String(),
                'updated_at' => $wished->updated_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'wishlist_item', $item['id'], Str::limit((string) $item['product'], 120), $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function productReviews(User $user, $csv): Generator
    {
        $reviews = $this->inOrder(
            fn () => $user->productReviews(),
            ['created_at'],
            fn ($query) => $query->with('product:id,name'),
        );

        foreach ($reviews as $review) {
            $item = [
                'id' => $review->id,
                'product_id' => $review->product_id,
                'product' => $review->product?->name,
                'rating' => $review->rating,
                'title' => $review->title,
                'body' => $review->body,
                'status' => $review->status->value,
                'verified_purchase' => $review->verified_purchase,
                'created_at' => $review->created_at?->toIso8601String(),
                'updated_at' => $review->updated_at?->toIso8601String(),
            ];

            $this->csvRow(
                $csv,
                'product_review',
                $item['id'],
                Str::limit($item['rating'].'/5 '.($item['product'] ?? '').': '.($item['title'] ?: $item['body']), 120),
                $item['created_at'],
                $item['updated_at'],
            );

            yield $item;
        }
    }

    /**
     * The badges the member has earned. A row a badge, and a site has a few dozen, so one read.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function badges(User $user, $csv): Generator
    {
        $rows = DB::table('badge_user')
            ->join('badges', 'badges.id', '=', 'badge_user.badge_id')
            ->where('badge_user.user_id', $user->id)
            ->select('badge_user.id', 'badges.name', 'badges.description', 'badge_user.awarded_at', 'badge_user.created_at', 'badge_user.updated_at')
            ->orderBy('badge_user.awarded_at')
            ->orderBy('badge_user.id')
            ->cursor();

        foreach ($rows as $row) {
            $item = [
                'id' => (int) $row->id,
                'badge' => $row->name,
                'description' => $row->description,
                'awarded_at' => $this->time($row->awarded_at),
                'created_at' => $this->time($row->created_at),
                'updated_at' => $this->time($row->updated_at),
            ];

            $this->csvRow($csv, 'badge', $item['id'], Str::limit((string) $item['badge'], 120), $item['awarded_at'] ?? $item['created_at'], $item['updated_at']);

            yield $item;
        }
    }

    /**
     * The points the member was given or lost, and for what. Not who gave them: a reaction's points come from another member.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function reputation(User $user, $csv): Generator
    {
        foreach ($this->inOrder(fn () => ReputationEvent::query()->where('user_id', $user->id), ['created_at']) as $event) {
            $item = [
                'id' => $event->id,
                'event' => $event->event,
                'points' => $event->points,
                'created_at' => $event->created_at?->toIso8601String(),
            ];

            $this->csvRow($csv, 'reputation', $item['id'], $item['points'].' '.$item['event'], $item['created_at'], $item['created_at']);

            yield $item;
        }
    }

    /**
     * The API keys the account has made, revoked and expired ones too. Never the secret: it is shown once, and only a hash is kept.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function apiKeys(User $user, $csv): Generator
    {
        $keys = $this->inOrder(fn () => $user->tokens(), ['created_at']);

        foreach ($keys as $key) {
            $item = [
                'id' => $key->id,
                'name' => $key->name,
                'scopes' => (array) $key->abilities,
                'created_at' => $key->created_at?->toIso8601String(),
                'last_used_at' => $key->last_used_at?->toIso8601String(),
                'expires_at' => $key->expires_at?->toIso8601String(),
                'revoked_at' => $key->revoked_at?->toIso8601String(),
            ];

            // The last thing that happened to a key stands for when it was changed: it was revoked, or else last used.
            $this->csvRow(
                $csv,
                'api_key',
                $item['id'],
                Str::limit($item['name'].': '.implode(' ', $item['scopes']), 120),
                $item['created_at'],
                $item['revoked_at'] ?? $item['last_used_at'] ?? $item['created_at'],
            );

            yield $item;
        }
    }

    /**
     * What the account used of each metered thing, a row a day and meter (not a row a use: an API user has thousands). The database adds them up,
     * so what is read is a row a day, and a year of one meter is 365 of them.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function usage(User $user, $csv): Generator
    {
        $days = UsageEvent::query()
            ->where('user_id', $user->id)
            ->selectRaw('meter, DATE(occurred_at) as day, SUM(quantity) as units')
            ->groupBy('meter')
            ->groupByRaw('DATE(occurred_at)')
            ->orderBy('day')
            ->orderBy('meter')
            ->get();

        foreach ($days as $row) {
            $item = [
                'meter' => $row->getAttribute('meter'),
                'date' => substr((string) $row->getAttribute('day'), 0, 10),
                'units' => (int) $row->getAttribute('units'),
            ];

            // A row a day and meter, as in the JSON: the day is when it was used, and there is nothing to say it changed.
            $this->csvRow($csv, 'usage', $item['meter'].':'.$item['date'], $item['units'].' '.$item['meter'].' used', $item['date'], $item['date']);

            yield $item;
        }
    }

    /**
     * What moderators have told the member: the reason and when, as they can read it in their account. The note for staff and who they were are not
     * the member's to have. A warning, a ban or the lifting of one, as the member was told.
     *
     * @param  resource  $csv
     * @return Generator<int, array<string, mixed>>
     */
    private function moderation(User $user, $csv): Generator
    {
        $actions = $this->inOrder(fn () => $user->moderationActions()->whereIn('type', ModerationAction::TOLD_TO_MEMBER), []);

        foreach ($actions as $action) {
            $item = [
                'id' => $action->id,
                'type' => $action->type,
                'reason' => $action->reason,
                'about' => $action->subject_label,
                'ends_at' => $action->expires_at?->toIso8601String(),
                'created_at' => $action->created_at->toIso8601String(),
            ];

            $this->csvRow($csv, 'moderation_'.$item['type'], $item['id'], Str::limit((string) $item['reason'], 120), $item['created_at'], $item['created_at']);

            yield $item;
        }
    }

    /**
     * The rows of a query in the order it names, a page at a time. The ids are read first, in that order, which is cheap (a number a row, whatever the
     * rows hold), and then the rows themselves a page of ids at a time. A page that began where the last one ended, by an offset or by a value, would
     * skip or repeat a row if one were deleted or added while the export was being made; a list of ids does not.
     *
     * The order is `$order` and then the id, so that two rows with the same time always come out the same way round.
     *
     * @template TModel of Model
     *
     * @param  Closure(): (Builder<TModel>|Relation<TModel, *, *>)  $query  a fresh query each time, for the ids and for each page
     * @param  list<string>  $order
     * @param  (Closure(Builder<TModel>|Relation<TModel, *, *>): mixed)|null  $page  adds to the query of a page what it is read with: the columns, the relations
     * @return Generator<int, TModel>
     */
    private function inOrder(Closure $query, array $order, ?Closure $page = null): Generator
    {
        $ordered = $query();

        foreach ($order as $column) {
            $ordered->orderBy($column);
        }

        // One row at a time, so that what is held is the list of ids and not a row object for each of them (`pluck` reads them all first: about 500 bytes a row).
        $ids = [];

        foreach ($ordered->orderBy('id')->toBase()->select('id')->cursor() as $row) {
            $ids[] = $row->id;
        }

        foreach (array_chunk($ids, static::PAGE) as $slice) {
            $read = $query();
            $read->whereIn('id', $slice);

            if ($page !== null) {
                $page($read);
            }

            $rows = $read->get()->keyBy('id');

            foreach ($slice as $id) {
                // A row removed since the ids were read is not there any more, and is not in the export.
                if ($rows->has($id)) {
                    yield $rows->get($id);
                }
            }
        }
    }

    /**
     * A time read without a model (a pivot, the Discord companion's table), as the rest of the export writes times.
     */
    private function time(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse((string) $value)->toIso8601String();
    }

    /**
     * One row of `export.csv`. The summary is what somebody typed: the member's own comment, post, ticket subject or key name, and also the reason a
     * moderator gave and the name of a product, which somebody else wrote. A spreadsheet runs a cell that starts with `=`, `+`, `-` or `@` as a formula
     * (CWE-1236), so the summary goes through `CsvCell::text()`; the rest of the row is ids, dates and fixed words. `CsvRow` writes the line.
     *
     * @param  resource  $handle
     */
    private function csvRow($handle, string $type, int|string $id, string $summary, ?string $createdAt, ?string $updatedAt): void
    {
        CsvRow::write($handle, [$type, $id, CsvCell::text($summary), $createdAt, $updatedAt]);
    }
}
