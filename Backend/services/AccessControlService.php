<?php

namespace Sarajevo2B\Backend\Services;

final class AccessControlService
{
    public function assertOwnerOrAdmin(array $user, ?int $ownerId): void
    {
        if (($user['role'] ?? null) === 'admin') {
            return;
        }

        if ($ownerId !== null && (int) ($user['id'] ?? 0) === $ownerId) {
            return;
        }

        throw new ApiException('You are not authorized to access this record.', 403);
    }
}
