<?php

namespace Sarajevo2B\Backend\Services;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Sarajevo2B\Backend\DAO\UserDAO;

final class AuthService
{
    private const AUTHENTICATION_ERROR = 'The authentication token is invalid or expired.';

    private UserDAO $users;
    private string $secret;
    private int $ttl;
    private Logger $logger;

    public function __construct(UserDAO $users, string $secret, int $ttl, Logger $logger)
    {
        $this->users = $users;
        $this->secret = $secret;
        $this->ttl = $ttl;
        $this->logger = $logger;
    }

    public function login(array $data): array
    {
        $logEmail = $this->loggableEmail($data['email'] ?? null);
        try {
            Input::only($data, ['email', 'password']);
            Input::requireKeys($data, ['email', 'password']);

            $email = Input::string($data, 'email', 150, true);
            $password = $data['password'];
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || !is_string($password)) {
                throw new ApiException('Email or password is incorrect.', 401);
            }

            $email = strtolower($email);
            $user = $this->users->getByEmail($email);
            if ($user === null || !password_verify($password, $user['password_hash'])) {
                throw new ApiException('Email or password is incorrect.', 401);
            }

            $userId = (int) $user['id'];
            $token = $this->issueToken($userId);
            $this->logger->info('Login successful', ['email' => $email, 'user_id' => $userId]);

            return [
                'token' => $token,
                'expires_in' => $this->ttl,
                'user' => $this->publicUser($user),
            ];
        } catch (ApiException $exception) {
            $this->logger->info('Login failed', [
                'email' => $logEmail,
                'status' => $exception->getStatus(),
            ]);
            throw $exception;
        }
    }

    public function authenticate(string $token): array
    {
        try {
            $claims = JWT::decode($token, new Key($this->secret, 'HS256'));
        } catch (\Throwable $exception) {
            throw new ApiException(self::AUTHENTICATION_ERROR, 401);
        }

        if (($claims->iss ?? null) !== 'sarajevo2b'
            || !isset($claims->iat, $claims->exp)
            || !is_int($claims->iat)
            || !is_int($claims->exp)
            || !isset($claims->sub)
            || !is_string($claims->sub)
            || !ctype_digit($claims->sub)) {
            throw new ApiException(self::AUTHENTICATION_ERROR, 401);
        }

        $userId = (int) $claims->sub;
        if ($userId < 1) {
            throw new ApiException(self::AUTHENTICATION_ERROR, 401);
        }

        $user = $this->users->getById($userId);
        if ($user === null) {
            throw new ApiException(self::AUTHENTICATION_ERROR, 401);
        }

        return $this->publicUser($user);
    }

    private function issueToken(int $userId): string
    {
        $now = time();
        return JWT::encode([
            'iss' => 'sarajevo2b',
            'iat' => $now,
            'exp' => $now + $this->ttl,
            'sub' => (string) $userId,
        ], $this->secret, 'HS256');
    }

    private function publicUser(array $user): array
    {
        unset($user['password_hash']);
        return $user;
    }

    private function loggableEmail($email): ?string
    {
        if (!is_string($email)) {
            return null;
        }

        return strtolower(substr(trim($email), 0, 150));
    }
}
