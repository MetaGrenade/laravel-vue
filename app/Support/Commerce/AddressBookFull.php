<?php

namespace App\Support\Commerce;

use RuntimeException;

/**
 * The customer already has as many saved addresses as `COMMERCE_ADDRESSES_MAX` allows.
 */
class AddressBookFull extends RuntimeException
{
    public function __construct(public readonly int $max)
    {
        parent::__construct(trans_choice('forms.addresses.full', $max, ['max' => $max]));
    }
}
