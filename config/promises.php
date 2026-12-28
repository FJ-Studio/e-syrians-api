<?php

declare(strict_types=1);

return [
    // Dedicated server-to-server key; never a browser, session, admin or Didit credential.
    'read_proxy_secret' => env('PROMISE_READ_PROXY_SECRET'),
];
