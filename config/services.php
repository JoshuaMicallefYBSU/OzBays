<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'changelog' => [
        'token' => env('CHANGELOG_TOKEN'),
    ],

    // VATSIM's datafeed as OzSystems saves it (App\Services\VatsimFeed). Unset, or out of date: this site downloads
    // its own.
    'vatsim' => [
        'feed_file' => env('VATSIM_FEED_FILE'),
    ],

    'airlabs' => [
        'key' => env('AIRLABS_API_KEY'),
    ],

    // Trial against AirLabs (App\Jobs\AeroDataBoxTrialJob). No key: the trial doesn't run.
    'aerodatabox' => [
        'key' => env('AERODATABOX_API_KEY'),
    ],

    'hoppie' => [
        'logon'    => env('HOPPIE_LOGON'),
        'callsign' => env('HOPPIE_CALLSIGN', 'OZBAYS'),
    ],

    'discord' => [
        'bot_token' => env('DISCORD_BOT_TOKEN'),

        // Webhook for the public feedback form (posts each submission with a link to /dashboard/feedback)
        'feedback_webhook' => env('DISCORD_FEEDBACK_WEBHOOK'),

        // Local development - #local-logs
        'local' => [
            'errors' => 1454375087473168405,
        ],

        // Live server - #system-errors, shared with OzServer
        'production' => [
            'errors' => 1454268931467640983,
        ],

    ],

    // VATSIM Radar back2back integration - Radar sends this as a Bearer token to set pilots' bay requests
    'radar' => [
        'token' => env('RADAR_API_TOKEN'),
    ],

    // The bearer token the OzSystems bot sends for /api/v1/pilot-stats, for its /stats command. Unset turns the
    // endpoint off. The same value goes in the bot's OZBAYS_BOT_TOKEN.
    'bot' => [
        'token' => env('OZBAYS_BOT_TOKEN'),
    ],

    // Public (pk.) Mapbox token for the live map and the dashboard bay picker
    'mapbox' => [
        'token' => env('MAPBOX_TOKEN', 'pk.eyJ1Ijoiam9zaHVhbWljYWxsZWZ5YnN1IiwiYSI6ImNsb241cndobzB6Y2oyam5ya3JvdzVndGMifQ.EEFitNQf_9gmMdnQO4ywXw'),
    ],

];
