<?php

declare(strict_types=1);

namespace App\Jobs;

interface JobHandlerInterface
{
    /** Handle the job with provided payload */
    public function handle(array $data): void;
}
