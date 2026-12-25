<?php

namespace Sarajevo2B\Backend\Middleware;

use Flight;
use Sarajevo2B\Backend\Services\ApiException;

final class RoleMiddleware
{
    private array $roles;

    public function __construct(string|array $roles)
    {
        $this->roles = is_array($roles) ? array_values($roles) : [$roles];
        foreach ($this->roles as $role) {
            if (!is_string($role) || trim($role) === '') {
                throw new \InvalidArgumentException('Allowed roles must be non-empty strings.');
            }
        }
        if ($this->roles === []) {
            throw new \InvalidArgumentException('At least one allowed role must be specified.');
        }
    }

    public function before(array $params): void
    {
        $user = Flight::get('currentUser');
        if (!is_array($user)
            || !isset($user['id'], $user['role'])
            || (int) $user['id'] < 1
            || !is_string($user['role'])) {
            throw new ApiException('Authentication is required.', 401);
        }
        if (!in_array($user['role'] ?? null, $this->roles, true)) {
            throw new ApiException('Your role is not permitted to perform this action.', 403);
        }
    }
}
