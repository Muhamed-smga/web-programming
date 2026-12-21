<?php

namespace Sarajevo2B\Backend\DAO;

use InvalidArgumentException;
use PDO;

final class PlaceDAO extends BaseDAO
{
    private const SELECT_WITH_SUMMARY = '
        SELECT
            p.*,
            c.`name` AS `category_name`,
            review_summary.`average_rating`,
            COALESCE(review_summary.`review_count`, 0) AS `review_count`
        FROM `places` p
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
        parent::__construct($pdo, 'places', [
            'category_id',
            'name',
            'description',
            'address',
            'latitude',
            'longitude',
            'phone',
            'website',
            'opening_hours',
            'image_url',
        ]);
    }

    public function getAll(): array
    {
        return $this->getFiltered();
    }

    public function getFiltered(?int $categoryId = null, ?string $search = null): array
    {
        $conditions = [];
        $parameters = [];
        if ($categoryId !== null) {
            $conditions[] = 'p.`category_id` = :category_id';
            $parameters['category_id'] = $categoryId;
        }
        if ($search !== null) {
            $escapedSearch = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
            $conditions[] = '(p.`name` LIKE :name_search ESCAPE \'!\' OR p.`address` LIKE :address_search ESCAPE \'!\')';
            $parameters['name_search'] = '%' . $escapedSearch . '%';
            $parameters['address_search'] = '%' . $escapedSearch . '%';
        }

        $sql = self::SELECT_WITH_SUMMARY;
        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= ' ORDER BY p.`id` ASC';

        $statement = $this->execute($sql, $parameters);
        return array_map([$this, 'normalizeSummary'], $statement->fetchAll());
    }

    public function getById(int $id): ?array
    {
        if ($id < 1) {
            throw new InvalidArgumentException('ID must be a positive integer.');
        }

        $statement = $this->execute(
            self::SELECT_WITH_SUMMARY . ' WHERE p.`id` = :id LIMIT 1',
            ['id' => $id]
        );
        $place = $statement->fetch();

        return $place === false ? null : $this->normalizeSummary($place);
    }

    private function normalizeSummary(array $place): array
    {
        $place['average_rating'] = $place['average_rating'] === null
            ? null
            : (float) $place['average_rating'];
        $place['review_count'] = (int) $place['review_count'];
        return $place;
    }
}
