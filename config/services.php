<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'telegram_oidc' => [
        'client_id' => env('TELEGRAM_OIDC_CLIENT_ID'),
        'client_secret' => env('TELEGRAM_OIDC_CLIENT_SECRET'),
    ],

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

    'arianet_cloud' => [
        // Independent Cloud inventory token: cloud:servers:read only.
        'read_token' => env('ARIANET_CLOUD_READ_TOKEN'),
        // One provider token may carry both scopes; writes remain default OFF.
        'writes_enabled' => (bool) env('ARIANET_CLOUD_WRITES_ENABLED', false),
        // Independent default-OFF Production permission for paid Cloud create.
        'purchase_enabled' => (bool) env('ARIANET_CLOUD_PURCHASE_ENABLED', false),
        'operations_enabled' => (bool) env('ARIANET_CLOUD_OPERATIONS_ENABLED', false),
        'maintenance_enabled' => (bool) env('ARIANET_CLOUD_MAINTENANCE_ENABLED', false),
        'floating_operations_enabled' => (bool) env('ARIANET_CLOUD_FLOATING_OPERATIONS_ENABLED', true),
        'floating_guest_enabled' => (bool) env('ARIANET_CLOUD_FLOATING_GUEST_ENABLED', true),
        'smart_rotation_enabled' => (bool) env('ARIANET_CLOUD_SMART_ROTATION_ENABLED', false),
        'timeout' => (int) env('ARIANET_CLOUD_TIMEOUT', 10),
    ],

    'cloudflare' => [
        'token' => env('CLOUDFLARE_API_TOKEN'),
        'allowed_zones' => env('CLOUDFLARE_ALLOWED_ZONES', ''),
        'dns_writes_enabled' => (bool) env('CLOUDFLARE_DNS_WRITES_ENABLED', false),
    ],

    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret' => env('TURNSTILE_SECRET'),
        'hostnames' => array_values(array_filter(array_map(
            static fn (string $hostname): string => strtolower(trim($hostname)),
            explode(',', (string) env('TURNSTILE_HOSTNAMES', 'crm.denagate.ir')),
        ))),
    ],

    'remnawave' => [
        'url' => env('REMNAWAVE_PANEL_URL'),
        'token' => env('REMNAWAVE_API_TOKEN'),
        'timeout' => (int) env('REMNAWAVE_TIMEOUT', 15),
        'writes_enabled' => (bool) env('REMNAWAVE_WRITES_ENABLED', true),
        // Separate emergency CREATE recovery gate. Disabled until explicitly authorized.
        'recovery_create_enabled' => (bool) env('REMNAWAVE_RECOVERY_CREATE_ENABLED', false),
        // SUP-DIAG-01: observation POST only; OFF until read-only live contract QA.
        'connections_diagnostics_enabled' => (bool) env('REMNAWAVE_CONNECTION_DIAGNOSTICS_ENABLED', false),
        // Root-only GeoCheck POST creates a network probe job; independent default-OFF gate.
        'node_geocheck_enabled' => (bool) env('REMNAWAVE_NODE_GEOCHECK_ENABLED', false),
        'node_ssh_setup_enabled' => (bool) env('NODE_SSH_SETUP_ENABLED', false),
        // NW-02 independently gated: can write to VPS but NEVER to Remnawave Nodes/Hosts.
        'node_ssh_install_enabled' => (bool) env('NODE_SSH_INSTALL_ENABLED', false),
        // Separate gate, only after a real squad UUID/membership review.
        'squad_bindings_live_verified' => (bool) env('REMNAWAVE_SQUAD_BINDINGS_LIVE_VERIFIED', true),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
