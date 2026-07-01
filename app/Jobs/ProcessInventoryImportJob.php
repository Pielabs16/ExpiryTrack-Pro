<?php

declare(strict_types=1);

namespace App\Jobs;

use Psr\Log\LoggerInterface;

final class ProcessInventoryImportJob implements JobHandlerInterface
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function handle(array $data): void
    {
        $this->logger->info('ProcessInventoryImportJob started', ['data' => $data]);

        // Placeholder implementation: real logic lives in InventoryService.
        // The job is resolved by the container; if asynchronous processing
        // is required, move the import handling here and call InventoryService.

        $this->logger->info('ProcessInventoryImportJob finished', ['data' => $data]);
    }
}
