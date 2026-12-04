<?php

declare(strict_types=1);

namespace App\Ai\Http;

use App\Ai\AiServiceClient;
use App\Shared\Http\JsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final class AiController
{
    public function __construct(
        private readonly AiServiceClient $client,
        private readonly JsonResponder $json,
    ) {
    }

    public function warmup(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            $this->client->health();
            $ready = true;
        } catch (Throwable) {
            $ready = false;
        }

        return $this->json->success($response, ['ready' => $ready]);
    }
}
