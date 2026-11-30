<?php

namespace App\Listeners;

use App\Support\Security\SignInMethods;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;

/**
 * Keeps mail from the addresses the site makes up for a member whose provider gave none (`steam_123@oauth.local`, see SignInMethods).
 * Nothing can arrive there, and a mail server that refuses such an address makes whatever was sending fail: the email asking a new
 * member to verify their address is sent while they sign up. Asked about every message before it leaves, whatever sends it.
 */
class SkipMadeUpAddresses
{
    /**
     * Takes the made-up addresses off the message, and answers false to stop it when that leaves nobody to send it to.
     */
    public function handle(MessageSending $event): ?bool
    {
        $headers = $event->message->getHeaders();
        $recipients = [
            'To' => $event->message->getTo(),
            'Cc' => $event->message->getCc(),
            'Bcc' => $event->message->getBcc(),
        ];
        $removed = false;
        $left = 0;

        foreach ($recipients as $name => $addresses) {
            $real = array_values(array_filter(
                $addresses,
                fn (Address $address): bool => ! SignInMethods::isPlaceholderEmail($address->getAddress()),
            ));
            $left += count($real);

            if (count($real) === count($addresses)) {
                continue;
            }

            $removed = true;
            $headers->remove($name);

            if ($real !== []) {
                $headers->addMailboxListHeader($name, $real);
            }
        }

        return $removed && $left === 0 ? false : null;
    }
}
