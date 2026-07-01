<?php

declare(strict_types=1);

namespace App\Support;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Database-backed queue for shared hosting environments.
 *
 * Jobs are rows in the `jobs` table.
 * The cron worker (cli/worker.php) calls process() every minute.
 * No persistent worker process required.
 *
 * Job payload: a serialized array with 'handler' (FQCN) and 'data' (array).
 * Job handlers implement JobHandlerInterface::handle(array $data): void.
 *
 * Deduplication: the optional $dedupeKey prevents the same logical job
 * from being queued twice (e.g. same notification to same recipient for
 * same batch/rule). Insert fails silently if dedupe key exists.
 */
final class Queue
{
    public function __construct(
        private readonly Connection      $db,
        private readonly LoggerInterface $logger,
        private readonly Config          $config,
    ) {}

    // ── Enqueue ───────────────────────────────────────────────────────────────

    public function push(
        string  $handler,
        array   $data        = [],
        string  $queue       = 'default',
        int     $delaySeconds = 0,
        ?string $dedupeKey   = null,
    ): ?int {
        $availableAt = date('Y-m-d H:i:s', time() + $delaySeconds);
        $payload     = json_encode(['handler' => $handler, 'data' => $data], JSON_THROW_ON_ERROR);

        try {
            if ($dedupeKey !== null) {
                // Check if a pending/reserved job with this key exists
                $existing = $this->db->fetchOne(
                    "SELECT id FROM jobs WHERE dedupe_key = ? AND status IN ('pending','reserved')",
                    [$dedupeKey]
                );
                if ($existing) {
                    return null; // Already queued — idempotent
                }
            }

            $this->db->insert('jobs', [
                'queue'        => $queue,
                'payload'      => $payload,
                'status'       => 'pending',
                'attempts'     => 0,
                'max_attempts' => (int) $this->config->get('queue.max_attempts', 3),
                'dedupe_key'   => $dedupeKey,
                'available_at' => $availableAt,
                'created_at'   => date('Y-m-d H:i:s'),
            ]);

            return (int) $this->db->lastInsertId();
        } catch (\Throwable $e) {
            $this->logger->error('Queue push failed', [
                'handler' => $handler,
                'error'   => $e->getMessage(),
            ]);
            return null;
        }
    }

    // ── Worker (called by cli/worker.php via cron) ────────────────────────────

    /**
     * Processes pending jobs until $timeLimit seconds have elapsed.
     * Each job runs in a try/catch; a crashing job does not halt the worker.
     *
     * @param \DI\Container $container DI container for resolving job handlers
     */
    public function process(\DI\Container $container, int $timeLimit = 55, string $queue = 'default'): array
    {
        $startTime = time();
        $stats     = ['processed' => 0, 'failed' => 0, 'skipped' => 0];

        while ((time() - $startTime) < $timeLimit) {
            $job = $this->reserve($queue);

            if ($job === null) {
                break; // Nothing left to process
            }

            try {
                $payload = json_decode($job['payload'], true, 512, JSON_THROW_ON_ERROR);
                $handler = $container->get($payload['handler']);

                if (! $handler instanceof \App\Jobs\JobHandlerInterface) {
                    throw new \RuntimeException(
                        "Job handler {$payload['handler']} must implement JobHandlerInterface"
                    );
                }

                $handler->handle($payload['data']);
                $this->markCompleted($job['id']);
                $stats['processed']++;

            } catch (\Throwable $e) {
                $this->logger->error('Job failed', [
                    'job_id'  => $job['id'],
                    'handler' => $payload['handler'] ?? 'unknown',
                    'error'   => $e->getMessage(),
                    'trace'   => $e->getTraceAsString(),
                ]);

                $this->markFailed($job, $e->getMessage());
                $stats['failed']++;
            }
        }

        return $stats;
    }

    // ── Private: job lifecycle ────────────────────────────────────────────────

    private function reserve(string $queue): ?array
    {
        // Atomic reserve: UPDATE ... LIMIT 1 then fetch
        // Prevents two concurrent cron runs (overlap protection) from
        // double-processing the same job.
        $this->db->executeStatement(
            "UPDATE jobs
             SET status = 'reserved',
                 reserved_at = NOW(),
                 attempts = attempts + 1
             WHERE status = 'pending'
               AND queue = ?
               AND available_at <= NOW()
             ORDER BY id ASC
             LIMIT 1",
            [$queue]
        );

        $job = $this->db->fetchAssociative(
            "SELECT * FROM jobs
             WHERE status = 'reserved' AND queue = ?
             ORDER BY reserved_at ASC LIMIT 1",
            [$queue]
        );

        return $job ?: null;
    }

    private function markCompleted(int $id): void
    {
        $this->db->executeStatement(
            "UPDATE jobs SET status = 'completed', completed_at = NOW() WHERE id = ?",
            [$id]
        );
    }

    private function markFailed(array $job, string $error): void
    {
        $maxAttempts = (int) $job['max_attempts'];
        $attempts    = (int) $job['attempts'];

        if ($attempts >= $maxAttempts) {
            // Move to failed_jobs table for forensics
            $this->db->insert('failed_jobs', [
                'queue'       => $job['queue'],
                'payload'     => $job['payload'],
                'error'       => mb_substr($error, 0, 2000),
                'attempts'    => $attempts,
                'failed_at'   => date('Y-m-d H:i:s'),
            ]);
            $this->db->delete('jobs', ['id' => $job['id']]);
        } else {
            // Exponential backoff: 1min, 5min, 30min
            $backoffSeconds = [60, 300, 1800][$attempts - 1] ?? 1800;
            $this->db->executeStatement(
                "UPDATE jobs
                 SET status = 'pending',
                     available_at = DATE_ADD(NOW(), INTERVAL ? SECOND),
                     last_error = ?
                 WHERE id = ?",
                [$backoffSeconds, mb_substr($error, 0, 2000), $job['id']]
            );
        }
    }

    // ── Maintenance ───────────────────────────────────────────────────────────

    /** Prune completed jobs older than $days days. Called by scheduler. */
    public function pruneCompleted(int $days = 7): int
    {
        return (int) $this->db->executeStatement(
            "DELETE FROM jobs WHERE status = 'completed' AND completed_at < DATE_SUB(NOW(), INTERVAL ? DAY)",
            [$days]
        );
    }

    /** Release jobs that have been reserved but not processed (stale cron). */
    public function releaseStuck(int $minutesOld = 10): int
    {
        return (int) $this->db->executeStatement(
            "UPDATE jobs SET status = 'pending', reserved_at = NULL
             WHERE status = 'reserved' AND reserved_at < DATE_SUB(NOW(), INTERVAL ? MINUTE)",
            [$minutesOld]
        );
    }
}
