<?php

namespace App\Payments\Exceptions;

/**
 * There is less left to pay than the provider will take as one payment. The smallest it takes depends on the currency and on
 * what the account is paid out in, so it is the provider that says. Asking again cannot work: the shopper has to change what
 * they are paying.
 */
class AmountTooSmall extends PaymentException {}
