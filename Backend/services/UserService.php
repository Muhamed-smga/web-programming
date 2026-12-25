<?php

namespace Sarajevo2B\Backend\Services;

use Sarajevo2B\Backend\DAO\UserDAO;
use Throwable;

final class UserService
{
    private UserDAO $dao;
    private Logger $logger;

    public function __construct(UserDAO $dao, Logger $logger)
    {
        $this->dao = $dao;
        $this->logger = $logger;
    }

    public function register(array $data): array
    {
        Input::only($data, ['name', 'email', 'password']);
        return $this->create($data, false, null);
    }

    public function createByAdmin(array $data, int $actorUserId): array
    {
        Input::only($data, ['name', 'email', 'password', 'role']);
        return $this->create($data, true, $actorUserId);
    }

    public function getAll(): array
    {
        return array_map([$this, 'withoutPasswordHash'], $this->dao->getAll());
    }

    public function getById(int $id): array
    {
        $user = $this->dao->getById($id);
        if ($user === null) {
            throw new ApiException('User not found.', 404);
        }

        return $this->withoutPasswordHash($user);
    }

    public function update(int $id, array $data, bool $isAdmin, int $actorId, bool $replace = false): array
    {
        $fields = $isAdmin ? ['name', 'email', 'password', 'role'] : ['name', 'email', 'password'];
        Input::only($data, $fields);
        if ($replace) {
            Input::requireKeys($data, ['name', 'email']);
            if ($isAdmin) {
                Input::requireKeys($data, ['role']);
            }
        }
        if ($data === []) {
            throw new ApiException('At least one field is required.', 400);
        }
        if ($id === $actorId && array_key_exists('role', $data)) {
            throw new ApiException('You cannot change your own role.', 400);
        }

        $changes = $this->validateUserFields($data, $isAdmin);
        if (array_key_exists('email', $changes)) {
            $this->ensureEmailAvailable($changes['email'], $id);
        }
        if (array_key_exists('password', $data)) {
            $changes['password_hash'] = $this->hashPassword($data['password']);
            unset($changes['password']);
        }

        $roleTransaction = array_key_exists('role', $changes);
        if ($roleTransaction) {
            $this->dao->beginTransaction();
        }

        try {
            if ($roleTransaction) {
                $adminIds = $this->dao->getAdminIdsForUpdate();
                $existingUser = $this->dao->getById($id);
                if ($existingUser === null) {
                    throw new ApiException('User not found.', 404);
                }
                if ($existingUser['role'] === 'admin'
                    && $changes['role'] === 'user'
                    && count($adminIds) <= 1) {
                    throw new ApiException('The last administrator cannot be demoted.', 400);
                }
            }

            $user = $this->dao->update($id, $changes);
            if ($user === null) {
                throw new ApiException('User not found.', 404);
            }
            if ($roleTransaction) {
                $this->dao->commit();
            }
        } catch (\PDOException $exception) {
            if ($roleTransaction) {
                $this->dao->rollBack();
            }
            $this->throwIfDuplicateEmail($exception);
            throw $exception;
        } catch (Throwable $exception) {
            if ($roleTransaction) {
                $this->dao->rollBack();
            }
            throw $exception;
        }

        $this->logger->info('User updated', [
            'entity' => 'users',
            'record_id' => (int) $user['id'],
            'actor_user_id' => $actorId,
        ]);
        return $this->withoutPasswordHash($user);
    }

    public function delete(int $id, int $actorUserId): void
    {
        $this->dao->beginTransaction();
        try {
            $adminIds = $this->dao->getAdminIdsForUpdate();
            $user = $this->dao->getById($id);
            if ($user === null) {
                throw new ApiException('User not found.', 404);
            }
            if ($user['role'] === 'admin' && count($adminIds) <= 1) {
                throw new ApiException('The last administrator cannot be deleted.', 400);
            }
            if (!$this->dao->delete($id)) {
                throw new ApiException('User not found.', 404);
            }
            $this->dao->commit();
        } catch (Throwable $exception) {
            $this->dao->rollBack();
            throw $exception;
        }

        $this->logger->info('User deleted', [
            'entity' => 'users',
            'record_id' => $id,
            'actor_user_id' => $actorUserId,
        ]);
    }

    private function create(array $data, bool $allowRole, ?int $actorUserId): array
    {
        Input::requireKeys($data, ['name', 'email', 'password']);
        $fields = $this->validateUserFields($data, $allowRole);
        $this->ensureEmailAvailable($fields['email']);
        $fields['password_hash'] = $this->hashPassword($data['password']);
        $fields['role'] = $allowRole && array_key_exists('role', $data) ? $fields['role'] : 'user';
        unset($fields['password']);

        try {
            $user = $this->dao->create($fields);
            $this->logger->info($allowRole ? 'User created' : 'User registered', [
                'entity' => 'users',
                'record_id' => (int) $user['id'],
                'actor_user_id' => $actorUserId,
            ]);
            return $this->withoutPasswordHash($user);
        } catch (\PDOException $exception) {
            $this->throwIfDuplicateEmail($exception);
            throw $exception;
        }
    }

    private function validateUserFields(array $data, bool $allowRole): array
    {
        $fields = [];
        if (array_key_exists('name', $data)) {
            $fields['name'] = Input::string($data, 'name', 100, true);
        }
        if (array_key_exists('email', $data)) {
            $email = Input::string($data, 'email', 150, true);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new ApiException('The email address is invalid.', 400);
            }
            $fields['email'] = strtolower($email);
        }
        if (array_key_exists('password', $data)) {
            $password = $data['password'];
            if (!is_string($password) || mb_strlen($password) < 8 || mb_strlen($password) > 255) {
                throw new ApiException('The password must contain between 8 and 255 characters.', 400);
            }
            $fields['password'] = $password;
        }
        if (array_key_exists('role', $data)) {
            if (!$allowRole || !in_array($data['role'], ['admin', 'user'], true)) {
                throw new ApiException('The role is invalid.', 400);
            }
            $fields['role'] = $data['role'];
        }

        return $fields;
    }

    private function hashPassword(string $password): string
    {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        if ($hash === false) {
            throw new \RuntimeException('Password hashing failed.');
        }

        return $hash;
    }

    private function ensureEmailAvailable(string $email, ?int $exceptUserId = null): void
    {
        $existingUser = $this->dao->getByEmail($email);
        if ($existingUser !== null && (int) $existingUser['id'] !== $exceptUserId) {
            throw new ApiException('Email is already registered.', 400);
        }
    }

    private function throwIfDuplicateEmail(\PDOException $exception): void
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        if ((string) $exception->getCode() === '23000' && $driverCode === 1062) {
            throw new ApiException('Email is already registered.', 400);
        }
    }

    private function withoutPasswordHash(array $user): array
    {
        unset($user['password_hash']);
        return $user;
    }
}
