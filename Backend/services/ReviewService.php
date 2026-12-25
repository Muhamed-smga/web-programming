<?php

namespace Sarajevo2B\Backend\Services;

use Sarajevo2B\Backend\DAO\ReviewDAO;
use Sarajevo2B\Backend\DAO\PlaceDAO;

final class ReviewService
{
    private ReviewDAO $dao;
    private PlaceDAO $placeDAO;
    private AccessControlService $accessControl;
    private Logger $logger;

    public function __construct(
        ReviewDAO $dao,
        PlaceDAO $placeDAO,
        AccessControlService $accessControl,
        Logger $logger
    ) {
        $this->dao = $dao;
        $this->placeDAO = $placeDAO;
        $this->accessControl = $accessControl;
        $this->logger = $logger;
    }

    public function getAll(array $filters = []): array
    {
        $placeId = Input::queryPositiveInt($filters, 'place_id');
        $userId = Input::queryPositiveInt($filters, 'user_id');
        return $this->dao->getFiltered($placeId, $userId);
    }

    public function getById(int $id): array
    {
        return $this->dao->getById($id) ?? throw new ApiException('Review not found.', 404);
    }

    public function getByIdForModification(int $id, array $user): array
    {
        $review = $this->dao->getById($id);
        $ownerId = $review === null ? null : (int) $review['user_id'];
        $this->accessControl->assertOwnerOrAdmin($user, $ownerId);

        if ($review === null) {
            throw new ApiException('Review not found.', 404);
        }

        return $review;
    }

    public function create(int $userId, array $data): array
    {
        Input::only($data, ['place_id', 'rating', 'comment']);
        Input::requireKeys($data, ['place_id', 'rating']);
        $validated = $this->validate($data);
        if ($this->placeDAO->getById($validated['place_id']) === null) {
            throw new ApiException('Place not found.', 400);
        }
        if ($this->dao->existsForUserAndPlace($userId, $validated['place_id'])) {
            throw new ApiException('You have already reviewed this place.', 400);
        }
        $validated['user_id'] = $userId;

        try {
            $review = $this->dao->create($validated);
            $this->logger->info('Entity created', [
                'entity' => 'reviews',
                'record_id' => (int) $review['id'],
                'actor_user_id' => $userId,
            ]);
            return $review;
        } catch (\PDOException $exception) {
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            if ((string) $exception->getCode() === '23000' && $driverCode === 1062) {
                throw new ApiException('You have already reviewed this place.', 400);
            }

            throw $exception;
        }
    }

    public function update(int $id, array $data, int $actorUserId): array
    {
        Input::only($data, ['rating', 'comment']);
        if ($data === []) {
            throw new ApiException('At least one field is required.', 400);
        }
        $validated = $this->validate($data);

        $review = $this->dao->update($id, $validated)
            ?? throw new ApiException('Review not found.', 404);
        $this->logger->info('Entity updated', [
            'entity' => 'reviews',
            'record_id' => $id,
            'actor_user_id' => $actorUserId,
        ]);
        return $review;
    }

    public function delete(int $id, int $actorUserId): void
    {
        if (!$this->dao->delete($id)) {
            throw new ApiException('Review not found.', 404);
        }
        $this->logger->info('Entity deleted', [
            'entity' => 'reviews',
            'record_id' => $id,
            'actor_user_id' => $actorUserId,
        ]);
    }

    private function validate(array $data): array
    {
        $validated = [];
        if (array_key_exists('place_id', $data)) {
            $validated['place_id'] = Input::positiveInt($data, 'place_id', true);
        }
        if (array_key_exists('rating', $data)) {
            $validated['rating'] = Input::rating($data, 'rating', true);
        }
        if (array_key_exists('comment', $data)) {
            $validated['comment'] = Input::string($data, 'comment', 65535);
        }

        return $validated;
    }
}
