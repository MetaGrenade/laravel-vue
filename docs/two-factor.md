# Two-factor authentication

A member can require a code from an authenticator app at sign-in, and can keep recovery codes for when that app is gone.

> **Status:** built: authenticator codes, recovery codes, a prompt to replace a set that is no longer complete, and a limit on guesses. **Not built:** see [below](#not-built).

## Using it

**Settings → Security.** Turning it on asks for the password ([below](#turning-it-on)) and then shows a secret. Confirming with a 6-digit code from an authenticator app turns it on and makes eight recovery codes. Each recovery code works once, and so does each 6-digit code ([A code works once](#a-code-works-once)). Generating a new set replaces the old one, so the codes written down before that no longer work. The eight codes are shown on the page **once**, when they are made; to see them again the member asks, and is asked for the password ([Seeing the recovery codes](#seeing-the-recovery-codes)).

The codes follow the published test times for this kind of authenticator (RFC 6238, SHA-1). A code from the 30 seconds just before or just after is accepted. Anything else is refused, including a code that is not six digits.

Signing in with a recovery code uses one of the set. Until the member generates a new set of eight, a bar at the top of the site asks them to. The same bar shows when the stored set cannot be read. It is not shown to someone who has not turned this on, and it is not shown while a member of staff is viewing the site as that member.

Guessing is limited on the challenge itself: five tries a minute for that sign-in, and ten a minute from the same place. A recovery code is the same challenge, so it shares the limit. On top of that, an account takes twenty wrong codes an hour ([Guessing](#guessing)).

## A code works once

- **The 6-digit code.** An app shows each one for 30 seconds, and the site accepts it for up to 90. Once it has signed somebody in, or finished a setup, it is not accepted again (RFC 6238, section 5.2): the page says it has been used, and to wait for the next one. So a code that was read over a shoulder, or typed into somebody else's page along with the password, is no good after the member's own sign-in. It does not help against somebody who uses it **first**. The same goes for a member who finishes a setup and signs straight back in with the code still on the screen: they wait for the app to change.
- **How it is remembered.** In the cache, for 90 seconds, under a name made from the member, the stored secret and the half-minute the code belongs to. So it needs a cache that keeps what it is given and that every web server shares: the default (`database`), Redis, Memcached, or `file` on a single server. With `CACHE_STORE=array` nothing lasts from one request to the next and a code can be used again. Clearing the cache forgets it too, which matters for 90 seconds at most.
- **A recovery code** is taken out of the set only if the set is still what was just read. Two requests that bring one code at the same moment cannot both get in, and two that bring different codes cannot put either back.

## Guessing

Somebody who has the password reaches the code prompt, and a 6-digit code can be guessed: three in a million are right at any moment. Five tries a minute would still be 7,200 a day, so **an account takes twenty wrong codes an hour**, authenticator and recovery codes together, whatever browser or address they come from. After the twentieth every code is refused, a right one included, until an hour has passed since the first of them. The page says how many minutes are left.

- **Not counted:** a sign-in that works, an empty form, and a right code that was already used. Signing in does not start the count again, or each sign-in by the member would hand a guesser another twenty.
- **What it costs.** Somebody with the password can use up the twenty and so keep the member out, an hour at a time, for as long as they keep at it. The thing to do is change the password (**Forgot your password?** on the sign-in page), since that is what they have: it also ends a sign-in of theirs that is waiting for its code ([Browser sessions](#browser-sessions)). Do not switch two-factor off while they have the password: it is what is keeping them out.
- **The count is in the cache,** like the used codes above: with `CACHE_STORE=array` there is no limit, and clearing the cache starts the count again.
- **Nobody is told.** Neither the member nor staff hear that codes are being guessed.

## Turning it on

Turning it on looks harmless, since it takes nothing away. From a browser that was left signed in, or whose session was taken, it is not: it puts **somebody else's authenticator on the account**. The owner then meets a code prompt they cannot answer at every sign-in, whoever set it up holds the recovery codes that the confirmation shows, and the only way back is for somebody who runs the site to switch it off for them ([When a member is locked out](#when-a-member-is-locked-out)). So a setup **asks for the password**, on the same page and for the same time as [turning it off](#turning-it-off):

- **Starting it** (the **Enable multi-factor authentication** button) goes to `/confirm-password` first and comes back to the Security page, and the member presses the button again. Nothing is made until then: no secret exists, and the page has none to show.
- **What the page shows** is a **QR code** to scan with the authenticator app, the secret to type in instead (its "enter a setup key" option), and the `otpauth://` setup link, which some apps take. The QR code is drawn **on the server** (`TwoFactorAuthenticator::makeQrCodeSvg()`, with [bacon/bacon-qr-code](https://github.com/Bacon/BaconQrCode)) and sent in the page as a `data:` SVG, because the link it holds carries the secret: no QR website, CDN or outside script ever sees it. The page also says not to paste the link into a website. (Before, the page had no QR code and told members to use "any QR code generator", which handed the secret to whichever site they picked.) `TwoFactorQrCodeTest` and a browser test check that the code is there and that no address outside the site carries the secret.
- **Confirming it** (the 6-digit code) asks too, when the password was last given longer ago than the time above. The secret of a setup that was started is on the Security page until it is confirmed, so a session that did not start it could otherwise finish it with a code of its own. A setup left for hours is finished by giving the password and sending the code again.
- **Cancelling a setup that was never confirmed** asks for nothing, so a member who finds a setup they did not start can get rid of it at once.

**Who is not asked:** a member whose address the site made up (`…@oauth.local`: Steam, and a Discord account with no address). They have no password they were shown to give, and for them this is the only way to use two-factor at all (the same rule as [changing the email address](#changing-the-email-address)). So a stolen session of such an account can still do what is described above ([Not built](#not-built)). A member who signed up with Google, Discord or Steam and has a **real, verified address** is asked like everyone else: the site cannot tell whether they ever chose a password, and **Forgot your password?** on the sign-in page (sign out first) sets one.

## Turning it off

**Settings → Security** has a button that turns two-factor off: it clears the secret and the recovery codes at once, and the account goes back to a password alone. A browser that was left signed in must not be enough to do that, so the button **asks for the password first**, on the same page the site uses before any sensitive step (`/confirm-password`). Making a new set of recovery codes asks the same way, because the new set replaces the one written down, and so does asking to see the codes that are stored.

After a correct password the site does not ask again from that browser for `AUTH_PASSWORD_TIMEOUT` seconds (three hours unless changed, see [Configuration](configuration.md)). The member lands back on the Security page and presses the button again. A wrong password changes nothing, and guesses at it are limited to five a minute for each member.

What does **not** ask, and why:

- **Cancelling a setup that was never confirmed.** A secret has been shown but no code entered, so the account never asked for a code at sign-in and nothing is taken away. "Cancel" stays one click.
- **Setting it up again while it is on.** Not a password prompt but a refusal, with a notice: a new secret clears the confirmation that sign-in goes by, which would have switched two-factor off without asking. Turn it off first (with the password), then set it up again.
- **Ending one other browser's session from the list.** It only signs that browser out, so whoever does it gains no way into the account, and a member who has lost a phone should be able to do it at once. A password prompt would make it slower exactly when speed matters. (**Sign out other browsers** is different: it does ask, because it also stores the password again, and a browser left open should not be able to sign the owner out of everything.)

**A member whose address the site made up** (`…@oauth.local`: Steam, and a Discord account with no address) has no password to give, and no reset email can reach that address. With two-factor on, the prompt asks them for a code from their authenticator app, or a recovery code, instead. It is checked as at sign-in: a code works once, and wrong ones count towards [the same twenty an hour](#guessing). One who has lost both asks staff ([When a member is locked out](#when-a-member-is-locked-out)). Turning it on is the one step they are asked nothing for ([above](#turning-it-on)).

**Anyone else who never chose a password** (they signed up with Google, Discord or Steam, and their password is a random one nobody was shown) cannot pass the prompt with it. The page says what to do: sign out, use **Forgot your password?** on the sign-in page, then come back. That works when the account has a **verified, real email address**. The line names only the providers the site offers now, and is not shown on a site that offers none ([Social login](social-login.md#the-signed-up-with-hint)).

## Seeing the recovery codes

The recovery codes are a way into the account that **outlasts a session**: with one of them and the password, a sign-in needs no authenticator. So the Security page does **not carry them on every load**. It used to: each visit sent all of them, decrypted, to the browser (a part of the page that a person never saw until they hovered, but sat in the page source and the network tab), so a browser that was left signed in, or anyone reading over a shoulder at the developer tools, had every code. The page now says **how many are left**, and carries the codes themselves in two cases only, and only for that one load:

- **Right after a set was made**: when two-factor is confirmed (the first set) and when a new set is generated. The page says they are shown only now and to store them.
- **After the member asks to see them.** **Show recovery codes** asks for the password first, on the same page and for the same time as [above](#turning-it-off), then comes back to the Security page with the codes. **Hide recovery codes**, or loading the page again, puts them away.

How: the server sets a session flash (`TwoFactorAuthenticator::SHOW_RECOVERY_CODES`) that lives for the next request and no longer, and the page reads it. A request cannot ask for the codes by itself: no query string, form field or partial reload carries them. A page opened in between uses the flash up, so the codes do not wait for somebody who opens the page later. A decrypted set is only ever read when the flash is there; the number left is counted from the stored set without handing it over. While staff view the site as the member ([impersonation](impersonation.md)), the Security page and the request that asks for the codes are both turned away, as the page already was.

What it does **not** do:

- **The codes that were just shown stay in that tab's page history, encrypted.** The browser keeps the page it showed so that Back works, and a page that carries the codes (or the secret of a setup that waits for its code) says its copy is to be encrypted. The key lives in that tab only, and signing out, deleting the account or being banned has the browser throw it away, so Back after signing out cannot bring the codes back: the entry cannot be read and the page is asked for again, as a visitor. What stays: while the member is signed in, Back in that tab shows the page again, with the codes; a session that runs out by itself is not a sign-out the tab sees, so the key stays until the tab is closed; and the browser can only encrypt on HTTPS (or on `localhost`), so on plain HTTP the copy is kept in the clear and the browser console says so. `INERTIA_ENCRYPT_HISTORY=true` does the same for every page, not only these ([Configuration](configuration.md)); it is off by default.
- **It does not stop a member who is at their own signed-in browser** with the password in hand. That is who it is for.
- **A member whose address the site made up** gives a code instead of a password ([above](#turning-it-off)). A recovery code used for that is used up, like one used to sign in.

## When a member is locked out

A member who has two-factor on and has lost both the authenticator app and the recovery codes cannot sign in, and cannot fix it from the site: every way of turning it off is behind signing in. Somebody who runs the site has to do it for them. There are two ways. They do the same thing and leave the same trail.

**From the admin area:** **Admin → Users → Edit → Two-factor authentication → Turn two-factor off.** It needs the `users.acp.reset-two-factor` permission. Administrators have it; editors and moderators do not, and it is not in the moderators' list ([Moderation](moderation.md#permissions)). A support team that should do it gets the permission on its role under **Admin → Roles and permissions**. You are asked **why** (5 to 500 characters; a ticket number will do), and the reason is kept in the audit log.

- **Never your own account.** A member of staff turns their own off in **Settings → Security**, which asks for the password. Here it would be a way round that for whoever holds an administrator's session.
- **A [staff account](acp-permissions.md#what-only-an-administrator-can-do) only by an administrator.** The same rule as moderation.
- **Nothing set up is refused,** with the reason. A setup that was started and never confirmed counts as something to clear.

**From the console:** `php artisan metaforger:two-factor:reset <id or email> --reason="Ticket 4411" [--force]`. It is for the case the admin area cannot cover: the **only administrator** is the person who lost their phone, and nobody is left to ask. Having a shell on the server is the authority, so it works on any account, an administrator's and your own included, and warns when the account is staff. It asks for the reason when `--reason` is not given (and refuses to run without one when nobody can be asked, such as from a script), and asks for confirmation unless `--force` is given.

**What it does:** the secret, the confirmation and the recovery codes are cleared in one step. The member signs in with their password alone, and sets two-factor up again from **Settings → Security** when they like (which asks for the password, [above](#turning-it-on)). Nothing else about the account changes: their sessions are not ended.

**What is recorded:** an entry in the [audit log](audit-log.md), `users.two-factor.reset`, with who did it, to whom, the reason, and whether the setup had been confirmed or only started. The change is in it with the secrets hidden. The console writes the same entry with no signed-in person (`from: console`). A refused attempt is recorded too, as one that failed, with the reason that was given.

**The member is told.** They are emailed *Two-factor authentication was turned off on your account*, in their own language and whatever their notification settings say, as an account security notice is. It does not say who did it or why (the reason can be about somebody else, and is for staff). It is not sent to an address the site made up (`…@oauth.local`), which receives nothing: the page and the command say so. A mail that cannot be queued is reported and does not undo the reset, since the member cannot get in without it.

**Be sure it is the member.** The reset does not check who is asking, and it takes a protection away on somebody's word, so treat it as you would changing the email address on an account: ask for something only the member could give, such as the answer to a question about their account, or a request from the verified address on it. The password is still needed to sign in afterwards, which is what limits the harm, and the email tells the real owner if somebody else asked.

## Browser sessions

Three things end a browser that is signed in to the account, and none of them depends on where sessions are kept.

- **Changing the password** (**Settings → Password**, or the link in a password reset email). Every other browser is signed out at its next request, and so is a "remember me" cookie from before the change. The browser that changed it stays in and is given a new cookie. This is Laravel's `AuthenticateSession`: each session keeps a fingerprint of the password it was started with and is ended when the account's password no longer matches it. A refused change (a wrong current password) signs nobody out.
- **Sign out other browsers** on **Settings → Security** asks for the password and does the same without changing it: the password is stored again with a new salt, which is what makes the old fingerprints stop matching. A wrong password changes nothing. Guessing is limited to five tries a minute for each member, shared with the password page. A member whose password nobody has seen is not asked for it ([Limits](#limits)).
- **Ending one session** from the list below, which needs a driver that can name its sessions.

Nobody is signed out by the upgrade that added this. A session that has not stored a fingerprint yet stores one at its next request.

**A sign-in that is waiting for its code** has given the password (or come back from Google, Discord or Steam) and is not signed in yet. Changing or resetting the password and **Sign out other browsers** end it too: it keeps a fingerprint of its own, and the code page or the next code sends the browser back to the sign-in page, which says that the sign-in is no longer valid. The code is not looked at, so a recovery code is not used up. (Before, whoever had given the old password could still give a code for as long as that session lasted.) One that has no fingerprint, which is one that was waiting while the site was upgraded, is sent back the same way.

### "Remember me"

Signing in on one browser leaves the others remembered, with or without two-factor, and nothing is remembered until the code has been given. (Before, a member with two-factor on was forgotten by their other browsers at every sign-in, and anybody who had the password alone could do that to them.)

- **Signing out** in one browser does end it for all of them: Laravel replaces the account's token, so each other browser has to sign in again once its open session runs out.
- **Turning two-factor on ends it on every other browser,** so that none which was remembered before gets in without a code: the account is given a new token when the first code is confirmed. The browser that did it stays remembered if it was. **Sessions that are open stay open** until they run out; **Sign out other browsers** ends those too.

### The list

On `SESSION_DRIVER=database`, the default, the page also lists the browsers that are signed in: the address and kind of browser, when each last did anything, and the one in use now (**This browser**). Ending one deletes its row from the `sessions` table, so that browser has to sign in again.

**The page never holds a session id.** The id is what a browser's session cookie carries, so whoever has it is that browser; in the page, any script on it could read it. Each row is named by a key made from its id with the app key (`BrowserSessions::key()`, an HMAC-SHA256), and **Revoke** sends that key. The site finds the member's own session with that key and deletes it; a key that matches none of theirs (it ended already, or it is not theirs) ends nothing and the page says the session has already ended. Changing `APP_KEY` changes every key, so a page left open from before then ends nothing. The one in use cannot be ended from here (sign out instead). **Sign out other browsers** clears the other rows from the list at once.

With any other driver (Redis, files, cookie, array) the site cannot name its sessions, so the page shows **no list**, says so, and offers only the button ([Running on Redis](redis.md)). Before this, the panel on such a site showed whatever rows were left in the `sessions` table from before the switch, and ending one of them ended nothing that was open.

### Limits

- **A member whose address the site made up** (`…@oauth.local`) and who has a linked provider that can be used now (switched on and set up) is taken to have a password nobody has seen. **Sign out other browsers** does not ask for it: another unseen password is stored, which ends the other sessions the same way. With two-factor on it asks for a code from the authenticator app, or a recovery code, checked and counted as at sign-in. Without two-factor it asks for nothing, as ending one session does: a session that was stolen could already end every other one, by giving the account a real address and resetting the password ([Changing the email address](#changing-the-email-address)). With no linked provider that can be used, the password is asked for and never replaced: an account from before [typed addresses were refused](social-login.md#what-happens-when-somebody-presses-a-button) may have such an address with a password of its own, which is then its only way in. A Steam member cannot use the button while Steam is switched off or not set up. Where a provider can be used, the password of such an account is replaced like any other, and the member signs in with the provider from then on.
- **Anyone else who never chose a password** (they signed up with Google, Discord or Steam) cannot use the button or **Settings → Password** until they have one. **Forgot your password?** on the sign-in page sets one and signs every browser out; that needs a verified, real email address.
- **API keys keep working** when the password changes. They are revoked on **Settings → API keys**, one by one.
- **Staff viewing the site as a customer** ([impersonation](impersonation.md)) are checked against their own password, not the customer's: the check runs before the customer is swapped in.
- **A password stored again for another reason** (for instance after the hashing cost was raised, when Laravel rewrites the hash at that member's next sign-in) also ends the other browsers of that member, once.

## Changing the email address

The address is where **Forgot your password?** sends its link. Whoever can change it from a browser that was left open, or whose cookie was taken, can ask for a reset at the new address and own the account, while the person it belonged to is left with an address that reaches nothing. So **Settings → Profile** asks for the current password when the address typed is another one (spaces and case do not make it another). A field appears under the address as soon as it differs; a save that leaves the address as it is asks for nothing.

- **A wrong password changes nothing.** Guesses are limited to five a minute for each member, **counted together** with the other places that check the current password: this form, **Settings → Password**, **Sign out other browsers**, deleting the account and making or rotating an API key ([Asking for the password](api-keys.md#asking-for-the-password)). A save of the profile that leaves the address alone is not a guess and is not counted, and neither is deleting an account whose address the site made up, which asks for [a code or a word, not a password](account-deletion.md#members-who-have-no-password).
- **The old address is told.** After the change an email goes to the address the account **had**, in the member's language: it says when the address was changed, from which network address, and names the new one only in part (`s***@example.org`). It also says that from then on the emails of the site, a password reset included, go to the new address. It is sent whatever the notification settings, as the API key notice is, and a mail that cannot be queued is reported and does not undo the change.
- **There is no undo link in it.** The password was given, so whoever did it has the account. The email says what to do: sign in if you still can, change the password, set the address back, and contact the people who run the site.
- **The new address is unverified** until its link is used, as before, and the verification email goes to it.
- **A member whose address the site made up** (`…@oauth.local`, see [Social login](social-login.md)) is **not asked** and nothing is sent: they have no password they were shown, and this form is how they get an address that can receive mail at all.
- **A member who signed up with a provider, has a real address and never chose a password** cannot pass the prompt. The page says so under the field: sign out, use **Forgot your password?** to set one, come back.

## Not built

- **A safe way to set two-factor up without a password.** A member whose address the site made up is not asked for the password when they set it up (they have none to give), so a stolen session of that account can still put its own authenticator on it. The way back is a staff reset ([When a member is locked out](#when-a-member-is-locked-out)), which cannot email them. Asking the provider again would be the fix.
- **A way for the member to get back in on their own.** A member who has lost the app and the recovery codes needs somebody who runs the site to reset it ([When a member is locked out](#when-a-member-is-locked-out)). Nothing lets them prove who they are by email alone.
- **A second person's approval.** A reset is one staff member's decision, with a reason, in the audit log, and emailed to the member. It does not wait for another administrator.
- **Ending the member's other sessions with a reset.** It leaves them be.
- **Asking again before every change.** The password is asked before two-factor is turned on or off, before a new set of recovery codes, before the stored codes are shown again, before the email address is changed ([above](#changing-the-email-address)) and before an API key is made or rotated ([API keys](api-keys.md#asking-for-the-password)), and before the account is deleted ([Deleting an account](account-deletion.md)). A member whose address the site made up has no password to give: they give a two-factor code where the page asks for one, and otherwise are not asked (deleting the account asks them to type `DELETE`).
- **A way back for the owner after an address was changed by somebody else.** The notice goes to the old address, and that is all: it has no link that puts the address back or ends the sessions, because whoever changed it knew the password.
- **Passkeys.** They are deferred.
- **A new set made on its own.** The member generates it, and is shown the new codes. Nothing replaces them in the background.
- **A reminder before a code has been used.** A full set of eight is quiet.

## Testing

`tests/Feature/Auth/TwoFactorAuthenticatorTest.php`: the published times produce the published codes, a code is accepted one step either side and refused beyond that, and a short or unreadable set asks for a new one.

`tests/Feature/Auth/ConfirmWithACodeTest.php`: the confirm page asks a member with a made-up address for a code and everybody else for the password; a code from the app, or a recovery code, lets two-factor be turned off and new codes be made; nothing, a password, a wrong or used code, and a code after twenty wrong ones confirm nothing.

`tests/Feature/Auth/TwoFactorCodeUsedOnceTest.php`: a 6-digit code that signed one browser in does not sign another in, for as long as it would be accepted, while the next one does; a wrong code is called wrong and uses nothing up; one member's used code takes nothing from another, nor from a new secret; the code that finishes a setup does not then sign in or finish it again; a recovery code works once, also when another request uses it while this one is being answered, and two requests with different codes leave neither behind.

`tests/Feature/Auth/TwoFactorWrongCodeCapTest.php`: nineteen wrong codes leave room for the right one and twenty do not; the hour runs from the first of them and the page says how long is left; wrong recovery codes count too, and a right one is not used up while the account waits; the count is the account's, whatever session or address, and stops no other account; an empty form, a used code and a sign-in are not counted, and a sign-in does not start the count again.

`tests/Feature/Auth/TwoFactorPendingSignInTest.php`: a sign-in waiting for its code, started by a password or by a provider, ends when the password is changed, reset or stored again by **Sign out other browsers**, both on the code page and when a code is sent, without using the code up; signing in with the new password works; another change to the account does not end it, nor does the sign-in's own rehash of the password; one with no fingerprint is sent back; and the session holds no copy of the password hash. The browser suite checks that the sign-in page shows why.

`tests/Feature/Auth/TwoFactorRememberedSignInTest.php`: neither a password nor a provider, with or without a code after it, makes another browser forget the member; two browsers can both be remembered; nothing that comes before the code gets past it; and signing out still ends every remembered sign-in. Turning two-factor on ends the ones elsewhere and leaves open sessions alone; the browser that does it stays remembered if it was, and one that was not (or whose cookie no longer worked, or is garbled) is not made so; a setup that is not confirmed ends nothing.

`tests/Feature/Auth/RecoveryCodePromptTest.php`: a short set shows the prompt on the dashboard and on the security page (which says how many are left and carries none), signing in with a recovery code shows it, generating a new set clears it, a full set and an account without this turned on do not, and viewing as the member hides it.

`tests/Feature/Settings/RecoveryCodesShownOnceTest.php`: an ordinary load of the Security page, and no other page, carries none of the codes, in the data or in the page source, and says how many are left; no query string, form field or partial reload can ask for them; codes that cannot be read count as none and do not break the page; confirming two-factor and generating a new set show the codes for one load and not for the next, and a refused set or a wrong code shows nothing; asking to see them goes through the confirm page, a wrong password and a confirmation older than the timeout show nothing, a recent confirmation goes straight back with the codes, and a page opened in between uses the flash up; seeing them changes nothing in the stored set; a member with no confirmed setup is shown nothing; a guest is sent to sign in.

`tests/Feature/Auth/RateLimitingTest.php`: a sixth guess of an authenticator code, and of a recovery code, is refused.

`tests/Feature/Settings/SecurityPasswordConfirmationTest.php`: turning two-factor off and making new recovery codes ask for the password and change nothing until it is given; a confirmation older than the timeout is asked for again; a wrong password unlocks nothing; the visit from the page is sent to the confirm page with a 303; cancelling an unconfirmed setup and ending another session ask for nothing; setting it up again on a confirmed secret is refused.

`tests/Feature/Settings/TwoFactorSetupPasswordTest.php`: starting a setup asks for the password and makes nothing until it is given (the Security page has no secret to show); a recent confirmation starts it, one older than the timeout is asked for again, the confirm page is the way through and a wrong password starts nothing; a setup that was started cannot be finished with a real code without the password (no recovery codes are made for whoever asked), is finished by the same code with it, and is asked for again when the confirmation has run out; cancelling an unconfirmed setup still asks for nothing; a member whose address the site made up is not asked, and one who signed up with a provider but has a real address is; the page says whether it will ask; a guest is sent to sign in.

`tests/Feature/Admin/UserTwoFactorResetTest.php`: staff with the permission switch it off, the member is emailed and then signs in with the password alone, and an unconfirmed setup is cleared too; staff without the permission, a customer and a guest cannot, the route is guarded by its own permission, and moderators and editors are not given it by default; nobody can do it to their own account, a member of staff only by an administrator, and an account with nothing set up is refused; a reason is required; the audit log says who did it to whom and why, keeps none of the secrets, and has a refusal as one that failed; the email reaches the member and names neither who did it nor why (read from the mail the site really sent), a made-up address is not emailed and the page says so, and a notice that cannot be sent does not undo the reset; the edit page says what the account has and whether the staff member may, and carries none of the secrets.

`tests/Feature/Admin/ResetTwoFactorCommandTest.php`: the command switches it off by id or by email address in either case, tells the member and writes the audit log with no signed-in person; an unknown account and an account with nothing set up are refused and change nothing; a reason is required when nobody can be asked and has to be at least five characters; asked by hand it asks for the reason and for confirmation, and declining changes nothing; an administrator can be reset and is warned about; a made-up address is not emailed.

`tests/Feature/Settings/SignOutOtherBrowsersWithoutAPasswordTest.php`: a member with a made-up address and a provider is signed out of the other browsers and stays in this one, with a code when two-factor is on and nothing otherwise; nothing, a password or a wrong code ends no session then; a member with a password is still asked for it; a password is never replaced where no linked provider can be used (switched off, not set up or gone from the site), and one that can is enough; the button stays limited to five a minute.

`tests/Feature/Settings/SignOutOtherBrowsersTest.php`: a session started with the old password is signed out (a page visit goes to the sign-in page, not to an error); a session with no fingerprint yet is kept and stores one; changing the password, or resetting it by email, signs the other browsers out and keeps the one that changed it, which gets a "remember me" cookie that works while the old cookie signs nobody in; a refused password signs nobody out; the button asks for the password, works with a driver that cannot name sessions, and on the database driver clears the other rows and keeps its own; the list shows only the account's own sessions and ends only the account's own; both password routes stop at five wrong tries a minute; and the check runs after the session starts and before a view as a customer. `ImpersonationTest.php` adds that two views as a customer on a site that checks the password leave the staff member signed in.

`tests/Feature/Settings/EmailChangeTest.php`: a new address is not taken without the password or with a wrong one, and the right one changes it, marks it unverified and sends the verification email, without storing the password typed as the password; a save that leaves the address alone asks for nothing (spaces and case do not count); a member whose address was made up is not asked and nothing is sent; the page says whether it asks; the old address is told (read from the mail the site really sent, to that address and no other, with the new one only in part), and a notice that cannot be sent does not undo the change; five wrong guesses stop the sixth, the count is shared with the password page and with deleting the account, and saves that do not change the address are not counted. `ProfileUpdateTest.php` has the two tests that change the address send the password.

The browser suite ([e2e-tests.md](e2e-tests.md)) does it with two real browsers.
