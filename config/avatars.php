<?php

use App\Support\Config\EnvNumber;

/*
 * Members' pictures (docs/members.md#pictures). A picture is always a file of the site's own: an upload from Settings -> Profile, or
 * the provider's picture copied once when an account is made through, or linked to, Google, Discord or Steam. A member cannot type the
 * address of a picture somewhere else, because every browser that showed it would then tell that host who was looking.
 */
return [
    // The largest file a member may upload, in kilobytes. A provider's picture larger than this is not copied.
    'max_kilobytes' => EnvNumber::integer('AVATAR_MAX_KILOBYTES', 2048),

    // The side of the square WebP that is kept, in pixels. A smaller picture is not enlarged.
    'size' => 256,

    // How long the copy of a provider's picture may take, in seconds, before the member keeps their initials instead.
    'provider_timeout' => 5,

    // The only hosts a provider's picture is ever fetched from, by provider: an exact name, https, the standard port. A picture the
    // provider gives with any other address is not fetched (the member keeps their initials), so the server never asks for an address
    // that a member, or anyone else, could choose.
    'provider_hosts' => [
        'google' => ['lh3.googleusercontent.com', 'lh4.googleusercontent.com', 'lh5.googleusercontent.com', 'lh6.googleusercontent.com'],
        'discord' => ['cdn.discordapp.com'],
        'steam' => [
            'avatars.steamstatic.com',
            'avatars.akamai.steamstatic.com',
            'avatars.cloudflare.steamstatic.com',
            'avatars.fastly.steamstatic.com',
            'steamcdn-a.akamaihd.net',
        ],
    ],
];
