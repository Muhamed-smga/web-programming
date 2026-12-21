<?php

namespace Sarajevo2B\Backend\DAO;

use PDO;
use RuntimeException;

final class AdminStatsDAO
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function getStats(): array
    {
        $countsStatement = $this->pdo->prepare(
            'SELECT
                (SELECT COUNT(*) FROM `users`) AS `users`,
                (SELECT COUNT(*) FROM `places`) AS `places`,
                (SELECT COUNT(*) FROM `categories`) AS `categories`,
                (SELECT COUNT(*) FROM `events`) AS `events`,
                (SELECT COUNT(*) FROM `reviews`) AS `reviews`'
        );
        $countsStatement->execute();
        $counts = $countsStatement->fetch(PDO::FETCH_ASSOC);
        if ($counts === false) {
            throw new RuntimeException('Admin statistics could not be retrieved.');
        }

        $reviewsStatement = $this->pdo->prepare(
            'SELECT
                r.`id`,
                r.`user_id`,
                r.`place_id`,
                r.`rating`,
                r.`comment`,
                r.`created_at`,
                u.`name` AS `user_name`,
                p.`name` AS `place_name`
            FROM `reviews` r
            INNER JOIN `users` u ON u.`id` = r.`user_id`
            INNER JOIN `places` p ON p.`id` = r.`place_id`
            ORDER BY r.`created_at` DESC, r.`id` DESC
            LIMIT 5'
        );
        $reviewsStatement->execute();

        $recentReviews = array_map(static function (array $review): array {
            $review['id'] = (int) $review['id'];
            $review['user_id'] = (int) $review['user_id'];
            $review['place_id'] = (int) $review['place_id'];
            $review['rating'] = (int) $review['rating'];
            return $review;
        }, $reviewsStatement->fetchAll(PDO::FETCH_ASSOC));

        return [
            'counts' => [
                'users' => (int) $counts['users'],
                'places' => (int) $counts['places'],
                'categories' => (int) $counts['categories'],
                'events' => (int) $counts['events'],
                'reviews' => (int) $counts['reviews'],
            ],
            'recent_reviews' => $recentReviews,
        ];
    }
}
