#!/usr/bin/env php
<?php

/**
 * ExpiryTrack Pro — Cron Worker
 *
 * This script is invoked by cPanel's cron manager every minute:
 *   * * * * * /usr/bin/php /home/youruser/expirytrack/cli/worker.php >> /dev/null 2>&1
 *
 * It does three things per run:
 *   1. Releases any stuck reserved jobs (cron overlap protection)
 *   2. Runs the scheduler — checks which scheduled tasks are due and
 *      enqueues their jobs
 *   3. Processes the job queue for up to 55 seconds
 *
 * On shared hosting there is no persistent process. This is the only worker.
 * The 55-second limit ensures the script exits before the next cron tick.
 */

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('START_TIME', microtime(true));
define('IS_CLI', PHP_SAPI === 'cli');

if (! IS_CLI) {
    http_response_code(403);
    exit('CLI only');
}

require BASE_PATH . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

// ── Build container (same as web, minus Slim) ─────────────────────────────────
$builder = new \DI\ContainerBuilder();
(require BASE_PATH . '/app/bootstrap.php')($builder);
$container = $builder->build();

/** @var \App\Support\Queue $queue */
$queue  = $container->get(\App\Support\Queue::class);
/** @var \App\Support\Scheduler $scheduler */
$scheduler = $container->get(\App\Support\Scheduler::class);
/** @var \Psr\Log\LoggerInterface $logger */
$logger = $container->get(\Psr\Log\LoggerInterface::class);

$logger->info('Worker started');

// ── Step 1: Release stuck jobs ────────────────────────────────────────────────
$released = $queue->releaseStuck(minutesOld: 10);
if ($released > 0) {
    $logger->warning("Released {$released} stuck jobs");
}

// ── Step 2: Run scheduler ────────────────────────────────────────────────────
$scheduler->run();

// ── Step 3: Process queues (55s budget, keeping 5s buffer before next tick) ──
$timeLimit = (int) ($_ENV['QUEUE_WORKER_TIMEOUT'] ?? 55);

// Process billing queue first (payments are time-sensitive)
$billingStats = $queue->process($container, min(20, $timeLimit), 'billing');

// Process default queue with remaining time
$elapsed     = (int) (microtime(true) - START_TIME);
$remaining   = $timeLimit - $elapsed;

if ($remaining > 2) {
    $defaultStats = $queue->process($container, $remaining, 'default');
} else {
    $defaultStats = ['processed' => 0, 'failed' => 0, 'skipped' => 0];
}

$totalTime = round(microtime(true) - START_TIME, 2);

$logger->info('Worker finished', [
    'time_seconds' => $totalTime,
    'billing'      => $billingStats,
    'default'      => $defaultStats,
]);
