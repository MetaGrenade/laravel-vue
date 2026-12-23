# Members

A public page for each account, and a directory of them.

> **Status:** built: the directory, a profile, [pictures](#pictures) that are files of the site's own, links from a forum post and a blog comment, the sitemap, following a member ([member-follows.md](member-follows.md)), and direct messages ([direct-messages.md](direct-messages.md)). **Not built:** see [below](#not-built).

## Using it

**Members** in the header opens the directory. It lists everyone who is not banned, newest first, and can be sorted by name or reputation or searched by name. A card shows the picture, the name, when they joined, their reputation and the start of their bio. While the forum is on, **Leaderboard** ranks who has earned the most and lists the latest public points ([leaderboard.md](leaderboard.md)).

A profile shows the same, plus the bio, the links they added, their badges, and (while the forum is on) their signature, how many public threads they have started, how many replies they have made in other people's threads, and the latest few of each. While the forum is on, a signed-in member can ignore them or follow them from the profile ([forum-ignores.md](forum-ignores.md), [member-follows.md](member-follows.md)). A signed-in member can also message them ([direct-messages.md](direct-messages.md)). While the blog is on it also says how many of their comments are on published posts. **Settings → Profile** links to the person's own page. A name on a forum post and on a blog comment opens the profile.

The address is the account's id (`/members/42`), not the name. A name can change, and it can contain characters that do not belong in an address, so an old link keeps working.

## What is left out

- **A banned account** is not in the directory, not in the sitemap, and has no profile (the address answers "not found"). That is what keeps a spam bio from staying up. Their name can still be on a post until a moderator [takes down what they posted](moderation.md#taking-down-what-a-member-posted).
- **The email address**, the time zone, the language, and when they were last here. The directory searches names only, so typing an email address finds nobody.
- **Anything that is not public.** An unpublished or held thread, a deleted or held reply, a reply in a thread they started (it belongs to that thread), a comment that is not approved, and a comment on a post that is not published. A link that is not an `http` or `https` address, or that hides a login in the address, is dropped. A picture is always a file of the site's own ([below](#pictures)).
- **The forum, when it is switched off.** No signature, no threads and no replies. The same for the blog's comment count.

A search, and any page after the first, asks search engines not to index it. The directory itself and each profile are in the sitemap.

## Pictures

A member's picture is a file the site keeps, never an address somewhere else. Until 1.0 a member could type the address of any picture on the web, and every page that showed it made each visitor's browser ask that host for it: the host, which the member chose, learnt the visitor's IP address and which page they were on. Now a picture comes from one of two places.

- **An upload**, in **Settings → Profile → Picture**: a JPEG, PNG, WebP or GIF (its first frame) of up to 2 MB (`AVATAR_MAX_KILOBYTES`, [configuration](configuration.md#files-and-uploads)). **Remove picture** takes it away. A member without one is shown with their initials.
- **The picture of a sign-in provider** (Google, Discord, Steam), copied **once**, by the server, when an account is made by signing in with that provider, or when a member who has no picture links one ([social-login.md](social-login.md#pictures-from-a-provider)). Signing in again later does not copy it again, so a picture the member removed stays removed.

Either way the file is read by what it is, not by its name or the type the browser gave (`finfo`), decoded, and drawn again as a **square WebP of 256 pixels** from the middle of the picture (a smaller one is not enlarged), the same way as forum and product pictures ([images.md](images.md)). Nothing of the file that was sent is served: not its metadata, not anything hidden after the picture, not a script in a file that only claims to be a picture. What is not a picture is refused with a message and nothing is kept.

The file is on the public disk at `avatars/{40 random letters and digits}.webp`, so its address cannot be guessed from the member. The row keeps that path in `users.avatar_path`; every page, and the data export, are sent its address as `avatar_url` (null for initials), which follows `PUBLIC_DISK_URL` if the public disk is behind a CDN. The old file is deleted when a picture is replaced or removed, and with the account ([account-deletion.md](account-deletion.md)). Only a path of that shape is ever deleted because a row names it.

**Staff** can take a picture away (**Admin → Users → Edit → Remove this picture when saving**), for one that should not be there. They cannot give a member one, and a blog post's editor no longer has an "Avatar URL" for its author.

Uploads and removals count against a limit of 10 a minute for each member (the `avatars` limiter), because each upload is decoded and drawn on the server.

**A site that ran an earlier version** had typed addresses in `users.avatar_url`. The migration `keep_member_pictures_as_files` empties them and drops the column, so those members are shown with their initials until they upload a picture or link a provider ([upgrading.md](upgrading.md)). The addresses are not fetched: that would be the server asking hosts that members chose for whatever they serve.

## Not built

- **Last seen.**
- **Their product reviews**, support tickets, orders and anything else that is not a public post.
- **Editing the profile from this page.** That stays in Settings → Profile.
- **A picture at more than one size.** Every page is sent the 256 pixel file, which a list shows at 44 to 56 pixels ([images.md](images.md#not-built)).
- **Copying a provider's picture again when it changes there.** It is copied once; a member who wants the new one uploads it.

## Testing

`tests/Feature/Members/MemberDirectoryTest.php`: who the directory lists and in what order, that a search matches a name and not an email, that a banned account is absent and has no page, what a profile shows and what it refuses (taken-down posts, a script in a bio, a link that is not a web address), that switching the forum off removes that part, and that the sitemap lists a profile and not a banned account.

`tests/Feature/Settings/AvatarUploadTest.php`: an upload is kept as a square 256 pixel WebP under a random name, a small one is not enlarged, nothing of the file that was sent survives (a script after the picture), what is not a picture is refused whatever it is called or claims to be (text, a page, an SVG, a damaged PNG) and nothing is kept, a file over the limit is refused in words that give the limit, a new picture deletes the old file and a refused one keeps it, removing deletes the file, a row that names another file of the disk never gets it deleted, the picture goes with the account (deleted by the member, or by staff from a model that did not select it), staff can take a picture away and cannot give one, the profile form takes no typed address, and uploads are counted. `tests/Feature/Auth/ProviderAvatarCopyTest.php`: see [social-login.md](social-login.md#testing). `tests/Feature/Members/PicturesComeFromTheSiteTest.php`: the directory, a profile, the leaderboard, a thread, a blog post and its comments, and the header are sent no picture that is not the site's own, and never the provider's address that a linked account keeps. `tests/Feature/Database/MemberPicturesMigrationTest.php`: the migration on a site that had typed addresses.
