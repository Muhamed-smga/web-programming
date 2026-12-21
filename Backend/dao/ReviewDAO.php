<?php

namespace Sarajevo2B\Backend\DAO;

use InvalidArgumentException;
use PDO;

final class ReviewDAO extends BaseDAO
{
    private const SELECT_WITH_NAMES = '
        SELECT
            r.*,
            u.`name` AS `user_name`,
            p.`name` AS `place_name`
        FROM `reviews` r
        INNER JOIN `users` u ON u.`id` = r.`user_id`
        INNER JOIN `places` p ON p.`id` = r.`place_id`
    ';

    public function __construct(PDO $pdo)
    {
        parent::__construct($pdo, 'reviews', ['user_id', 'place_id', 'rating', 'comment']);
    }

    public function getAll(): array
    {
        return $this->getFiltered();
    }

    public function getFiltered(?int $placeId = null, ?int $userId = null): array
    {
        $conditions = [];
        $parameters = [];
        if ($placeId !== null) {
            $conditions[] = 'r.`place_id` = :place_id';
            $parameters['place_id'] = $placeId;
        }
        if ($userId !== null) {
            $conditions[] = 'r.`user_id` = :user_id';
            $parameters['user_id'] = $userId;
        }

        $sql = self::SELECT_WITH_NAMES;
        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= ' ORDER BY r.`created_at` DESC, r.`id` DESC';

        return $this->execute($sql, $parameters)->fetchAll();
    }

    public function getById(int $id): ?array
    {
        if ($id < 1) {
            throw new InvalidArgumentException('ID must be a positive integer.');
        }

        $statement = $this->execute(
            self::SELECT_WITH_NAMES . ' WHERE r.`id` = :id LIMIT 1',
            ['id' => $id]
        );
        $review = $statement->fetch();

        return $review === false ? null : $review;
    }

    public function existsForUserAndPlace(int $userId, int $placeId): bool
    {
        $statement = $this->execute(
            'SELECT 1 FROM `reviews` WHERE `user_id` = :user_id AND `place_id` = :place_id LIMIT 1',
            ['user_id' => $userId, 'place_id' => $placeId]
        );

        return $statement->fetchColumn() !== false;
    }
}
