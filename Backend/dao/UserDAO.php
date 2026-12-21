<?php

namespace Sarajevo2B\Backend\DAO;

use PDO;

final class UserDAO extends BaseDAO
{
    public function __construct(PDO $pdo)
    {
        parent::__construct($pdo, 'users', ['name', 'email', 'password_hash', 'role']);
    }

    public function getByEmail(string $email): ?array
    {
        $statement = $this->execute(
            'SELECT * FROM `users` WHERE `email` = :email LIMIT 1',
            ['email' => $email]
        );
        $user = $statement->fetch();

        return $user === false ? null : $user;
    }

    public function countAdmins(): int
    {
        $statement = $this->execute(
            'SELECT COUNT(*) FROM `users` WHERE `role` = :role',
            ['role' => 'admin']
        );

        return (int) $statement->fetchColumn();
    }

    public function beginTransaction(): void
    {
        $this->pdo->beginTransaction();
    }

    public function commit(): void
    {
        $this->pdo->commit();
    }

    public function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function getAdminIdsForUpdate(): array
    {
        $sql = 'SELECT `id` FROM `users` WHERE `role` = :role ORDER BY `id` ASC';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }

        $statement = $this->execute($sql, ['role' => 'admin']);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }
}
