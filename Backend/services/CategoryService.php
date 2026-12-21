<?php

namespace Sarajevo2B\Backend\Services;

use Sarajevo2B\Backend\DAO\CategoryDAO;

final class CategoryService
{
    private CategoryDAO $dao;
    private Logger $logger;

    public function __construct(CategoryDAO $dao, Logger $logger)
    {
        $this->dao = $dao;
        $this->logger = $logger;
    }

    public function getAll(): array
    {
        return $this->dao->getAll();
    }

    public function getById(int $id): array
    {
        return $this->dao->getById($id) ?? throw new ApiException('Category not found.', 404);
    }

    public function create(array $data, int $actorUserId): array
    {
        Input::only($data, ['name', 'description']);
        $category = $this->dao->create([
            'name' => Input::string($data, 'name', 100, true),
            'description' => Input::string($data, 'description', 65535),
        ]);
        $this->logger->info('Entity created', [
            'entity' => 'categories',
            'record_id' => (int) $category['id'],
            'actor_user_id' => $actorUserId,
        ]);
        return $category;
    }

    public function update(int $id, array $data, bool $replace, int $actorUserId): array
    {
        Input::only($data, ['name', 'description']);
        if ($replace) {
            Input::requireKeys($data, ['name', 'description']);
        }
        if ($data === []) {
            throw new ApiException('At least one field is required.', 400);
        }

        $changes = [];
        if (array_key_exists('name', $data)) {
            $changes['name'] = Input::string($data, 'name', 100, true);
        }
        if (array_key_exists('description', $data)) {
            $changes['description'] = Input::string($data, 'description', 65535);
        }

        $category = $this->dao->update($id, $changes) ?? throw new ApiException('Category not found.', 404);
        $this->logger->info('Entity updated', [
            'entity' => 'categories',
            'record_id' => $id,
            'actor_user_id' => $actorUserId,
        ]);
        return $category;
    }

    public function delete(int $id, int $actorUserId): void
    {
        if ($this->dao->hasPlaces($id)) {
            throw new ApiException('This category cannot be deleted while places use it.', 400);
        }
        if (!$this->dao->delete($id)) {
            throw new ApiException('Category not found.', 404);
        }
        $this->logger->info('Entity deleted', [
            'entity' => 'categories',
            'record_id' => $id,
            'actor_user_id' => $actorUserId,
        ]);
    }
}
