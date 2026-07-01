<?php

declare(strict_types=1);

return [

    'app' => [
        'name'     => trim($_ENV['APP_NAME']     ?? 'ExpiryTrack Pro'),
        'env'      => trim($_ENV['APP_ENV']      ?? 'production'),
        'debug'    => (trim($_ENV['APP_DEBUG']   ?? 'false') === 'true'),
        'url'      => trim($_ENV['APP_URL']      ?? 'http://localhost'),
        'key'      => trim($_ENV['APP_KEY']      ?? ''),
        'timezone' => trim($_ENV['APP_TIMEZONE'] ?? 'Africa/Kampala'),
    ],

    'database' => [
        'host'      => $_ENV['DB_HOST']    ?? 'localhost',
        'port'      => $_ENV['DB_PORT']    ?? '3306',
        'name'      => $_ENV['DB_NAME']    ?? 'expirytrack',
        'user'      => $_ENV['DB_USER']    ?? 'root',
        'password'  => $_ENV['DB_PASS']    ?? '',
        'charset'   => 'utf8mb4',
    ],

    'session' => [
        'driver'        => $_ENV['SESSION_DRIVER']        ?? 'database',
        'lifetime'      => (int)($_ENV['SESSION_LIFETIME'] ?? 480),
        'secure_cookie' => ($_ENV['SESSION_SECURE_COOKIE'] ?? 'true') === 'true',
        'same_site'     => $_ENV['SESSION_SAME_SITE']     ?? 'Lax',
        'cookie_name'   => 'etp_session',
    ],

    'cache' => [
        'driver' => $_ENV['CACHE_DRIVER']  ?? 'database',
        'prefix' => $_ENV['CACHE_PREFIX']  ?? 'etp_',
    ],

    'queue' => [
        'driver'       => $_ENV['QUEUE_DRIVER']          ?? 'database',
        'timeout'      => (int)($_ENV['QUEUE_WORKER_TIMEOUT'] ?? 55),
        'max_attempts' => (int)($_ENV['QUEUE_MAX_ATTEMPTS']   ?? 3),
    ],

    'mail' => [
        'driver'     => $_ENV['MAIL_DRIVER']       ?? 'smtp',
        'host'       => $_ENV['MAIL_HOST']         ?? 'localhost',
        'port'       => (int)($_ENV['MAIL_PORT']   ?? 587),
        'username'   => $_ENV['MAIL_USERNAME']     ?? '',
        'password'   => $_ENV['MAIL_PASSWORD']     ?? '',
        'encryption' => $_ENV['MAIL_ENCRYPTION']   ?? 'tls',
        'from_address' => $_ENV['MAIL_FROM_ADDRESS'] ?? 'noreply@example.com',
        'from_name'    => $_ENV['MAIL_FROM_NAME']    ?? 'ExpiryTrack Pro',
    ],

    'marzpay' => [
        'api_url'        => $_ENV['MARZPAY_API_URL']        ?? 'https://wallet.wearemarz.com/api/v1',
        'username'       => $_ENV['MARZPAY_USERNAME']       ?? '',
        'password'       => $_ENV['MARZPAY_PASSWORD']       ?? '',
        'env'            => $_ENV['MARZPAY_ENV']            ?? 'sandbox',
        'webhook_secret' => $_ENV['MARZPAY_WEBHOOK_SECRET'] ?? '',
    ],

    'security' => [
        'bcrypt_rounds'   => (int)($_ENV['BCRYPT_ROUNDS']  ?? 12),
        'jwt_secret'      => trim($_ENV['JWT_SECRET']           ?? ''),
        'encryption_key'  => trim($_ENV['ENCRYPTION_KEY']       ?? ''),
        'rate_limit_login'=> (int)($_ENV['RATE_LIMIT_LOGIN'] ?? 5),
        'rate_limit_api'  => (int)($_ENV['RATE_LIMIT_API']  ?? 60),
        'lockout_attempts'=> 5,
        'lockout_minutes' => 15,
    ],

    'storage' => [
        'path'           => $_ENV['STORAGE_PATH']    ?? BASE_PATH . '/storage',
        'upload_max_size'=> (int)($_ENV['UPLOAD_MAX_SIZE'] ?? 10485760),
    ],

];
