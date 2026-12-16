# Email design

Every email the site sends (an order confirmation, a failed payment, an API key notice, the "verify your email" and "reset your password" mails Laravel sends itself) comes in **one layout**: the name and colour of the site, a logo or a badge, a footer, a plain-text version, and a dark one for mail apps that are dark.

> **Status:** built: the layout, the theme, the settings, the plain-text version, dark mode, tests that render real notifications, and a daily digest of community email ([email-digests.md](email-digests.md)). **Not built:** see [below](#not-built).

## Setting it up

Nothing is needed for a working layout: it takes the site's name (`APP_NAME`) and address (`APP_URL`) and the colour of the site. To make it yours, in `.env`:

| Setting | What it is | Default |
|---|---|---|
| `APP_NAME` | The name in the header, the footer and the page title. | |
| `APP_URL` | Where the header links to. | |
| `MAIL_BRAND_COLOR` | The colour of buttons, the badge and links, as a hex colour (`#4f46e5` or `#45e`). Anything else is ignored and the default is used. | `#4f46e5`, the site's own |
| `MAIL_LOGO_URL` | The address of a logo image (`https://` or `http://`). Without one the header shows a badge with the first letter of the name, and the name. | none |
| `MAIL_FOOTER` | One line under every email, such as a company name and address. | none |

A logo needs to be an image on a public address, as mail apps do not show an image that is inside the email unless it is asked for. About 220 × 48 pixels or twice that is right; it is shown at most that size.

### Readable whatever the colour

You can choose any colour. The layout picks what goes on it so that it can still be read (WCAG's 4.5 to 1):

- the words on a button are **white or black**, whichever reads better on the colour;
- links in the text are the colour itself when it reads on white, **dark** when it does not (a pale yellow);
- links in a dark mail app are the colour **lightened** until they read on the dark page.

## What is in it

| Where | What |
|---|---|
| `config/mail.php` | `markdown.theme` (`brand`), `markdown.paths` (so the layout below is used) and the `brand` settings above. |
| `resources/views/mail/brand.blade.php` | The theme: the CSS of every email. It is a Blade view, not a `.css` file, so the colour can come from the settings. |
| `resources/views/vendor/mail/html/` | The layout (`layout`), the header (`header`) and the message with its footer (`message`). The other parts (button, panel, table) are Laravel's own. |
| `resources/views/vendor/mail/text/message.blade.php` | The plain-text version's footer. |
| `app/Support/Mail/MailBrand.php` | What the views take from the settings, each checked to be what it should be (a colour is a colour, a logo is an address on the web). |

**Dark mode** is in the layout's `<style>`, not the theme, because the renderer inlines the theme into the HTML and leaves media queries out. Apple Mail and the iOS and macOS apps follow it; Gmail's apps and Outlook ignore it and show the light email.

**The header** is a table with the badge and the name, each a link to the site. A link cannot hold a table (the renderer takes the table out of it), so do not wrap them in one.

## Addresses nothing is sent to

No email goes to an address ending in `@oauth.local`, which the site makes up for a member whose provider gave none ([Social login](social-login.md)). `app/Listeners/SkipMadeUpAddresses.php` is asked about every message before it leaves, a notification or not, and takes such an address off it; a message with nobody else on it is not sent, and with `MAIL_MAILER=log` it is not written to the log either.

## When an email cannot be sent

The notifications of the site are queued: the worker sends them, and one that fails is tried again as often as its `--tries` allows, then kept as a failed job ([Deployment](deployment.md)). The exception is an email about a post, a comment or a message that is gone by the time the worker gets to it (a moderator removed it): that is dropped, since there is nothing to tell ([notifications.md](notifications.md#telling-many-people)).

Two emails are sent while the request waits: "verify your email" and the password reset link. If the mailer fails, **the request goes on** and the failure is written to the log. A sign-up is completed and a changed address stays changed. Asking for the verification email again, and changing the address in Settings → Profile (where verification is required), say that it was not sent, and the member can ask again. **The reset form answers as it always does**, so that it cannot be used to find out which addresses have accounts: the log is where you learn of it. A new reset link can be asked for after a minute.

## Writing a notification

Use `MailMessage` as the notifications here do: `greeting()`, `line()`, `action()`. Do **not** call `->view()`, `->markdown()` or `->theme()`: that is a layout of its own, and a test fails when a notification does.

- **Every word is a language key**, in `lang/en/mail.php`: `__('mail.ban_lifted.subject_lifted')`, one whole sentence for each key, with `:placeholders` for names, numbers and dates, and `trans_choice` for anything that counts. The greeting is `MailText::greeting($notifiable)`. The email is written in the language of the person it is for, whatever language the request that caused it was in, and the notice in the site and the browser alert are made from the same keys ([i18n.md](i18n.md#emails)). `tests/Feature/Mail/MailLanguageTest.php` fails for a key that is not in the file and for a value a sentence asks for and is not given.
- **An email to an address that is not a user** (an order's, sent to the address from checkout) has no language of its own: pass one with `->locale(...)`, as the order listeners do with `Order::notificationLocale()`.

- **Text somebody else typed** goes in made safe: the lines are read as Markdown, so a `[Verify your account](https://...)` in a nickname, a message, a thread title or a name on an order would be a link in an email that comes from the site, and `![](https://...)` a picture fetched when it is opened. Use `MailText::inline($text)` for a word or a sentence (a nickname, a title, an excerpt, a customer's name) and `MailText::quoted($text)` for a longer piece, on a line of its own (`->line(MailText::quoted($reason))`: it arrives as a quotation, set apart, with the lines and paragraphs that were typed, and as `> ` lines in the plain-text copy); `ApiKeyCreated::literal($text)` shows it as code. This is for the lines of the email, not its subject, which is plain text. The plain-text copy undoes those backslashes (`MailText::unescape()`, in `resources/views/vendor/mail/text/message.blade.php`), so nobody reading it sees them; a code span is left as it is, so a key's name with a backslash of its own in it (`backup\_prod`) is shown the same in both copies. `tests/Feature/Mail/TypedTextInEmailsTest.php` gives every typed field of every email a link of its own and fails if one leads anywhere, and it fails for an email that is added without being listed there.
- **Secrets are never put in an email.** Say where to find them, and link there ([an order's licence keys](commerce.md) are the example).
- **A link that has to work for somebody who cannot sign in** (a guest's order) is a signed URL.

A `Mailable` is not used anywhere. If one is added, put it through the same layout (`->markdown('...')` with the `mail` components) and add it to `tests/Feature/Mail/BrandedMailTest.php`, which now fails if `app/Mail` exists.

## How to stop an email

An email that the member can switch off in their [notification settings](notifications.md) says so, in two places:

- **The mailbox's own "Unsubscribe"**, from a `List-Unsubscribe` header whose address is the settings page. A member who cannot find the way out of an email they once asked for presses "Report spam", which costs the site its name with the mail provider.
- **A last line in the email**, in both of its copies: "You can change which emails you get in your notification settings", with the link (`mail.switch_off`). The digest has a button to the settings page already, so it is given the header only.

Both come from one call, `SwitchableMail::mark($message)`, at the end of `toMail()`. Which emails are marked is what the settings can really switch off: the six that follow a setting (a message, a blog comment, a followed member, a mention, a thread update, the digest), the tickets (the *Support desk* setting) and the data export (*Privacy tools*). The security notices, a warning or a ban, and what was bought or billed are sent whatever the settings say, and do not say otherwise. `tests/Feature/Mail/EmailsSayHowToStopTest.php` lists every notification that has a `toMail()` and fails when a new one is on neither list, and when the ones that call `SwitchableMail` are not exactly the ones that can be switched off.

The address is the settings page, which asks for a sign-in first. The one-click form of the header (RFC 8058, a `POST` that needs no sign-in, so a mailbox can switch mail off by itself) is not used: it needs a link that anybody holding the email can use, and that is a decision to make on its own.

## Looking at one

Set `MAIL_MAILER=log` and the next email is written to `storage/logs/laravel.log`. To see one without sending it, in `php artisan tinker`:

```php
$user = App\Models\User::first();
file_put_contents('mail.html', (new App\Notifications\SubscriptionCancelledForNonPayment('Pro'))->toMail($user)->render());
```

and open `mail.html`. Mail apps differ more than browsers do: check one that is dark (set the browser's colour scheme) and a phone.

## Testing

`tests/Feature/Mail/BrandedMailTest.php` renders messages (and the real notifications, and Laravel's own) through the layout and checks the header, the colour of the button, the badge and links, the logo, the footer, the plain-text version, the dark styles, that markup in the name or footer is shown as text and not run, that a colour or logo that is not one cannot get into the page, and that no notification picks a layout of its own. `tests/Feature/Mail/EmailsSayHowToStopTest.php` checks that the emails that can be switched off carry the header and the line, and the ones that cannot do not. `tests/Feature/Mail/TypedTextInEmailsTest.php` and `MailTextTest.php` check that what somebody typed is shown as the words it is (see above). `tests/Feature/Mail/MailBrandTest.php` covers what the settings may be and the contrast. `tests/Feature/Mail/MadeUpAddressMailTest.php` sends to made-up and real addresses. `tests/Feature/Mail/MailServerFailureTest.php` takes the mail server away from the sign-ups, the changed address, the second verification email and the reset form.

## Not built

- **A different footer for each email.** The footer is the same for all; some emails go to people with no account (a guest's order), and some ignore the settings (security notices). The way to stop an email is a line of the email, not the footer ([above](#how-to-stop-an-email)).
- **One-click unsubscribe** (RFC 8058): the header leads to the settings page, which asks for a sign-in.
- **Setting the logo and colour in the admin area.** They are in `.env`.
- **Other languages.** The notifications' words are in `lang/en/mail.php` and ready to translate; the site ships English only. Laravel's own sentences in an email ("Verify your email address", "Regards,", the layout's "All rights reserved.") are looked up by their English text in `lang/<code>.json` ([i18n.md](i18n.md#emails)). A guest's order is written in the site's language, because an order does not keep the language the buyer browsed in.
- **A page that previews every email.**
