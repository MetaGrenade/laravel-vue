# Bundle budget

How CI keeps the front end from getting heavier unnoticed: after `npm run build`, the size of what the browser downloads is held to numbers that are set on purpose.

> **Status:** in place and run by CI (the `bundle (size budget)` job). Not built: a budget on how fast a page renders (Lighthouse reports it, see [lighthouse.md](lighthouse.md), but no time fails a run), a budget on the images a page shows (the image pipeline), and a budget for the server-rendered build.

## Why

A page can pass every test and still be slow to open, because it ships more JavaScript than it needs. Nothing in a pull request shows that: the diff is a few lines, and the library that makes the page heavy is one `import` away. The roadmap's target is a Largest Contentful Paint under 2.5 s on 4G for the home page, blog post and product pages, and bytes are the part of that a pull request can change.

## What is measured

Sizes are **gzipped bytes**, which is what every host can send (brotli is smaller still, where it is on). They are read from the build's `manifest.json`, so what counts is what the browser requests, not what is in the source.

| Number | What it is | Now | Allowed |
|---|---|---|---|
| JavaScript every page loads | The app entry and everything it imports statically | 100,981 | 112,000 |
| Stylesheet every page loads | `resources/css/app.css` | 26,124 | 29,500 |
| Largest script | Any one script the build makes, loaded at once or on demand, apart from one that [has a limit of its own](#a-script-that-is-allowed-more) | 140,588 | 155,000 |
| The typical page | What the middle page of the 137 adds to the first two (its own chunk, its stylesheet, the chunks it shares with other pages such as the layout), counted once | 83,109 | 89,500 |
| Any one page | The same for each page | 111,000 or its own limit | |

*Now* is what a clean build of `main` weighed on 2026-12-13 (commit `e7aaaff2`, `npm run build` with no Pusher key). It is a snapshot and moves with every change; `npm run bundle:check` prints today's numbers for your build, and CI prints them on every run. The stylesheet is built from the project's own files only (`StylesheetSourcesTest` fails on an `@source` line that points into `storage/`), so a checkout where the site and its tests have run builds the same CSS as a clean one. It did not: the compiled Blade views Laravel keeps in `storage/framework/views` were read too, and added about 3 kB gzipped (29,119 against 26,124 bytes) from classes of the framework's own error pages and mail templates that no page of the site uses.

The limit for any one page was 110,000 until 2026-12-22. The banner that tells staff a live site runs with `APP_DEBUG=true` ([security.md](security.md)) is part of the admin layout, so every admin page pays for it, and `acp/Tokens.vue`, then 325 bytes under, went over by 112. The banner is loaded with `defineAsyncComponent` and fetched only when the server says to show it, so each page pays about 440 bytes for the loader and the 700 bytes of the banner itself only when it is shown. The limit is now 111,000.

Pages are loaded on demand, so a heavy library that one page uses costs that page and no other. A first visit to the home page is the 127,105 every page loads plus the 104,665 `Welcome.vue` adds: about 232 kB needed before it appears (a signed-in user's browser also prefetches the rest of the build, see the end of this page, and a visitor's does not).

The typical page is there because a change to the layout or a shared component makes every page heavier by a little, and no page is then over its own limit. The middle page moves when that happens and does not when one page grows.

The largest script is there because a library imported lazily (the Tebex checkout script, for one) is not part of any page's number and could otherwise grow without anything noticing. It also holds the editor's chunk, which the forum pages load, to what it weighs now.

## Pages that are allowed more

A page that needs a heavy library has a limit of its own in `scripts/bundle-budget.json`, with the reason next to it:

| Page | Limit | Why |
|---|---|---|
| `ForumThreadCreate.vue` | 233,000 | The rich-text editor (141 kB): the page is for writing |
| `acp/Support.vue`, `acp/Blogs.vue`, `Dashboard.vue`, `acp/Dashboard.vue` | 161,000 to 192,000 | Charts (68 kB) |
| `acp/CommerceProductEdit.vue` | 122,000 | Options, variants, prices and pictures on one page |
| `acp/Tokens.vue` | 121,000 | The token list, the activity log and the forms that make and edit a token, with their scope picker and member search, on one page |

`acp/Tokens.vue` got its own limit on 2026-12-24. It pulls in no heavy library: it adds 109,246 bytes, about 70,000 of them the layout every admin page has, and had 2% left under the 111,000 for any one page. A site built on MetaForger adds pages of its own, Vite then divides the shared chunks differently, and the same unchanged page weighed 113,042 on one such site. The limit is what the page weighs today plus a tenth, as for the others.

A limit for a page that no longer exists fails the check, so the file does not collect old entries, and a limit without a reason is refused.

### A script that is allowed more

| Script | Limit | Why |
|---|---|---|
| `resources/js/api-docs.ts` | 461,000 | Swagger UI (419 kB): the API reference at `/api/docs`, one third-party bundle in an entry of its own, which no other page loads and no member's browser fetches ahead of time |

A script's limit is under `chunk.overrides` in the same file, named as the build's manifest names it (the source file, for an entry), so a new build, which changes the name of the built file, does not lose it. It raises the limit of that script and of no other. As for a page, a limit with no reason is refused and one for a script that is not built any more fails.

### The editor on the thread page

`ForumThreadView.vue` used to be the first row, at 252,000: it imported the rich-text editor outright, so the page itself needed 141 kB for a reply box a guest never sees. It now draws the editor with `LazyRichTextEditor` (in `resources/js/components/editor/`), which downloads the code the first time the reply box or the edit dialog is drawn. Until it arrives, a stand-in with the editor's id and height holds the place (so nothing jumps and the "quote" button has somewhere to scroll), and if the code cannot be fetched (a tab opened before a deploy, no connection) the box says so and asks for a reload. The page adds 91,117 instead of 229,000 and no longer has a limit of its own. A reader who cannot reply, a locked thread and a guest never draw the editor. What the page puts in the box before the editor exists is kept (the "quote" button works while the editor is still downloading): the editor takes up the page's text when it is drawn and, if the member has a saved draft, puts the draft first and that text after it, as the button does on an editor that is already drawn.

`ForumThreadCreate.vue` still imports the editor itself: the page exists to write in it, so waiting for the code would only delay the page.

Use `LazyRichTextEditor` instead of `RichTextEditor` wherever the editor is behind a condition, a dialog or a tab.

## When a check fails

The failure names what is over and by how much, and for a page what made it heavy. This one is made up:

```
1 over budget:
  - Pricing.vue adds 118,204 B gzipped to the shared bundle, over the 110,000 B it is allowed (largest: chartlib-3f9a.js 61,422, ImpersonationBanner-x.js 39,208, ...).
```

- If the page pulled in a library it does not need, or one it needs only after a click, import it where it is used (`defineAsyncComponent`, `import()`).
- If the growth is real and worth it, raise the number in `scripts/bundle-budget.json` **in the same change**, and say why in the pull request. A page that needs a heavy library on purpose gets a limit of its own with a reason, instead of raising the default for every page.
- If it is the typical page or what every page loads, something shared has grown: look at the layout and `app.ts` first.

## The rule for the numbers

A number is what the build weighs today plus a tenth (rounded up to the next kB), not a target. Query budgets allow a quarter; this one allows less because every visitor pays for these bytes, and because a tenth of the JavaScript every page loads is already about 10 kB. When something gets lighter, lower the number in the change that did it.

## Running it

```bash
npm run build          # the numbers come from the build, so build first
npm run bundle:check   # prints the numbers and the pages closest to their limit; exits 1 when something is over
npm run bundle:test    # tests of the check itself (node:test, no dependencies)
```

`bundle:test` builds small fake builds and checks that the check finds what it should: a dynamic import is not counted as loaded, a shared chunk is counted once, the layout moving the typical page fails, a limit at exactly the size passes and one byte under fails, a script with a limit of its own is held to it and raises no other, an old limit fails.

## What it does not do

- It does not run the app. How long a page takes to draw depends on more than its bytes (images, fonts, the server), and that is what Lighthouse reports ([lighthouse.md](lighthouse.md)): a report, not a budget.
- It does not measure the server-rendered build (`build:ssr`), which runs on the server and is not downloaded.
- It does not count a chunk a page loads after the user does something, apart from holding it to the largest-script limit.
- It does not count what the browser fetches after the page has loaded. A page sent to a **signed-in user** (`PrefetchAssetsForMembers`, which calls `Vite::prefetch(concurrency: 3)` for them and for nobody else) fetches the rest of the build in the background once it has drawn, at low priority and three files at a time: for a member who is not staff everything except the admin pages and what only they import (134 files in Chrome, about 680 kB gzipped), and for staff the admin pages as well (231 files, about 980 kB). That keeps moving between pages quick for someone who will move around the site, and it is why a member on a thread still downloads the editor a moment after the page appears. A visitor gets none of it: their pages are half the size ([performance.md](performance.md#what-a-page-weighs)) and each page fetches what it shows. The budget is about what a page needs to appear and work, which is what its first view waits for, not the total a visit costs.

  The admin pages are 85 of the 137 pages and, with the files that only they import, 97 files and about 297 kB gzipped, so a member who is refused every one of them is not sent them. Vite's prefetch cannot leave pages out, so `StaffAreaVite` (`app/Support/Frontend`, the app's `Vite`) reads the build manifest without the pages in `resources/js/pages/acp` for that request; a page asked for by name is still found. One page in that folder is a member's: `acp/ForumPostHistory`, the history of a post that its author can open. It is listed in `StaffAreaVite::OPEN_TO_MEMBERS` and stays in the prefetch, and `StaffAreaViteTest` fails when a controller outside `Http/Controllers/Admin` renders another page from that folder that is not listed. Staff are the roles that open the admin routes (`ZiggyRouteGroup::STAFF_ROLES`: admin, editor, moderator).

  One limit of the prefetch remains: it starts when a page is loaded as a whole document, so someone who has just signed in (which moves to the dashboard inside the page) starts prefetching with the next full load.
