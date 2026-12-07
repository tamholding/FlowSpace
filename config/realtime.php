<?php

return [
    'enabled' => env('REALTIME_ENABLED', true),
    // Internal URL Laravel uses to push events to the Socket.IO server.
    'url' => env('REALTIME_URL', 'http://127.0.0.1:6001'),
    // Shared secret between Laravel and the Socket.IO server.
    'secret' => env('REALTIME_SECRET', 'change-me'),
];
