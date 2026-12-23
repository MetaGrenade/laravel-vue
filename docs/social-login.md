# Signing in with Google, Discord and Steam

How to switch on the three sign-in buttons, what happens when somebody presses one, how an account is linked to a provider afterwards, and the few things that are easy to trip over.

> **Status:** built, with tests that use a fake provider (`tests/Feature/Auth/SocialLoginTest.php`, `SocialLoginEmailVerificationTest.php`, `SteamSignInTest.php`, `SignInProviderFailureTest.php` and `OAuthProvidersTest.php`). **Not run** against a live Google, Discord or Steam application for this page; do that once with your own credentials before you rely on it.

The providers are Google, Discord and Steam. They are written for this site (`app/Support/OAuth`, registered in `App\Providers\OAuthServiceProvider`) rather than taken from a package, and each is one entry in `ProviderRegistry`.

## Setting up a provider

1. **Register the site with the provider and write down what it gives you.**
   - **Google:** an OAuth client in the Google Cloud console, with the People API enabled.
   - **Discord:** an application in the Developer Portal, with the `identify` and `email` scopes.
   - **Steam:** a Web API key from Steam.

2. **Register the return address, exactly (Google and Discord).** The provider sends the person back to `https://your.site/auth/oauth/<provider>/callback`, and it has to be written the same way in the provider's dashboard and in your `.env` (the scheme, the host, no trailing slash). `.env.example` builds it from `APP_URL`, so a site that changes its address must change the registered address too. Leave `GOOGLE_REDIRECT_URI` or `DISCORD_REDIRECT_URI` out and the site sends the same address itself, built from `APP_URL`; the one registered with the provider has to match it either way.

3. **Put the credentials in `.env`.**

   ```ini
   GOOGLE_CLIENT_ID=...
   GOOGLE_CLIENT_SECRET=...
   GOOGLE_REDIRECT_URI="${APP_URL}/auth/oauth/google/callback"
   DISCORD_CLIENT_ID=...
   DISCORD_CLIENT_SECRET=...
   DISCORD_REDIRECT_URI="${APP_URL}/auth/oauth/discord/callback"
   STEAM_API_KEY=...
   ```

   They are read through `config/services.php`. The [configuration reference](configuration.md#sign-in-with-google-discord-and-steam) lists each one. A provider is **set up** when its credentials are filled in: the client id **and** the client secret for Google and for Discord, the API key for Steam. A line that is there but empty counts as missing.

4. **Check which buttons the site offers, and switch off the providers you do not use.** A provider gets its button on the sign-in and registration pages, and in **Settings → Security**, when two things are true: it is **switched on** and it is **set up**. **Admin → System settings → OAuth Providers** has the switch for each (**all three are on by default**) and says, under a provider that is not set up, which settings it still needs. Until they are in `.env` there is no button, and the provider's `/auth/oauth/<provider>/redirect` and `/callback` addresses answer 404, as they do for a provider that is switched off. (Before, a provider that was on had a button whether or not it was set up, and pressing it ended at the provider's own error page.) Switch off the ones you will never use, so that a key added later does not start a button you did not mean to have. A change to a switch takes effect at once, with no deploy; a change to `.env` needs the usual `php artisan config:cache` on a site that caches its configuration.

Steam works differently from the other two: it does not use OAuth 2 but its OpenID sign-in. The sign-in sends Steam no key, only the address to send the person back to (on the host they are browsing) and the site's name for itself (`APP_URL`). OpenID has the two be the same site, so browse the site at `APP_URL`, and when it moves to another host name change `APP_URL` with it (and the domain recorded with the key in Steam's dashboard). (There was a `STEAM_REDIRECT_URI` setting. Nothing read it, and it is gone: a copy of it left in a `.env` does no harm.)

**What is checked in Steam's answer.** Steam sends the person back with its answer in the address, and says on request whether an answer is genuine. It says so for an answer it gave to any website, so the site looks first: the answer has to name this site's callback, with the state of this visit, as the address it was given for; come from `https://steamcommunity.com/openid/login`; say that somebody signed in; have those under its signature, with the Steam id; and name a Steam id. Only then is Steam asked, with every field as it came. Anything else ends at the sign-in page with a message, or for a member who was linking an account, back at **Settings → Security**.

## What happens when somebody presses a button

**Somebody who is not signed in** is sent to the provider, comes back, and then:

1. If this provider account is already linked to a member, that member is signed in.
2. Otherwise, **if the provider says the email address is verified** and a member has that address, that member is signed in and the provider account is linked to them. An address the provider has *not* verified is never used to find a member, because anyone can type somebody else's address into a provider that does not check it.
3. Otherwise a new member is made: a nickname taken from the provider's name (made unique), a long random password that nobody knows, and a copy of the provider's picture ([below](#pictures-from-a-provider)). Their email is the provider's address when no other member has it; if the provider gives none (Steam never does), or the address is taken, it is a made-up `…@oauth.local` address that cannot receive mail. The address counts as **verified** only when the provider vouches for it; otherwise they confirm it by email like anybody else.

Nobody can type such an address: registration, the profile form, **Pricing**, the staff’s user form and `php artisan metaforger:install` refuse it (`App\Rules\NotAMadeUpAddress`), because the site takes it to mean that the member was never shown a password. An account that has one already keeps it and can be saved with it. (`tests/Feature/Auth/MadeUpAddressRefusedTest.php`, `tests/Feature/Install/InstallCommandTest.php`.)

Then the usual rules apply: a banned member is refused with the reason ([Moderation](moderation.md)); a member with two-factor on is still asked for a code ([Two-factor authentication](two-factor.md)); what a guest did before signing in (a cart, an order) is carried over to the account ([The shop](commerce.md)).

**A member who is signed in** and presses the button on **Settings → Security** links that provider to their own account instead. A provider account that already belongs to somebody else is refused with a message. One member has at most one account for each provider. A member who has no picture is given a copy of the provider's.

## When a provider does not answer

On the way back, Google and Discord are asked twice (for a token, then whose it is) and Steam once (whether its answer is genuine). The site waits **5 seconds** for a connection and **10** for the whole answer. A provider that cannot be reached in that time ends the sign-in with a message naming it, such as *Google could not be reached. Please try again in a moment.*, on the sign-in page, or, for a member who was linking an account, back at **Settings → Security**. The failure is reported to the log: if it keeps happening, check that the server can make outbound HTTPS requests to the provider. A reply that cannot be read, or that gives no identifier for the person, is refused with a message as well.

**A provider that turns the site down** (a wrong client secret, a return address that is not the one registered, a token it does not accept) ends the sign-in with the same short message for everybody, such as *Unable to exchange authorization code for access token.*, so the reason is in the log (`storage/logs`), where the member cannot see it. It is a warning with the provider, the step, the status and the reason the provider gives: `Google answered 401 when the site asked it to exchange the code for an access token (check the client id, the secret and the return address).` with `reason: invalid_client: The OAuth client was not found.`, or `redirect_uri_mismatch` for a return address that is not registered. Nothing the site sent or the provider returned beyond the status and that reason is written, so no code, secret or token reaches the log.

Steam has one more call, for the name and picture, which needs the Web API key. It never stops a sign-in: when the key is refused or the call fails (the log says which: *Steam answered 403 when the site asked it to give the name and picture of a player (check STEAM_API_KEY)*), a new member gets a placeholder nickname (`player`, `player1`, …) and a linked account keeps the name and picture it had. **Nothing else in Steam sign-in uses the key.** So the sign-in itself can be tried on a development site with any value in `STEAM_API_KEY` (the site only needs it to be filled in to offer the button) and a Steam account.

## Linking and unlinking

- **A member** links and unlinks from **Settings → Security** (`/settings/security`). Only the providers that are switched on and set up are offered. Unlinking is refused when it would leave them no way to sign in (see [Unlinking](#unlinking-and-the-last-way-in) below).
- **Staff** with the `users.acp.update` permission can attach a provider identity (its id, and optionally name, nickname, email and picture) to a member from **Admin → Users → Edit**, and remove one. The id cannot already belong to another member. Both are written to the [audit log](audit-log.md). Removing the member's last way in is refused with the reason, until staff press **Disconnect anyway**.

### The "Signed up with" hint

Where the site asks for the password (**Settings → Security**, **Profile**, **API keys**, **Delete account** and the **Confirm password** page), a line tells a member who signed up with a provider and never chose a password how to set one. It names only the providers that can be used now, switched on **and** set up (`OAuthProviders::availableOptions()`, shared with every page as `settings.sign_in_providers`): "Signed up with Google or Steam and never chose one?". On a site that offers none, the line is not shown. In a translation, `auth.confirm_password.no_password` takes the list as `:providers`.

### Unlinking and the last way in

A member who signed up with a provider has a password nobody showed them (a long random one) and, for Steam and for a Discord account with no address, an email address that only looks like one. If they unlink the provider, nothing is left to sign in with. So the site checks first, and **unlinks only if the member would still have a way in**. It counts two things, because they are the two it can check:

1. **Another linked provider that is switched on** (Google, Discord or Steam; one that staff turned off under **Admin → System settings → OAuth Providers** does not count, and neither does a row for a provider the site no longer has).
2. **A real email address the member has verified.** Then **Forgot your password?** reaches them whether or not they ever chose a password. A made-up `…@oauth.local` address does not count, and neither does a real address nobody has confirmed.

If neither holds, the member sees "That is your only way to sign in" on **Settings → Security** and the provider stays linked. They connect another provider, or add a real address in **Settings → Profile** and confirm it, and then unlink.

The site cannot tell a password the member chose from the random one (it keeps no such fact, and a column for it would only be a guess for the accounts that already exist). So a member whose verified address is real can unlink their only provider even if they never set a password; they use **Forgot your password?** to get one. And a member who registered with a form and a password they know, but never verified the address, is refused until they verify it.

**Staff** can still do it. The same check runs, and when it fails the **Admin → Users → Edit** page shows the reason and a **Disconnect anyway** button, because staff have good reasons to cut off an account that is not the member's (a provider linked by mistake, or by somebody else). Pressing it sends `force`; nothing else does. It is written to the [audit log](audit-log.md) like any other disconnect.

## Pictures from a provider

A member's picture is always a file of the site's own ([members.md](members.md#pictures)). The provider's picture is **copied once, by the server**: when a member is made by signing in with the provider, and when a member who has no picture links one. A member who has a picture keeps it, and signing in again does not copy anything, so a picture the member removed does not come back.

The copy is only ever asked of the provider's own hosts, by exact name, over `https` on the standard port (`provider_hosts` in `config/avatars.php`):

| Provider | Hosts |
|----------|-------|
| Google | `lh3.googleusercontent.com` to `lh6.googleusercontent.com` |
| Discord | `cdn.discordapp.com` |
| Steam | `avatars.steamstatic.com`, `avatars.akamai.steamstatic.com`, `avatars.cloudflare.steamstatic.com`, `avatars.fastly.steamstatic.com`, `steamcdn-a.akamaihd.net` |

An address anywhere else is not asked for, whoever gave it: the server never fetches an address that a member, or a provider's profile field, could point at the site's own network. A redirect is not followed. The request gives up after 5 seconds (3 to connect), and a file larger than the upload limit (`AVATAR_MAX_KILOBYTES`) is stopped as soon as it says so or turns out to be. What comes back is checked and drawn again exactly like an upload. If anything goes wrong (another host, an error, a time-out, something that is not a picture) the member keeps their initials, the sign-in goes on, and the log has a line at `info` saying why (*A provider picture was not copied: …*). A provider that starts serving pictures from a new host needs a line in `config/avatars.php`; until then its members get initials.

A provider of your own ([extending.md](extending.md)) gets no picture until its hosts are added under its name.

## What is kept from a provider

The site asks a provider one thing: who is this? It uses the access token the provider hands back once, to fetch the profile, and then lets it go. **No token is stored**: not the access token, not the refresh token, and not how long they last. The provider's raw profile is not stored either.

What the `social_accounts` table keeps for a linked account is the provider (`google`, `discord` or `steam`), the person's id there, and the name, nickname, email address and the address of the picture it gave (the address is what the [privacy text](legal-pages.md) means by "the profile details that service shares with us"). A test fails if the table gets a column that is not on that list, so a token or a profile cannot be added by accident. The picture's address is kept as the provider gave it, for the member's data export and for staff on **Admin → Users → Edit**; no page shows a picture from it.

Nothing needs more. The Discord companion reads only the provider and the id to find a member's Discord account ([Discord companion](discord-companion.md)), and Steam never had a token. A feature that has to call a provider on the member's behalf later (adding them to a server, say) would need a token, and would need to store it encrypted (Laravel's `encrypted` cast, which makes what is stored unreadable if `APP_KEY` ever changes) and ask for it on purpose; that is a decision for that feature.

**A site that ran an earlier version** had the tokens and the raw profile in four columns (`access_token`, `refresh_token`, `token_expires_at`, `data`). The migration `stop_keeping_provider_tokens` empties them and drops them, as `php artisan migrate` runs it. Two things it cannot do:

- **A backup made before it still holds the tokens.** An access token stops working by itself soon (as the providers document it, Google's last an hour and Discord's a week), but a refresh token lasts until the person removes the application from their account at the provider. Keep such a backup as private as you did, or delete it when you no longer need it.
- **Rolling it back brings the columns back empty.** What was in them is gone, and no sign-in fills them again.

## Things to know

- **Unlinking the last way in is refused**, for members ([Unlinking and the last way in](#unlinking-and-the-last-way-in)). One thing follows for the people who run the site: **if you switch a provider off, members who only have that provider lose their way in**, and the guard does not see it coming (it only looks when somebody unlinks). Members with a real, verified address can still reset their password; the others cannot sign in until the provider is switched back on.
- **Signing in with a provider and two-factor.** A member who never chose a password sets one first (**Forgot your password?**, which needs a real, verified address) before turning two-factor on or off, replacing their recovery codes or asking to see them again, because all of these ask for it ([Two-factor authentication](two-factor.md#turning-it-off)). A member whose address the site made up is the exception: they are asked nothing to turn it on ([Turning it on](two-factor.md#turning-it-on)), and give a code from their app, or a recovery code, for the rest. Staff can switch two-factor off for a member who is locked out, whatever their address ([When a member is locked out](two-factor.md#when-a-member-is-locked-out)).
- **Deleting the account** asks for the password too, except of a member whose address the site made up, who gives a two-factor code or types `DELETE` instead ([Members who have no password](account-deletion.md#members-who-have-no-password)).
- **A made-up email is not a feature.** An address ending in `@oauth.local` should be treated as "no email". Nothing is sent to it: the address is taken off every email before it reaches the mail server ([Email design](email.md#addresses-nothing-is-sent-to)). That covers the email asking the member to verify it (**Resend verification email** says a link was sent, and none can be), a password reset, and the emails about an order they place while signed in, which carries their account's address. They can set a real one in **Settings → Profile**, which does not ask them for a password ([Changing the email address](two-factor.md#changing-the-email-address)).
- **The Discord button is not the Discord bot.** Signing in with Discord only proves who the person is. Roles on a Discord server, and messages from the site to it, are the separate [Discord companion](discord-companion.md).

## Testing

`OAuthProviderCredentialsTest` fails for a button that is offered without its credentials (each one missing in turn, and a blank value), for the addresses of such a provider answering anything but 404, for the redirect address that is not the one the provider is sent back to (it must be the same in the redirect and in the token request, with or without a `redirect` setting), and for the System settings page not saying what is missing; `phpunit.xml` gives every provider credentials so that the other tests, which sign in through a provider, still can. `SocialLoginTest` signs in, registers and links through a fake provider, including the conflict and the disabled provider. It also signs in through the real Google and Discord provider classes with the provider's answers faked, and fails if a token, or a profile field the site does not use, is written to `social_accounts`; it fails for a new column on that table, for a token property on `OAuthUser`, and for a migration that leaves anything behind or cannot be run twice. `SocialLoginEmailVerificationTest` holds the rule about verified addresses (an unverified address does not find an account and does not mark a new one verified). `SteamSignInTest` signs in and links through the real Steam provider class with Steam faked, and fails for an answer given to another website or another visit, one whose signature leaves a field out, an identifier that is not a Steam id, a field sent to Steam under another name, and an identifier other than the one Steam was asked about; it also holds what a failed lookup of the name and picture does. `SignInProviderFailureTest` (with Steam's own cases in `SteamSignInTest`) holds the 5 and 10 second limits, the message for a provider that cannot be reached, and the refusal of a reply that names nobody. `OAuthProvidersTest` holds the switches in the admin area and the 404s. `ProviderAvatarCopyTest` (with `Http::fake`) copies a new member's picture from Google's host into a square WebP of the site's own, sends exactly one request, never asks for an address on another host (one that only ends like the provider's, an address inside the network, the cloud metadata address, plain `http`, another port, a name and password in the address), leaves initials for an error, a redirect, something that is not a picture, nothing, a file over the limit and a time-out, sets the time limits and turns redirects off, gives a linking member with no picture the provider's and leaves one they uploaded, and does not bring back a picture the member removed. `MadeUpAddressMailTest` holds that nothing is sent to a made-up address, and that a mail server which would refuse it does not stop a sign-up. `UnlinkLastSignInMethodTest` holds the rule for members (a made-up address, an unconfirmed address, another provider that is off or no longer exists are refused; a confirmed real address and another provider that is on are allowed; the refusal lifts once the address is confirmed), and `UserSocialAccountTest` holds the staff version (refused with the reason, `force` removes it, the permission is still needed, another member's account is a 404).
