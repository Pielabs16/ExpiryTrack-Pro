<?php

declare(strict_types=1);

namespace App\Notifications;

interface NotificationChannel
{
    /**
     * Send a notification using channel-specific payload.
     * Returns an array with at least `status` and optional `error` keys.
     *
     * @param array $payload
     * @return array
     */
    public function send(array $payload): array;
}
