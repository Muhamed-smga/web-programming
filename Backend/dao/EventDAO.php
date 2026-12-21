<?php

namespace Sarajevo2B\Backend\DAO;

use InvalidArgumentException;
use PDO;

final class EventDAO extends BaseDAO
{
    private const SELECT_WITH_PLACE = '
        SELECT e.*, p.`name` AS `place_name`, p.`address` AS `place_address`
        FROM `events` e
        LEFT JOIN `places` p ON p.`id` = e.`place_id`
    ';

    public function __construct(PDO $pdo)
    {
        parent::__construct($pdo, 'events', [
            'place_id',
            'title',
            'description',
            'event_date',
            'start_time',
            'end_time',
            'image_url',
        ]);
    }

    public function getAll(): array
    {
        return $this->getFiltered();
    }

    public function getFiltered(?string $dateFrom = null, ?int $placeId = null, bool $upcoming = false): array
    {
        $conditions = [];
        $parameters = [];
        if ($dateFrom !== null) {
            $conditions[] = 'e.`event_date` >= :date_from';
            $parameters['date_from'] = $dateFrom;
        }
        if ($placeId !== null) {
            $conditions[] = 'e.`place_id` = :place_id';
            $parameters['place_id'] = $placeId;
        }
        if ($upcoming) {
            $conditions[] = 'e.`event_date` >= CURRENT_DATE';
        }

        $sql = self::SELECT_WITH_PLACE;
        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= ' ORDER BY e.`event_date` ASC, e.`start_time` ASC, e.`id` ASC';

        return $this->execute($sql, $parameters)->fetchAll();
    }

    public function getById(int $id): ?array
    {
        if ($id < 1) {
            throw new InvalidArgumentException('ID must be a positive integer.');
        }

        $statement = $this->execute(
            self::SELECT_WITH_PLACE . ' WHERE e.`id` = :id LIMIT 1',
            ['id' => $id]
        );
        $event = $statement->fetch();

        return $event === false ? null : $event;
    }
}
