<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class BatchApiController
{
    public function index(Request $request, Response $response): Response
    {
        $response->getBody()->write('Batch API index placeholder');
        return $response;
    }

    public function expiring(Request $request, Response $response): Response
    {
        $response->getBody()->write('Batch API expiring placeholder');
        return $response;
    }

    public function show(Request $request, Response $response): Response
    {
        $response->getBody()->write('Batch API show placeholder');
        return $response;
    }
}
