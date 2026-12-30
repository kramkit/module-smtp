<?php
declare(strict_types=1);

namespace KramKit\Smtp\Console;

use KramKit\Smtp\Model\Diagnostics;
use KramKit\Smtp\Model\Onboarding\SenderChecks;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Check extends Command
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Diagnostics $diagnostics,
        private readonly SenderChecks $sender
    ) {
        parent::__construct('kramkit:smtp:check');
    }

    protected function configure(): void
    {
        $this->setDescription('Check saved SMTP routes offline or verify one store’s connections without sending mail.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Exact store view code, including admin if needed')
            ->addOption('connect', null, InputOption::VALUE_NONE, 'Connect to the selected store’s relays and authenticate')
            ->addOption('dns', null, InputOption::VALUE_NONE, 'Look up the selected sender domains using the system resolver')
            ->addOption('identity', null, InputOption::VALUE_REQUIRED, 'general, sales, support, custom1 or custom2')
            ->addOption('selector', null, InputOption::VALUE_REQUIRED, 'Optional DKIM selector for the From domain')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print machine-readable results');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $code = $input->getOption('store');
        $connect = (bool) $input->getOption('connect');
        $json = (bool) $input->getOption('json');
        $results = [];
        $exit = self::SUCCESS;
        try {
            $dns = (bool) $input->getOption('dns');
            $selector = $input->getOption('selector');
            $identity = $input->getOption('identity');
            if ((!$dns && ($identity !== null || $selector !== null)) || (($dns || $connect) && !$code)) {
                throw new \InvalidArgumentException();
            }
            $stores = $this->stores->getStores(true, true);
            if ($code !== null && !isset($stores[$code])) {
                throw new \InvalidArgumentException();
            }
            foreach ($code !== null ? [$stores[$code]] : $stores as $store) {
                $row = $this->diagnostics->inspect($store, $connect);
                if ($dns && $row['policy'] === 'live') {
                    $row['sender'] = $this->sender->inspect((int) $store->getId(), $identity ?? 'general', $selector);
                    $row['ok'] = $row['ok'] && $row['sender']['address'] === 'valid';
                } elseif ($dns) {
                    $row['ok'] = false;
                    $row['status'] = 'blocked';
                }
                $results[] = $row;
                if (!$row['ok']) {
                    $exit = self::FAILURE;
                }
            }
        } catch (\InvalidArgumentException) {
            $output->writeln($json ? '{"error":"invalid_options"}' :
                'Specify a valid --store=CODE for --connect or --dns. Check the identity and DKIM selector.');
            return self::INVALID;
        } catch (\Throwable) {
            $output->writeln($json ? '{"error":"configuration_unavailable"}' : 'Unable to read SMTP settings.');
            return self::FAILURE;
        }

        if ($json) {
            $output->writeln(json_encode($results, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return $exit;
        }
        foreach ($results as $row) {
            $output->writeln(sprintf(
                '%s  %s  %s  %s',
                $row['store'], $row['mode'], $row['mail_disabled'] ? 'mail disabled' : 'mail enabled', $row['status']
            ), OutputInterface::OUTPUT_RAW);
            $output->writeln('  Deployment policy ' . $row['policy'], OutputInterface::OUTPUT_RAW);
            foreach ($row['sender'] ?? [] as $name => $value) {
                $output->writeln('  ' . $name . '  ' . $value, OutputInterface::OUTPUT_RAW);
            }
            if (isset($row['guidance'])) {
                $output->writeln('  ' . ($row['guidance'] ?? 'Review the deployment configuration.'), OutputInterface::OUTPUT_RAW);
            }
            foreach ($row['relays'] as $role => $relay) {
                $output->writeln(sprintf(
                    '  %s  %s  %s  %s  %s %s',
                    $role, $relay['profile'], $relay['security'], $relay['auth'],
                    $relay['status'] ?? 'offline', $relay['smtp_code'] ?? ''
                ), OutputInterface::OUTPUT_RAW);
            }
        }
        return $exit;
    }
}
