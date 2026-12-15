# Notifications and the bell

How a notification reaches a member, what the bell in the header does with it, and what the tests hold in place.

> **Status:** built: the preferences, the notice in the site, the email, the browser alert, and the bell with its three buttons. Not built: a page that lists every notification, ever (the bell shows the ten newest unread ones), and marking a notice read when the bell is opened. See [What it does not do](#what-it-does-not-do).

## The three channels

| Channel | What the member sees | Called in Settings |
|---|---|---|
| `database` | A line in the bell, stored until it is dismissed, or read and then [kept 30 days](#how-long-a-notice-is-kept) | In-app |
| `mail` | An email, to a verified address only; it says how to stop it ([email.md](email.md#how-to-stop-an-email)) | Email |
| `broadcast` | The same line, pushed to an open browser so it appears without a reload | Browser alerts |

Each category (blogs, forums, messages, support, privacy) has its own choice of channels in **Settings → Notifications**; `config/notification-preferences.php` lists them. `User::notifyThroughPreferences()` is what community notifications are sent with; it works out the channels from the member's choices.

## One notification, sent in two parts

The notice in the site is written at once, so it is there when the next page is drawn. Everything else (the email, the browser alert) goes through the queue. That is two sends, and Laravel gives every send an id of its own. ("At once" is during the request for something sent to one person, such as a direct message or a support reply. For a post that many people follow it is when a worker picks the job up: see [Telling many people](#telling-many-people).)

`App\Support\Notifications\SplitDelivery` makes both parts carry **the same id**. It is used by `User::notifyThroughPreferences()`, by the support desk (`SupportTicketNotificationDispatcher`) and by the data export. Without it the alert pushed to the browser had an id that belonged to no stored row, and every button on it asked the server about something that did not exist.

One rule for anyone sending a notification this way: the closure given to `SplitDelivery` must return a notification of its own (a clone, or a new one) for each part, because the id is set on what it returns. Returning the object you also hand to another member would give them the same id, and the second row would not be stored.

## Telling many people

A new reply tells everyone who follows the thread, everyone who follows the author, and everyone the post names with `@`. A comment on a blog post tells everyone who follows its comments, and the post's author. Telling one member costs two queries (their notification settings, the notice in the site) and two queued sends (the email, the browser alert), so a loop in the request cost **4,002 queries and 4,000 queued sends at 2,000 subscribers**, 1.6 seconds and 26 MB, even with the database in memory and the queue faked (on a real database every query is a round trip as well). A member with ten thousand followers could not post.

The request now only works out **who** is to be told (ids, never a list of members) and queues `App\Jobs\NotifyMembers`, a hundred members to a job (`NotifyMembers::CHUNK`). The same request is **11 queries, 70 ms and 2 MB** at 2,000 subscribers, and queues 21 jobs. A worker then does what the request used to, member by member, with `User::notifyThroughPreferences()`, so everyone's choices count exactly as before.

- **Where it is used:** `ForumPublisher` (the thread's subscribers, the author's followers, the people mentioned), and `BlogCommentController` and `Api\V1\BlogCommentController` (through `Blog::commentRecipientIds()`). Anything new that tells a *group* uses `NotifyMembers::dispatchInChunks($ids, $notification, 'category')` and not a loop. One member is still told directly.
- **The settings are read once for the hundred**, not once for each (`with('notificationSettings')`). A member then costs one query, the notice.
- **One member who cannot be told does not stop the rest:** the exception is reported (`report()`), and the job goes on.
- **A job is not tried twice** (`$tries = 1`). A retry would tell the members it had already reached a second time, and a missing notice is better than a double one. A worker that is killed in the middle of a job loses at most the rest of its hundred, which is why the jobs are short.
- **The job waits for the commit** (`afterCommit()`), so a worker never looks for a post the request has not saved yet.
- **A post that a moderator took down is not told about either.** Clearing out a member's content (`MemberContent::takeDown`) does not delete it: the replies are soft-deleted, the threads unpublished, the blog comments rejected. The queue restores a soft-deleted model from its id all the same, so the emails already queued went out with the excerpt of what had been taken down. The five notifications implement `AboutContentThatCanBeTakenDown`: `NotifyMembers` asks it before it tells anybody (so nothing goes in a bell or the morning digest), and `shouldSend()`, which the framework asks before every send in the worker, says no for each email still waiting. A reply is taken down when it is deleted, held for review, or in a thread that is not published (`ForumPost::isTakenDown()`); a comment when it is not approved. A line already kept for the morning digest is asked about again when the digest is made up, since it can wait a day ([email-digests.md](email-digests.md)): it remembers the reply or comment it is about (`ForumPost` and `BlogComment` implement `CanBeTakenDown`), and one taken down or deleted since is left out. What was put in a member's bell *before* the take-down stays there (its link then opens a page that is not there).
- **A post that is gone by then is dropped, not failed.** A moderator who removes a spammer's post a minute after it was made, with a worker some way behind, used to leave a failed job for each hundred members still to be told and one more for the email of every member already told (up to 2,020 for a thread of 2,000 followers, kept 30 days and counted by an alert on failed jobs). `NotifyMembers` and the five notifications about a post, a comment or a message (a thread update, a mention, a followed member posting, a blog comment, a direct message) have `$deleteWhenMissingModels`, the framework's own opt-in (the notifications through `DroppedWhenItsSubjectIsGone`), so a worker that finds the thing gone deletes the job. Nothing else has it: a notice about an order, a payment or a security change **fails**, because there a missing row is more likely one that is not committed yet than one that was deleted, and a failed job can be retried while a dropped one cannot.
- **It needs the worker.** Without one, the notices and alerts for followers and subscribers wait in the queue like the emails ([deployment.md](deployment.md)). With `QUEUE_CONNECTION=sync` everything is done during the request, as it was before, and is as slow as it was.
- **Who is told is decided when the post is made, and who is deleted or has changed their mind by the time a worker runs is decided then:** a member who is gone is skipped, and a member's choices are read when they are told.

## Who a post mentions

`ForumPublisher::resolveMentionedUsers()` works out who a post names (not its author), and `App\Support\Forum\MentionParser` reads the post as it is stored. A nickname is anything up to 255 characters that nobody else has and that shows as what it is (`Ada Lovelace`, `Zoë`, `Łukasz`, `Ada.`; no invisible or text-direction characters and no space but the ordinary one, `App\Rules\NameThatShows`), so there are two ways to name one:

- **The editor's node.** Choosing a member from the list writes `<a data-type="mention" data-nickname="Ada Lovelace">@Ada Lovelace</a>` (a `span` when there is no profile link), and the name in it is the name that is looked up, spaces and all. A node is believed when what it shows is the name it carries (case and the space between words do not count), so a reader who sees `@Bob` is never told a different member. One that does not match, or has no name, is read as the text it shows. A believed node's text is taken out before the rest is read, so the first word of `Ada Lovelace` is not read again as a member called `Ada`.
- **`@nickname` typed in the text** (a post made through the API, or typed by hand). It runs for 2 to 50 letters or digits of any language, marks, `_`, `.` and `-`, and stops at anything else, so a name with a space can only be named by the editor's node. The `.` or `-` that ends a sentence (`Thanks @Ada.`) is not told from one that ends a name (`Ada.`), so every shorter name it can be is a candidate and the longest one that is a member is who is meant.

The author is dropped last, not in the query: a member who writes `@Ada.` about themselves has not named the member `Ada`. The text is made with `PlainText`, so a block is a space and `<p>Thanks</p><p>@Ada look</p>` has the at sign after a space. A name is compared in lower case in PHP, and not by the database's collation: the query finds the candidates, and `mb_strtolower` decides which member answers to which. On a database whose collation ignores accents, a typed `@zoe` does not find the member `Zoë`; `@Zoë` and the editor's node do.

## What the bell does

The page is given the member's **unread** notifications, newest first, ten at most, with the count of all of them (`notifications` in `HandleInertiaRequests`). Each line has a `title`, an `excerpt`, a `url`, and `data`, which is what the notification stored. The `excerpt` of a forum notice is the start of the post as the member wrote it, on one line: `Don't` and `Q&A`, not the entities the post is stored with, and two paragraphs or two list items are two words (`App\Support\Text\PlainText`; the email says the same in its body).

When an alert is pushed over the websocket, the header adds it at the top without a reload. What Laravel pushes is **not** the shape the page was given. The notification's own fields sit at the top level, next to the id and the type:

```json
{ "title": "New reply in \"Something to Test\"", "excerpt": "Ada: it works", "url": "/forum/…", "thread_title": "Something to Test", "id": "6b0f2c1e-…", "type": "App\\Notifications\\ForumThreadUpdated" }
```

`resources/js/lib/notifications.ts` turns that into a line of the list (and understands the stored shape too). An alert whose id is already in the list is not counted twice. The title is chosen as the server chooses it: `title`, then `thread_title`, then the word "Notification", which means the notification stored neither.

| Button | Request | Does |
|---|---|---|
| The line | `POST notifications/{id}/read`, then visits its `url` | Marks it read, then opens it |
| Mark read | `POST notifications/{id}/read` | Marks it read |
| Dismiss | `DELETE notifications/{id}` | Deletes it |
| Mark all read | `POST notifications/read-all` | Marks every unread one read |

An id that is not one of the member's stored notifications is **not an error**: the request changes nothing and the page comes back. That happens for an alert that was only pushed (the member turned the notice in the site off but kept the browser alert), for one dismissed in another tab, and for somebody else's id, which is answered exactly like one that does not exist. So is text that is not shaped like an id at all: the column is a `uuid`, PostgreSQL refuses to compare it with anything else (a 500), so the controller only looks up what is UUID-shaped (`NotificationBellTest` runs this on every database CI uses). It used to answer 404, and the bell showed that as an error dialog.

## How long a notice is kept

The bell shows the notices that have not been read, and no page lists one that has, so a notice that was read is a row nobody can see. `PruneReadNotifications` runs every night at 04:00 and deletes the ones that were **read** more than `NOTIFICATIONS_READ_RETENTION_DAYS` days ago (30; `0` keeps them for ever). It needs the scheduler and a worker, like the other nightly jobs ([the queue](redis.md#the-queue)).

- **A notice that has not been read is never deleted**, however old: it is in the bell, and its count is on every page. A member who never opens the bell keeps all of theirs; that is the count's [8 ms for 40,000](indexes.md#left-alone-in-the-bell), and "Mark all as read" ends it.
- **The 30 days count from when it was read**, not from when it was made. A notice from last month that a member reads today is not theirs to lose tonight.
- **Dismissing deletes at once** (the button in the bell), as before.
- **The job reads the table, and there is no index for it.** The question is "read before this date", and `notifications` has no index that starts with `read_at`. Measured on MariaDB 11.4 with 1,000,000 notifications (one run each): the nightly run that deletes 20,000 took 2.0 s, and a second connection inserting a notice every 20 ms was held up 0.43 s at the worst; with an index on `read_at` it took 0.37 s and 0.08 s. That index was not made: it costs 52 MB on those rows (231.9 to 283.6 MB), 46% more time for 100,000 rows inserted in batches (6.2 s to 9.0 s) and 6% for one at a time (4.3 ms to 4.6 ms), and it made the first night, deleting 800,000, slower (22.6 s without, 36.4 s with, because every deleted row has one more index to leave). A full scan grows with the table and I measured only this size; a site with tens of millions of rows that sees the job hold up writes can add `create index notifications_read_at_index on notifications (read_at)` itself (on PostgreSQL, `CREATE INDEX CONCURRENTLY`).

## What the tests hold in place

| Test | Where |
|---|---|
| The retention (30 days, none at 0 or below, the boundary, counted in days, from when it was read, a setting missing from the config file); a notice that has not been read is never deleted; a backlog of more than one chunk (5,300); every member loses only what they read and the bell is what it was; the job is scheduled at 04:00 | `tests/Feature/Housekeeping/ReadNotificationsTest.php` |
| The two parts share one id; every member gets an id of their own; the id in the browser alert is the stored row's, and its fields are at the top of the push; the three buttons, for a notice that is stored, not stored and somebody else's | `tests/Feature/Notifications/NotificationBellTest.php` |
| The same for the support desk and the data export | `SupportTicketNotificationTest`, `DataExportTest` |
| A big group becomes jobs of a hundred with every member in one; nobody to tell queues nothing; a job is not tried twice; each member is told by their own choices; the settings of a group are one query; one member who cannot be told does not stop the rest; a member who is gone is skipped | `tests/Feature/Notifications/NotifyMembersTest.php` |
| A reply that is deleted, held or in an unpublished thread, and a comment that is rejected, is not emailed, not put in a bell and not kept for the digest, whether the emails are queued already or the telling is still waiting, and when the moderator's own `takeDown` does it; exactly the five notifications say they can be taken down | `tests/Feature/Notifications/NothingToTellAboutTest.php` |
| A line kept for the morning email is left out when its reply or comment was taken down or deleted in the meantime | `tests/Feature/Notifications/DigestSkipsTakenDownTest.php` |
| A post, a comment or a message that is deleted before the telling, or before the emails, leaves no failed job and sends nothing (the database queue and a real `queue:work`); one that is still there is told about as before; exactly those five notifications are dropped, an order or a security notice is not | `tests/Feature/Notifications/NothingToTellAboutTest.php` |
| A reply, a comment on the web and a comment through the API queue the telling and do none of it; who is in the list (not the one posting, not the ignorer, not the banned, not twice) | `MemberFollowTest`, `BlogCommentNotificationsTest`, `BlogApiTest` |
| A push becomes a line (title, text, link, either shape, no id, not counted twice, at most ten) | `scripts/notifications.test.mjs`, run by `npm run bundle:test` |

The browser alert is only checked as far as the push: the header is not driven through a real websocket by any test.

## Trying it locally

The alert needs a Pusher-compatible server (`BROADCAST_CONNECTION=pusher`, `PUSHER_*` and the matching `VITE_PUSHER_*` in `.env`), and Vite rebuilt after changing them. Without `VITE_PUSHER_APP_KEY` the header never connects (`resources/js/lib/echo.ts`), and the bell only changes when a page is loaded. A notification that sends its alert through the queue needs a worker (see [redis.md](redis.md#the-queue)); the community ones push at once, whether a worker is running or not (`SendsBroadcastsSynchronously`).

## What it does not do

- **Mark a notice read when the bell is opened.** Nothing does, on purpose: a notice is read when it is clicked, marked or marked all.
- **List more than ten.** The bell says there are more; there is no page for the rest.
- **Replay what was missed.** An alert pushed while no browser was open is only the stored notice, shown the next time a page loads.
- **Keep an alert that has no stored notice.** A member who turned *In-app* off but kept *Browser alerts* is pushed an alert and nothing is stored. It is in the bell until the next response that carries the notifications list (the next page, or any button in the bell, which then lists only what is stored), and its buttons change nothing on the server.
