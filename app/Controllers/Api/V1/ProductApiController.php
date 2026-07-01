<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ProductApiController
{
    public function index(Request $request, Response $response): Response
    {
        $response->getBody()->write('Product API index placeholder');
        return $response;
    }

    public function show(Request $request, Response $response): Response
    {
        $response->getBody()->write('Product API show placeholder');
        return $response;
    }
}
