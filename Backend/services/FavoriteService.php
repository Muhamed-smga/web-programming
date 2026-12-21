<?php

namespace Sarajevo2B\Backend\Services;

use RuntimeException;
use Sarajevo2B\Backend\DAO\FavoriteDAO;

final class FavoriteService
{
    private FavoriteDAO $dao;
    private Logger $logger;

    public function __construct(FavoriteDAO $dao, Logger $logger)
    {
        $this->dao = $dao;
        $this->logger = $logger;
    }

    public function getForUser(int $userId): array
    {
        return $this->dao->getForUser($userId);
    }

    /**
     * @return array{favorite: array, created: bool}
     */
    public function add(int $userId, array $data): array
    {
        Input::only($data, ['place_id']);
        Input::requireKeys($data, ['place_id']);
        $placeId = Input::positiveInt($data, 'place_id', true)
            ?? throw new ApiException('The place_id field is required.', 400);

        if (!$this->dao->placeExists($placeId)) {
            throw new ApiException('The place does not exist.', 400);
        }

        if ($this->dao->existsForUserAndPlace($userId, $placeId)) {
            $favorite = $this->dao->getForUserAndPlace($userId, $placeId)
                ?? throw new RuntimeException('An existing favorite could not be retrieved.');
            return ['favorite' => $favorite, 'created' => false];
        }

        $created = $this->dao->addForUserAndPlace($userId, $placeId);
        $favorite = $this->dao->getForUserAndPlace($userId, $placeId)
            ?? throw new RuntimeException('The favorite could not be retrieved after creation.');

        if ($created) {
            $this->logger->info('Entity created', [
                'entity' => 'favorites',
                'actor_user_id' => $userId,
                'user_id' => $userId,
                'place_id' => $placeId,
            ]);
        }

        return ['favorite' => $favorite, 'created' => $created];
    }

    public function remove(int $userId, int $placeId): void
    {
        if (!$this->dao->removeForUserAndPlace($userId, $placeId)) {
            throw new ApiException('Favorite not found.', 404);
        }

        $this->logger->info('Entity deleted', [
            'entity' => 'favorites',
            'actor_user_id' => $userId,
            'user_id' => $userId,
            'place_id' => $placeId,
        ]);
    }
}
