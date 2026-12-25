<?php

namespace Sarajevo2B\Backend\Services;

use Sarajevo2B\Backend\DAO\AdminStatsDAO;

final class AdminStatsService
{
    private AdminStatsDAO $dao;

    public function __construct(AdminStatsDAO $dao)
    {
        $this->dao = $dao;
    }

    public function getStats(): array
    {
        return $this->dao->getStats();
    }
}
