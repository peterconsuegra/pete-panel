<?php

return [

    /*
    |--------------------------------------------------------------------------
    | License validation (v2, signed grants)
    |--------------------------------------------------------------------------
    |
    | The store at PETE_DASHBOARD_URL signs license grants with an Ed25519
    | private key that never leaves it. This public key verifies those
    | grants offline. Grants are short-lived and renewed automatically.
    |
    */

    'license_public_key' => env('PETE_LICENSE_PUBLIC_KEY', ''),

    /*
    |--------------------------------------------------------------------------
    | Proxies in front of the panel
    |--------------------------------------------------------------------------
    |
    | IPs or ranges, separated by commas, whose X-Forwarded-For is believed,
    | for example Cloudflare's. Leave it empty when visitors reach the server
    | directly: the login limits and alerts then use the real address.
    |
    */

    'trusted_proxies' => env('PETE_TRUSTED_PROXIES', ''),

];
