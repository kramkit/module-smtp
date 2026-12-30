<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\History;

use Magento\Backend\Model\Session;
use KramKit\Smtp\Model\OperatorError;

class FilterState
{
    private const SESSION_KEY = 'kramkit_smtp_history_filters';
    private const SAVABLE = ['store_id', 'template_class', 'status', 'date_from', 'date_to'];

    public function __construct(
        private readonly Session $session,
        private readonly AdminAccess $access,
        private readonly Policy $policy,
        private readonly RecipientKey $recipientKey,
        private readonly Orders $orders,
        private readonly Repository $repository
    ) {
    }

    public function apply(#[\SensitiveParameter] array $fromForm): void
    {
        $settings = array_intersect_key($fromForm, array_flip([...self::SAVABLE, 'submission_id', 'order_number']));
        $settings = array_filter($settings, static fn ($value): bool => $value !== '');
        $recipient = $fromForm['recipient'] ?? '';
        if ($recipient !== '') {
            $store = $this->store($settings, $this->access->stores());
            if (!is_string($recipient) || $store === null || !$this->policy->indexesRecipients($store)) {
                throw new OperatorError(__('Select a store view where exact recipient lookup is enabled.'));
            }
            try {
                $digest = $this->recipientKey->digest($store, $recipient);
            } catch (\Throwable) {
                throw new OperatorError(__('Exact recipient lookup is unavailable.'));
            }
            if ($digest === null) {
                throw new OperatorError(__('Enter a complete email address.'));
            }
            $settings['recipient_key'] = $digest;
        }
        $this->resolve($settings);
        $this->session->setData(self::SESSION_KEY, $settings);
    }

    public function clear(): void
    {
        $this->session->unsetData(self::SESSION_KEY);
    }

    public function current(): array
    {
        return $this->resolve($this->settings());
    }

    public function settings(): array
    {
        return (array) $this->session->getData(self::SESSION_KEY);
    }

    public function views(): array
    {
        return array_column($this->repository->views($this->access->userId()), 'view_name');
    }

    public function saveView(mixed $name): void
    {
        $name = $this->viewName($name);
        $settings = array_intersect_key($this->settings(), array_flip(self::SAVABLE));
        $this->resolve($settings);
        $views = $this->views();
        if (count($views) >= 30 && !in_array($name, $views, true)) {
            throw new OperatorError(__('Remove a saved view before adding another.'));
        }
        $this->repository->saveView($this->access->userId(), $name, $settings);
    }

    public function loadView(mixed $name): void
    {
        $name = $this->viewName($name);
        foreach ($this->repository->views($this->access->userId()) as $row) {
            if ($row['view_name'] === $name) {
                $settings = json_decode((string) $row['filters'], true, 8, JSON_THROW_ON_ERROR);
                $this->apply(is_array($settings) ? array_intersect_key($settings, array_flip(self::SAVABLE)) : []);
                return;
            }
        }
        throw new OperatorError(__('The saved view is unavailable.'));
    }

    public function removeView(mixed $name): void
    {
        $this->repository->removeView($this->access->userId(), $this->viewName($name));
    }

    private function resolve(array $settings): array
    {
        $stores = $this->access->stores();
        $store = $this->store($settings, $stores);
        $filters = $store !== null ? ['store_id' => $store] : [];
        $order = null;

        foreach ([
            'submission_id' => '/^[a-f0-9]{24,64}$/D',
            'recipient_key' => '/^[a-f0-9]{64}$/D',
            'order_number' => '/^[\pL\pN._-]{1,50}$/uD',
        ] as $key => $pattern) {
            if (isset($settings[$key]) && (!is_string($settings[$key]) || !preg_match($pattern, $settings[$key]))) {
                throw new OperatorError(__('One of the search values is invalid.'));
            }
        }

        foreach ([
            'template_class' => Recorder::CLASSES,
            'status' => [...Recorder::STATUSES, 'bounced', 'delivered'],
        ] as $key => $options) {
            if (isset($settings[$key])) {
                if (!in_array($settings[$key], $options, true)) {
                    throw new OperatorError(__('One of the filter choices is unavailable.'));
                }
                $filters[$key] = $settings[$key];
            }
        }
        if (isset($settings['submission_id'])) {
            $filters['submission_id'] = $settings['submission_id'];
        }
        if (isset($settings['recipient_key'])) {
            if ($store === null || !$this->policy->indexesRecipients($store)) {
                throw new OperatorError(__('Exact recipient lookup is unavailable for this store view.'));
            }
            $filters['recipient_key'] = $settings['recipient_key'];
        }
        if (isset($settings['order_number'])) {
            if ($store === null || !$this->access->seesOrders() || !$this->policy->linksSales($store)) {
                throw new OperatorError(__('Order lookup is unavailable for this store view.'));
            }
            $order = $this->orders->lookup($store, $settings['order_number']);
            if ($order === null) {
                throw new OperatorError(__('The order is unavailable in the selected store view.'));
            }
            $filters['order_id'] = (int) $order['entity_id'];
        }
        if (isset($settings['date_from'])) {
            $filters['from'] = $this->day($settings['date_from']);
        }
        if (isset($settings['date_to'])) {
            $filters['until'] = $this->day($settings['date_to']) + 86400;
        }
        if (isset($filters['from'], $filters['until']) && $filters['from'] >= $filters['until']) {
            throw new OperatorError(__('Enter a start date on or before the end date.'));
        }
        return ['stores' => $stores, 'filters' => $filters, 'order' => $order];
    }

    private function store(array $settings, array $stores): ?int
    {
        if (!isset($settings['store_id'])) {
            return null;
        }
        $store = filter_var($settings['store_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 65535]]);
        if ($store === false || !isset($stores[$store])) {
            throw new OperatorError(__('Select an available store view.'));
        }
        return $store;
    }

    private function day(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/^20\d{2}-\d{2}-\d{2}$/D', $value)) {
            throw new OperatorError(__('Enter a valid UTC calendar date.'));
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new OperatorError(__('Enter a valid UTC calendar date.'));
        }
        return $date->getTimestamp();
    }

    private function viewName(mixed $name): string
    {
        $name = is_string($name) ? trim($name) : '';
        if (strlen($name) > 144 || !preg_match('/^[\pL\pN][\pL\pN _.\-]{0,47}$/uD', $name)) {
            throw new OperatorError(__('Enter a view name of up to 48 letters, numbers, spaces, dots, underscores, or hyphens.'));
        }
        return $name;
    }
}
