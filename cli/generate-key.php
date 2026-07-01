#!/usr/bin/env php
<?php

/**
 * Generates a cryptographically secure random key.
 * Run three times to populate APP_KEY, JWT_SECRET, ENCRYPTION_KEY in .env
 *
 * Usage: php cli/generate-key.php
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}

$key = bin2hex(random_bytes(32));  // 64 hex chars = 32 bytes
echo $key . PHP_EOL;
