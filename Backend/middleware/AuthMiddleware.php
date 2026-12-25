<?php

namespace Sarajevo2B\Backend\Middleware;

use Flight;
use Sarajevo2B\Backend\Services\AuthService;
use Sarajevo2B\Backend\Services\ApiException;

final class AuthMiddleware
{
    private AuthService $auth;

    public function __construct(AuthService $auth)
    {
        $this->auth = $auth;
    }

    public function before(array $params): void
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (!is_string($header) || trim($header) === '') {
            $header = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        }

        if (!is_string($header) || !preg_match('/\ABearer[ \t]+(\S+)\z/i', $header, $matches)) {
            throw new ApiException('The authentication token is invalid or expired.', 401);
        }

        Flight::set('currentUser', $this->auth->authenticate($matches[1]));
    }
}
