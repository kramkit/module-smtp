<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Outbox;

class Clock
{
    public function now(): int
    {
        return time();
    }
}
