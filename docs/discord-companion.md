# Discord companion integration

MetaForger ships the [`metagrenade/metaforge-discord`](https://github.com/MetaGrenade/MetaForge-DiscordBot/tree/main/laravel) package for role sync, bot webhooks, and Discord notification opt-in.

## Install

The package lives in the MetaForge-DiscordBot monorepo (`laravel/`). This app registers an inline Composer `package` repository (see root `composer.json`) that clones `main` and autoloads `laravel/src/`; `composer.lock` pins the commit. To move to a newer one, run `composer update metagrenade/metaforge-discord`, and check that the lock file names a commit and not `main`.

```bash
composer install
php artisan migrate
php artisan discord:ping
```

`config/discord.php` is part of this repository, so there is no configuration to publish. Publishing the package's own with `--force` would replace it, and with it the rules for [who can change what](#who-can-change-what).

For local package development, swap the inline repository for a path repo pointing at a checkout of `MetaForge-DiscordBot/laravel`.

## Environment

Set bot and guild credentials (see `.env.example`). Users must link Discord via existing OAuth (`social_accounts` with `provider = discord`).

Run the gateway bot from [MetaForge-DiscordBot/bot](https://github.com/MetaGrenade/MetaForge-DiscordBot/tree/main/bot) with `METAFORGE_WEBHOOK_URL` set to your app URL and the same shared secret as `DISCORD_BOT_SHARED_SECRET`.

Three things the site and the server need:

- **The bot's own role stands above every role it gives or takes** in the Discord server's role list. Discord refuses the rest.
- **A queue worker and the scheduler.** Role changes, tickets and notifications are queued; the package schedules its hourly role check, its daily clean-up and the forum feed itself.
- **A cache that all app servers share**, if there is more than one. A signed request from the bot is accepted once, and the cache is where that is remembered.

After an update, deploy the site first, run `php artisan migrate` and `php artisan queue:restart`, and then restart the bot.

## When roles change

A role given or taken on the site reaches Discord within seconds, and so does linking an account or joining the server. A mapped Discord role is taken away when the member loses the site role, unlinks Discord or deletes the account. A role that came **from** Discord (*sync from Discord*) is taken away on the site when the member leaves the server.

The switches for each of these, and what happens while Discord or the bot is away, are in the companion's [operations.md](https://github.com/MetaGrenade/MetaForge-DiscordBot/blob/main/docs/operations.md) and `laravel/config/discord.php`. A setting that `config/discord.php` here does not name is read from the package's.

## UI

| Area | Route |
|------|--------|
| ACP role mappings | `/acp/discord/role-mappings` |
| ACP sync status / manual sync / DLQ | `/acp/discord/sync` |
| User Discord notification opt-in | `/settings/discord-notifications` |

JSON APIs are provided by the package under `/discord/admin/*` and `/discord/user/notification-preferences`, protected by the middleware lists in `config/discord.php` (see below for the admin one).

The dropdown of Discord roles on the role mappings page is filled by asking Discord, once per visit, and only for somebody who can add a mapping. On a site where `DISCORD_BOT_TOKEN` or `DISCORD_GUILD_ID` is empty (every new site), the page does not ask: the *Add mapping* card says **Discord is not set up on this site**, names the two settings and points here, and the dropdown and *Add mapping* stay off. The mappings already saved are listed either way. When Discord does not answer, the *Add mapping* card says **The Discord roles could not be loaded**, gives the reason the site was told and offers *Try again*; the mappings you already have are shown either way. The usual causes are a wrong `DISCORD_BOT_TOKEN` or `DISCORD_GUILD_ID`, a bot that is not in the server, and a host that cannot reach discord.com.

*Add mapping* is off until the list of current mappings has arrived. When the site cannot give the list, the *Current mappings* card says **The mappings could not be loaded**, with the reason and *Try again*, and adding stays off until a try succeeds.

The Discord pages (role mappings, sync, and a member's Discord notifications) wait 15 seconds for each answer (`DISCORD_REQUEST_TIMEOUT_SECONDS` in `resources/js/lib/discord-api.ts`). A request that gets no answer in that time fails with "The site did not answer within 15 seconds.", and one that could not be sent at all with "The site could not be reached", so a page says what went wrong instead of "Loading…" for ever.

### Who can change what

The admin routes need a member of staff with `system.acp.view`. That is enough to open the two admin pages and read their lists. **Every change needs `system.acp.edit`**: adding, changing or deleting a mapping, syncing a user, and retrying failures.

A mapping with **sync from Discord** on gives its site role to any member whose linked Discord account is given the Discord role it names. So a mapping is changed only by somebody who could give that role themselves ([acp-permissions.md](acp-permissions.md#giving-permissions)):

- **an administrator** maps any role;
- **anybody else** adds, changes or deletes a mapping only of a role whose every permission they hold, and never of `admin`, `editor` or `moderator`. The page offers them no other role. A mapping whose role is no longer there, they can only delete;
- **sync from Discord also takes the role away** from a linked account that lacks the Discord role. While somebody has the role, only an administrator can switch it on, or point a mapping that has it on at another role or Discord role. Whoever may change the mapping can switch it off or delete it;
- **linking a Discord account to a member by hand** (**Admin → Users → Edit**) is refused to them while a mapping that syncs from Discord names a role they could not give.

Think about who can hand out the mapped Discord role on your server: for the site, they hand out the site role.

The rules for the Discord pages are `App\Http\Middleware\RestrictDiscordAdminChanges`, the last entry of `admin_middleware`. The package runs the list it finds there, so if you published your own `config/discord.php` or changed the list, keep that entry.

Every change on these pages is in the [audit log](audit-log.md), refused ones too: a mapping with what it was and what it became, and a sync of one member in that member's history. The log is written by middleware of the `web` group, so keep `web` in the list as well.

### Sync dead-letter queue (operators)

When Discord role sync jobs fail after retries, rows land in `discord_sync_failures`. On **ACP → Discord sync**, the **Sync dead-letter queue** panel lists unresolved (and resolved) failures, shows the **Unresolved DLQ** count from `GET /discord/admin/sync/status`, and lets you **Retry batch** (same as `php artisan discord:retry-failures --limit=N`) or **Retry selected** rows via `POST /discord/admin/sync/failures/retry`. The list API accepts `?unresolved=1` to return only open rows; omit it for all rows (the ACP **Resolved** filter applies client-side on each page).

## Notifications pattern

`App\Notifications\SupportTicketAgentReply` implements `DiscordNotifiableNotification` and sends via `DiscordWebhookChannel` when an agent replies on a ticket (category `support_ticket_reply`). It reaches the member as a direct message from the bot, if they turned the category on and have a Discord account linked; it is never posted in a channel. Copy this pattern for other high-value notifications.

## New forum threads

`App\Events\ForumPostCreated` is raised for replies only, so it does not announce a new thread. The forum's own feed does; the package reads it every 15 minutes:

```env
DISCORD_FORUM_CROSSPOST_ENABLED=true
DISCORD_FORUM_CROSSPOST_CHANNEL_ID=
DISCORD_FORUM_RSS_URL="${APP_URL}/forum/feed"
```

## Moderation staff mirror

When a moderator records a warning, ban, unban, or content removal, `App\Support\Moderation\Moderation` dispatches `App\Events\ModerationDiscordMirror`. The companion listens when the class is listed in `config/discord.php` → `moderation_event_classes` (default via `DISCORD_MODERATION_EVENT_CLASSES`).

Set staff channel credentials and optional deep-link template in `.env` (see `.env.example`):

| Variable | Purpose |
|----------|---------|
| `DISCORD_MODERATION_MIRROR_ENABLED` | Master switch (companion respects this when posting) |
| `DISCORD_MODERATION_CHANNEL_ID` | Private staff channel (bot token path) |
| `DISCORD_MODERATION_WEBHOOK_URL` | Alternative webhook-only posting |
| `DISCORD_MODERATION_URL_TEMPLATE` | Embed link; `{user_id}` and `{action_id}` placeholders |
| `DISCORD_MODERATION_STAFF_REASON_IN_EMBED` | Include truncated public reason in staff embeds (default off) |

Full wiring and security notes: [MetaForge-DiscordBot docs/moderation-discord.md](https://github.com/MetaGrenade/MetaForge-DiscordBot/blob/main/docs/moderation-discord.md).

Optional bot ingest without host events: `POST /discord/bot/moderation` (HMAC, same as other bot routes).
