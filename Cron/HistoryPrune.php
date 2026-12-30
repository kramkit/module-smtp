<?php
declare(strict_types=1);

namespace KramKit\Smtp\Cron;

use KramKit\Smtp\Model\History\Repository;

class HistoryPrune
{
    public function __construct(private readonly Repository $repository)
    {
    }

    public function execute(): void
    {
        for ($batch = 0; $batch < 4; $batch++) {
            $removed = $this->repository->purge();
            if (max($removed) < 500) {
                return;
            }
        }
    }
}
