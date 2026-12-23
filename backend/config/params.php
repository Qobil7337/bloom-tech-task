<?php

// Application settings. Secrets come from the environment (.env / docker-compose), never from code.
return [
    'demoPay' => [
        'secret' => getenv('DEMO_PAY_SECRET') ?: null,
    ],
];
