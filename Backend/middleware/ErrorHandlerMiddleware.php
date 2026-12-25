<?php

namespace Sarajevo2B\Backend\Middleware;

use Flight;
use InvalidArgumentException;
use PDOException;
use Sarajevo2B\Backend\Services\ApiException;
use Sarajevo2B\Backend\Services\Logger;
use Throwable;

final class ErrorHandlerMiddleware
{
    private Logger $logger;
    private RequestLoggingMiddleware $requestLogging;

    public function __construct(Logger $logger, RequestLoggingMiddleware $requestLogging)
    {
        $this->logger = $logger;
        $this->requestLogging = $requestLogging;
    }

    public function __invoke(array $params): void
    {
        $this->before($params);
    }

    public function before(array $params): void
    {
        $this->requestLogging->before($params);
    }

    public function after(array $params): void
    {
        $this->requestLogging->after($params);
    }

    public function handle(Throwable $exception): void
    {
        $status = $this->statusFor($exception);
        $this->requestLogging->logRequest($status);
        $context = $this->requestLogging->requestContext($status);

        if ($status === 401 && ($context['path'] ?? '') !== '/api/auth/login') {
            $this->logger->info('Authentication rejected', $context);
        } elseif ($status === 403) {
            $this->logger->info('Authorization denied', $context);
        }

        if ($status >= 500) {
            $context['exception_class'] = get_class($exception);
            $context['exception_message'] = $exception->getMessage();
            $context['stack_trace'] = $exception->getTraceAsString();
            $this->logger->error('API request failed', $context);
        }

        if ($exception instanceof ApiException) {
            Flight::jsonHalt(['error' => $exception->getMessage()], $status);
            return;
        }

        if ($exception instanceof PDOException && $exception->getCode() === '23000') {
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            if ($driverCode === 1062) {
                Flight::jsonHalt(['error' => 'A record with the same unique value already exists.'], 400);
                return;
            }
            if ($driverCode === 1452) {
                Flight::jsonHalt(['error' => 'A referenced record does not exist.'], 400);
                return;
            }
            if ($driverCode === 1451) {
                Flight::jsonHalt(['error' => 'This record is still referenced and cannot be deleted.'], 400);
                return;
            }
        }

        if ($exception instanceof InvalidArgumentException) {
            Flight::jsonHalt(['error' => $exception->getMessage()], 400);
            return;
        }

        Flight::jsonHalt(['error' => 'An unexpected server error occurred.'], 500);
    }

    public function notFound(): void
    {
        $this->requestLogging->logRequest(404);
        Flight::json(['error' => 'Endpoint not found.'], 404);
    }

    public function methodNotFound($route = null): void
    {
        $this->requestLogging->logRequest(400);
        Flight::jsonHalt(['error' => 'The HTTP method is not supported for this endpoint.'], 400);
    }

    public function handleInitializationFailure(Throwable $exception): void
    {
        $this->requestLogging->logRequest(500);
        $context = $this->requestLogging->requestContext(500);
        $context['exception_class'] = get_class($exception);
        $this->logger->error('API initialization failed', $context);

        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'The API could not initialize. Check database and JWT configuration.']);
        exit;
    }

    private function statusFor(Throwable $exception): int
    {
        if ($exception instanceof ApiException) {
            return $exception->getStatus();
        }

        if ($exception instanceof InvalidArgumentException) {
            return 400;
        }

        if ($exception instanceof PDOException && $exception->getCode() === '23000') {
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            if (in_array($driverCode, [1062, 1452, 1451], true)) {
                return 400;
            }
        }

        return 500;
    }
}
