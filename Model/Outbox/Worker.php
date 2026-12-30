<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Outbox;

use Psr\Log\LoggerInterface;

class Worker
{
    public function __construct(
        private readonly Queue $queue,
        private readonly DispatcherInterface $dispatcher,
        private readonly Settings $settings,
        private readonly LoggerInterface $logger
    ) {
    }

    public function run(int $limit = 25): int
    {
        $this->queue->maintain();
        $processed = 0;
        if ($this->settings->live()) {
            for ($limit = max(1, min(1000, $limit)); $processed < $limit; ++$processed) {
                $event = $this->queue->claim();
                if (!$event) {
                    break;
                }
                try {
                    $reason = $this->dispatcher->dispatch($event);
                } catch (\Throwable) {
                    $reason = 'dispatch_interrupted';
                }
                $this->queue->complete($event, $reason);
            }
        }

        foreach ($this->queue->unreportedAlerts() as $alert) {
            // The application log is independent from the SMTP relays.
            $this->logger->warning('SMTP outbox event requires review', [
                'event_id' => (int) $alert['event_id'],
                'state' => $alert['state'],
                'reason' => $alert['reason'],
            ]);
            $this->queue->alertReported($alert);
        }
        return $processed;
    }
}
