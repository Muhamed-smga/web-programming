<?php

namespace Sarajevo2B\Backend\DAO;

use PDO;
use PDOException;

final class FavoriteDAO extends BaseDAO
{
    private const SELECT_WITH_PLACE = '
        SELECT
            p.`id` AS `id`,
            p.`id` AS `place_id`,
            p.`name`,
            p.`address`,
            p.`image_url`,
            c.`name` AS `category_name`,
            review_summary.`average_rating`,
            COALESCE(review_summary.`review_count`, 0) AS `review_count`
        FROM `favorites` f
        INNER JOIN `places` p ON p.`id` = f.`place_id`
        INNER JOIN `categories` c ON c.`id` = p.`category_id`
        LEFT JOIN (
            SELECT
                `place_id`,
                ROUND(AVG(`rating`), 1) AS `average_rating`,
                COUNT(*) AS `review_count`
            FROM `reviews`
            GROUP BY `place_id`
        ) review_summary ON review_summary.`place_id` = p.`id`
    ';

    public function __construct(PDO $pdo)
    {
        parent::__construct($pdo, 'favorites', ['user_id', 'place_id']);
    }

    public function getForUser(int $userId): array
    {
        $statement = $this->execute(
            self::SELECT_WITH_PLACE . ' WHERE f.`user_id` = :user_id ORDER BY f.`created_at` DESC, f.`id` DESC',
            ['user_id' => $userId]
        );

        return array_map([$this, 'normalizePlace'], $statement->fetchAll());
    }

    public function getForUserAndPlace(int $userId, int $placeId): ?array
    {
        $statement = $this->execute(
            self::SELECT_WITH_PLACE . ' WHERE f.`user_id` = :user_id AND f.`place_id` = :place_id LIMIT 1',
            ['user_id' => $userId, 'place_id' => $placeId]
        );
        $favorite = $statement->fetch();

        return $favorite === false ? null : $this->normalizePlace($favorite);
    }

    public function existsForUserAndPlace(int $userId, int $placeId): bool
    {
        $statement = $this->execute(
            'SELECT 1 FROM `favorites` WHERE `user_id` = :user_id AND `place_id` = :place_id LIMIT 1',
            ['user_id' => $userId, 'place_id' => $placeId]
        );

        return $statement->fetchColumn() !== false;
    }

    public function placeExists(int $placeId): bool
    {
        $statement = $this->execute(
            'SELECT 1 FROM `places` WHERE `id` = :place_id LIMIT 1',
            ['place_id' => $placeId]
        );

        return $statement->fetchColumn() !== false;
    }

    public function addForUserAndPlace(int $userId, int $placeId): bool
    {
        try {
            $this->execute(
                'INSERT INTO `favorites` (`user_id`, `place_id`) VALUES (:user_id, :place_id)',
                ['user_id' => $userId, 'place_id' => $placeId]
            );
        } catch (PDOException $exception) {
            if ($this->isDuplicateFavorite($exception)) {
                return false;
            }
            throw $exception;
        }

        return true;
    }

    public function removeForUserAndPlace(int $userId, int $placeId): bool
    {
        $statement = $this->execute(
            'DELETE FROM `favorites` WHERE `user_id` = :user_id AND `place_id` = :place_id',
            ['user_id' => $userId, 'place_id' => $placeId]
        );

        return $statement->rowCount() > 0;
    }

    private function normalizePlace(array $favorite): array
    {
        $favorite['id'] = (int) $favorite['id'];
        $favorite['place_id'] = (int) $favorite['place_id'];
        $favorite['average_rating'] = $favorite['average_rating'] === null
            ? null
            : (float) $favorite['average_rating'];
        $favorite['review_count'] = (int) $favorite['review_count'];

        return $favorite;
    }

    private function isDuplicateFavorite(PDOException $exception): bool
    {
        $errorInfo = $exception->errorInfo;
        if (!\is_array($errorInfo) || ($errorInfo[0] ?? null) !== '23000') {
            return false;
        }

        $driverCode = (int) ($errorInfo[1] ?? 0);
        if ($driverCode === 1062) {
            return true;
        }

        return $driverCode === 19
            && strpos(
                (string) ($errorInfo[2] ?? ''),
                'UNIQUE constraint failed: favorites.user_id, favorites.place_id'
            ) !== false;
    }
}
