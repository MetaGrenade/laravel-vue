<?php

use App\Payments\Providers\StripeProvider;
use App\Payments\Providers\TebexProvider;
use App\Support\Config\EnvNumber;

return [

    /*
    |--------------------------------------------------------------------------
    | Store currency
    |--------------------------------------------------------------------------
    |
    | The ISO 4217 code the shop sells in. Only prices in this currency can be
    | added to a cart, so one order never mixes currencies. Three-decimal
    | currencies (KWD, BHD, ...) are not supported because prices are stored
    | with two decimal places.
    |
    */

    'currency' => strtoupper((string) env('COMMERCE_CURRENCY', env('CASHIER_CURRENCY', 'usd'))),

    /*
    |--------------------------------------------------------------------------
    | Payment provider
    |--------------------------------------------------------------------------
    |
    | The store-level provider that takes payment for every order. The ACP can
    | override this value (System settings). Each order records the provider it
    | was paid through, so changing it never affects orders already placed.
    |
    */

    'provider' => env('COMMERCE_PROVIDER', 'stripe'),

    // Both can be chosen (System settings, or COMMERCE_PROVIDER); each says whether it is configured. Tebex needs its
    // token and its webhook secret: without the webhook an order it was paid through would never be marked paid.
    'providers' => [
        'stripe' => StripeProvider::class,
        'tebex' => TebexProvider::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Checkout
    |--------------------------------------------------------------------------
    */

    'checkout' => [
        // Allow buying without an account.
        'guest' => (bool) env('COMMERCE_GUEST_CHECKOUT', true),

        // How long stock is held for an unpaid order before it is released. Stripe takes a
        // Checkout session from 30 minutes to 24 hours long, so with Stripe it is held for
        // 31 minutes at the least and 23 hours 59 minutes at the most.
        'payment_window_minutes' => max(30, EnvNumber::integer('COMMERCE_PAYMENT_WINDOW', 60)),

        // Most units of one product or variant in a single cart line.
        'max_quantity' => 20,
    ],

    /*
    |--------------------------------------------------------------------------
    | Product images
    |--------------------------------------------------------------------------
    |
    | Uploads are decoded and re-encoded to WebP at three sizes (never enlarged), which
    | removes metadata and anything else hidden in the file; the original is not kept.
    | Images are public, so the disk must be one the web can serve ("public" needs
    | `php artisan storage:link`). Decoding needs memory proportional to the picture's
    | pixels (about four bytes each), so the pixel limit protects the server from a
    | small file that expands into a huge image.
    |
    */

    'images' => [
        'disk' => env('COMMERCE_IMAGE_DISK', 'public'),
        // Largest upload, in kilobytes.
        'max_kilobytes' => 5120,
        // Largest picture, in pixels (width x height). 16 million is a 4000 x 4000 photo.
        'max_pixels' => EnvNumber::integer('COMMERCE_IMAGE_MAX_PIXELS', 16_000_000),
        'max_per_product' => 12,
        // The longest side of each kept size, in pixels.
        'sizes' => ['large' => 1600, 'medium' => 800, 'thumb' => 320],
        'quality' => 82,
    ],

    /*
    |--------------------------------------------------------------------------
    | Digital downloads
    |--------------------------------------------------------------------------
    |
    | Files a product delivers once it is paid for. They are kept on a PRIVATE disk (the
    | default "local" disk is not served by the web server) and read only by the download
    | route, which checks the buyer's grant first: the order page hands out short-lived signed
    | links, and each file can be downloaded a limited number of times. Nothing here changes
    | grants that already exist: the limit applies as it is when a file is downloaded, the
    | expiry is fixed when the order is paid.
    |
    */

    'downloads' => [
        'disk' => env('COMMERCE_DOWNLOAD_DISK', 'local'),
        // Largest file, in kilobytes (the default is 100 MB). PHP's upload_max_filesize and
        // post_max_size must allow it too.
        'max_kilobytes' => max(1, EnvNumber::integer('COMMERCE_DOWNLOAD_MAX_KB', 102400)),
        'max_per_product' => 20,
        // How many times a customer can download each file of an order. 0 means no limit.
        'limit' => max(0, EnvNumber::integer('COMMERCE_DOWNLOAD_LIMIT', 10)),
        // How many days after payment the downloads stop working. 0 means they never do.
        'expires_after_days' => max(0, EnvNumber::integer('COMMERCE_DOWNLOAD_EXPIRY_DAYS', 0)),
        // How long a link on the order page works. The page makes a fresh one each time it is opened.
        'link_minutes' => max(1, EnvNumber::integer('COMMERCE_DOWNLOAD_LINK_MINUTES', 30)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Licence keys
    |--------------------------------------------------------------------------
    |
    | Keys are kept encrypted (with APP_KEY, so back that up with the database) in a pool for the stock
    | they are sold from, and handed to an order when it is paid. See docs/commerce.md.
    |
    */

    'licence_keys' => [
        // Most keys that can be added in one go; add more in several pastes.
        'max_per_upload' => 1000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Wishlists
    |--------------------------------------------------------------------------
    |
    | A signed-in customer can save products to come back to. There is no guest wishlist.
    |
    */

    'wishlist' => [
        // Most products one customer can save.
        'max_items' => max(1, EnvNumber::integer('COMMERCE_WISHLIST_MAX', 200)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Address book
    |--------------------------------------------------------------------------
    |
    | A signed-in customer's saved addresses (Settings → Addresses, and "save for next time" at checkout).
    |
    */

    'addresses' => [
        // Most addresses one customer can save.
        'max' => max(1, EnvNumber::integer('COMMERCE_ADDRESSES_MAX', 20)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Product reviews
    |--------------------------------------------------------------------------
    |
    | A signed-in customer with a verified email can review a product once (and change or delete their
    | review). A review from someone with a paid order for the product is marked "Verified purchase".
    |
    | `approval` decides which reviews wait for staff to publish them: "all", "unverified" (only those from
    | people who did not buy the product) or "none". Anything else is treated as "all", the safe choice.
    |
    */

    'reviews' => [
        'enabled' => (bool) env('COMMERCE_REVIEWS', true),
        // Only people who bought the product can review it.
        'require_purchase' => (bool) env('COMMERCE_REVIEWS_REQUIRE_PURCHASE', false),
        'approval' => env('COMMERCE_REVIEWS_APPROVAL', 'unverified'),
        'per_page' => 10,
        'title_max' => 120,
        'body_min' => 10,
        'body_max' => 5000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Gift cards
    |--------------------------------------------------------------------------
    |
    | Stored value that staff issue (Commerce → Gift cards) and customers spend at checkout, on the
    | whole order including shipping and tax, one card per order. Switching this off hides the box at
    | checkout and stops cards being applied; the ones that exist, and their balances, are kept.
    |
    */

    'gift_cards' => [
        'enabled' => (bool) env('COMMERCE_GIFT_CARDS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Low stock
    |--------------------------------------------------------------------------
    |
    | A tracked product with this many left (or fewer) is shown as low on stock in
    | the ACP. It only labels; the shop keeps selling until it runs out.
    |
    */

    'low_stock_threshold' => max(0, EnvNumber::integer('COMMERCE_LOW_STOCK_THRESHOLD', 5)),

    /*
    |--------------------------------------------------------------------------
    | Orders
    |--------------------------------------------------------------------------
    */

    'orders' => [
        // Prefix of the human-friendly order number, for example MF-000123.
        'number_prefix' => env('COMMERCE_ORDER_PREFIX', 'MF'),
    ],

];
