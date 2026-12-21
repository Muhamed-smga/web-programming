<?php

namespace Sarajevo2B\Backend\Middleware;

use Flight;
use Sarajevo2B\Backend\Services\Logger;

final class RequestLoggingMiddleware
{
    private Logger $logger;
    private float $startedAt;
    private bool $logged = false;

    public function __construct(Logger $logger)
    {
        $this->logger = $logger;
        $this->startedAt = microtime(true);
        register_shutdown_function([$this, 'logAtShutdown']);
    }

    public function before(array $params): void
    {
        $this->startedAt = microtime(true);
    }

    public function after(array $params): void
    {
        $this->logRequest();
    }

    public function logRequest(?int $status = null): void
    {
        if ($this->logged) {
            return;
        }

        $this->logged = true;
        if ($status === null) {
            $status = Flight::response()->status();
            $httpStatus = http_response_code();
            if ($status === 200 && is_int($httpStatus) && $httpStatus !== 200) {
                $status = $httpStatus;
            }
        }
        if (!is_int($status) || $status < 100) {
            $status = 200;
        }

        $this->logger->info('HTTP request completed', $this->requestContext($status));
    }

    public function logAtShutdown(): void
    {
        $this->logRequest();
    }

    public function requestContext(int $status): array
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        $user = Flight::get('currentUser');

        return [
            'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? 'CLI'),
            'path' => is_string($path) ? $path : '',
            'status' => $status,
            'user' => is_array($user) && isset($user['id'])
                ? (string) (int) $user['id']
                : 'guest',
            'user_id' => is_array($user) && isset($user['id']) ? (int) $user['id'] : null,
            'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'duration_ms' => (int) round((microtime(true) - $this->startedAt) * 1000),
        ];
    }
}
