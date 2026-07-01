<?php

declare(strict_types=1);

namespace App\Support;

use Psr\Log\LoggerInterface;

final class Scheduler
{
    public function __construct(
        private readonly Queue $queue,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Run scheduled tasks. Called on every cron tick.
     */
    public function run(): void
    {
        // Prune old completed jobs
        $pruneDays = (int) $this->config->get('queue.prune_days', 7);
        try {
            $this->queue->pruneCompleted($pruneDays);
        } catch (\Throwable $e) {
            $this->logger->error('Scheduler: pruneCompleted failed', ['error' => $e->getMessage()]);
        }

        // Enqueue daily expiry scan once per day (dedupe by date)
        $todayKey = 'scan_expiring_batches:' . date('Y-m-d');
        $this->queue->push(\App\Jobs\ScanExpiringBatches::class, [], 'default', 0, $todayKey);

        // Enqueue notifications sender (can be deduped short-term)
        $this->queue->push(\App\Jobs\SendQueuedNotifications::class, [], 'default', 0, 'send_queued_notifications');
    }
}
