<?php

return [
    'webhook_secret' => env('CARDBASE_WEBHOOK_SECRET', ''),
    // Sandbox events share the live signing secret. Lot writes stay off
    // until this is true, so a sandbox close cannot move a real auction.
    'apply_sandbox_events' => filter_var(env('CARDBASE_APPLY_SANDBOX_EVENTS', false), FILTER_VALIDATE_BOOLEAN),
    // Server only. The same names as the Next.js customer. Sandbox is the default bid and poll URL.
    'api_key' => env('CARDBASE_API_KEY', ''),
    'paraqon_url' => rtrim((string) env('CARDBASE_PARAQON_URL', 'https://cardbase.io/api/partner/v1/auctions/paraqon/sandbox'), '/'),
    // Our Socket.IO server. Production sets CARDBASE_SOCKET_URL before cutover.
    // SOCKET_PUBLISH_TOKEN belongs on Laravel and the notification listener only.
    // The customer app never receives it. Empty skips the emit.
    'socket_url' => rtrim((string) env('CARDBASE_SOCKET_URL', 'https://socket.test.tcgbid.hk'), '/'),
    'socket_token' => (string) env('SOCKET_PUBLISH_TOKEN', ''),
    'socket_channel' => (string) env('SOCKET_CHANNEL', 'paraqon'),
];
