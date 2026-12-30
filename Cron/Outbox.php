<?php
declare(strict_types=1);

namespace KramKit\Smtp\Cron;

use KramKit\Smtp\Model\Outbox\Worker;

class Outbox
{
    public function __construct(private readonly Worker $worker)
    {
    }

    public function execute(): void
    {
        $this->worker->run();
    }
}
