<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Outbox;

interface DispatcherInterface
{
    /**
     * Render from live source references and submit through Submission, or return a safe review reason.
     *
     * @param array<string, mixed> $event
     */
    public function dispatch(array $event): ?string;
}
