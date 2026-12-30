<?php
declare(strict_types=1);

namespace KramKit\Smtp\Console;

use KramKit\Smtp\Model\Outbox\Queue;
use KramKit\Smtp\Model\Outbox\Worker;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Outbox extends Command
{
    public function __construct(
        private readonly Queue $queue,
        private readonly Worker $worker,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:smtp:outbox')
            ->setDescription('Inspect or manage recovery for eligible sales emails.')
            ->addArgument('operation', InputArgument::OPTIONAL, 'status, list, attempts, mode, review or work', 'status')
            ->addArgument('value', InputArgument::OPTIONAL, 'State filter, event ID, mode, or worker limit')
            ->addArgument('decision', InputArgument::OPTIONAL, 'cancel, confirm-accepted or confirm-not-accepted')
            ->addOption('provider-confirmed', null, InputOption::VALUE_NONE, 'Confirm that provider evidence was checked.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $operation = $input->getArgument('operation');
        $value = $input->getArgument('value');
        $decision = $input->getArgument('decision');
        $eventId = $value !== null ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

        try {
            switch ($operation) {
                case 'status':
                    $output->writeln('Outbox mode is ' . $this->queue->mode() . '.');
                    $counts = [];
                    foreach ($this->queue->counts() as $state => $count) {
                        $counts[] = [$state, $count];
                    }
                    (new Table($output))->setHeaders(['State', 'Events'])->setRows($counts)->render();
                    return self::SUCCESS;
                case 'list':
                    $this->table($output, $this->queue->recent($value));
                    return self::SUCCESS;
                case 'attempts':
                    if ($eventId) {
                        $this->table($output, $this->queue->attempts($eventId));
                        return self::SUCCESS;
                    }
                    break;
                case 'mode':
                    if (in_array($value, Queue::MODES, true)) {
                        $this->queue->setMode($value);
                        $this->logger->notice('SMTP outbox mode changed', ['mode' => $value, 'operator' => 'cli']);
                        $output->writeln('Outbox mode is ' . $value . '.');
                        return self::SUCCESS;
                    }
                    break;
                case 'review':
                    $valid = $decision === 'cancel' || (in_array($decision, ['confirm-accepted', 'confirm-not-accepted'], true)
                        && $input->getOption('provider-confirmed'));
                    if ($eventId && $valid && $this->queue->review($eventId, $decision)) {
                        $this->logger->notice('SMTP outbox event reviewed', [
                            'event_id' => $eventId, 'decision' => $decision, 'operator' => 'cli',
                        ]);
                        $output->writeln('Outbox event updated.');
                        return self::SUCCESS;
                    }
                    break;
                case 'work':
                    if ($value === null || ($eventId && $eventId <= 1000)) {
                        $processed = $this->worker->run($eventId ?: 25);
                        $output->writeln($processed . ' events processed.');
                        return self::SUCCESS;
                    }
                    break;
            }
        } catch (\Throwable) {
            $output->writeln('<error>The SMTP outbox operation failed. Check database and application health.</error>');
            return self::FAILURE;
        }

        $output->writeln('<error>The operation is unavailable for the supplied arguments or event state.</error>');
        return self::INVALID;
    }

    private function table(OutputInterface $output, array $rows): void
    {
        if (!$rows) {
            $output->writeln('No matching records.');
            return;
        }
        (new Table($output))->setHeaders(array_keys($rows[0]))->setRows($rows)->render();
    }
}
