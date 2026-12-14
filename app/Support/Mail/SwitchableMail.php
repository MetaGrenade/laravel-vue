<?php

namespace App\Support\Mail;

use Illuminate\Notifications\Messages\MailMessage;
use Symfony\Component\Mime\Email;

/**
 * An email that the member can switch off in their notification settings says so, and says where (docs/email.md, "How to stop an email").
 *
 * Two places, because they are read by different people. The mailbox shows its own "Unsubscribe" for a `List-Unsubscribe` header, and a
 * member who has to look for the way out of an email they once asked for presses "Report spam" instead, which costs the site's name with
 * the provider. And the email itself carries a sentence with the link, in both of its copies.
 *
 * The address is the settings page, which asks for a sign-in first: a mailbox that follows the header by itself (RFC 8058's one-click
 * form, a `POST` with no sign-in) is not asked for, since switching mail off by a request that anybody holding the email can make is not
 * what the settings page is for.
 *
 * Only for what the settings can switch off. The security notices, a warning, a ban and what was bought or billed are sent whatever the
 * settings say (EmailsSayHowToStopTest lists every email and which it is), and do not say otherwise.
 */
final class SwitchableMail
{
    /**
     * The email with the sentence at its end and the header; the digest has a button to the settings page of its own, so it is given the
     * header only.
     */
    public static function mark(MailMessage $message, bool $withSentence = true): MailMessage
    {
        $url = route('settings.notifications.edit');

        if ($withSentence) {
            $message->line(__('mail.switch_off', ['url' => $url]));
        }

        return $message->withSymfonyMessage(static function (Email $email) use ($url): void {
            $email->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$url.'>');
        });
    }
}
