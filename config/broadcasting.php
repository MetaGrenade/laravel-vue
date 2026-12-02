<?php

use App\Support\Config\EnvNumber;

return [
    'default' => value(function () {
        // `BROADCAST_FORCE_LOG=true` is checked first and wins over everything else: it is for a staging site that has the production Pusher
        // keys (or any other real connection) in its `.env` and must not push to real people. (It used to be read only after an explicit
        // `BROADCAST_CONNECTION=pusher` had already been returned, so next to the `pusher` that `.env.example` sets it did nothing.)
        $forceLog = filter_var(env('BROADCAST_FORCE_LOG', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        if ($forceLog === true) {
            return 'log';
        }

        $configuredDriver = env('BROADCAST_CONNECTION');

        $hasPusherCredentials = env('PUSHER_APP_ID') && env('PUSHER_APP_KEY') && env('PUSHER_APP_SECRET');

        if ($configuredDriver === 'pusher' && ! $hasPusherCredentials) {
            $configuredDriver = null;
        }

        if ($configuredDriver && $configuredDriver !== 'log') {
            return $configuredDriver;
        }

        if ($hasPusherCredentials) {
            return 'pusher';
        }

        return $configuredDriver ?: 'log';
    }),

    'connections' => [
        'pusher' => [
            'driver' => 'pusher',
            'key' => env('PUSHER_APP_KEY'),
            'secret' => env('PUSHER_APP_SECRET'),
            'app_id' => env('PUSHER_APP_ID'),
            'options' => value(function () {
                $scheme = env('PUSHER_SCHEME', 'https');

                $options = [
                    'cluster' => env('PUSHER_APP_CLUSTER'),
                    'scheme' => $scheme,
                ];

                $host = env('PUSHER_HOST');

                if ($host !== null && $host !== '') {
                    $options['host'] = $host;
                }

                $port = env('PUSHER_PORT');

                if ($port === null || $port === '') {
                    $options['port'] = $scheme === 'https' ? 443 : 80;
                } else {
                    $options['port'] = (int) $port;
                }

                $forcedTls = env('PUSHER_FORCE_TLS');

                if ($scheme !== 'https') {
                    $options['useTLS'] = false;
                } elseif ($forcedTls === null || $forcedTls === '') {
                    $options['useTLS'] = true;
                } else {
                    $options['useTLS'] = filter_var($forcedTls, FILTER_VALIDATE_BOOL);
                }

                // How long the whole call may take, in seconds. It is Pusher's own setting and not the HTTP client's: the library hands it to every
                // request it makes, which outranks a limit given to the client. 0 is no limit.
                $options['timeout'] = max(0, EnvNumber::integer('PUSHER_TIMEOUT', 5));

                return $options;
            }),

            // What Laravel gives the HTTP client the library calls through. They belong here, beside `options`, and not in it: Laravel reads
            // them from the connection, and the library ignores an option it does not know, so they were set in `options` for a long time
            // and did nothing.
            'client_options' => value(function () {
                // How long to wait for a connection, in seconds. 0 is no limit.
                $clientOptions = ['connect_timeout' => max(0, EnvNumber::integer('PUSHER_CONNECT_TIMEOUT', 2))];

                $verifySsl = env('PUSHER_VERIFY_SSL');

                if ($verifySsl !== null && $verifySsl !== '') {
                    $verifySsl = filter_var($verifySsl, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

                    if ($verifySsl !== null) {
                        $clientOptions['verify'] = $verifySsl;
                    }
                }

                $caBundle = env('PUSHER_CA_BUNDLE');

                if ($caBundle !== null && $caBundle !== '') {
                    $clientOptions['verify'] = $caBundle;
                }

                return $clientOptions;
            }),
        ],

        'ably' => [
            'driver' => 'ably',
            'key' => env('ABLY_KEY'),
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => 'default',
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],
    ],
];
