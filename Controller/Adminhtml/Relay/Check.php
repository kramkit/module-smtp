<?php
declare(strict_types=1);

namespace KramKit\Smtp\Controller\Adminhtml\Relay;

use KramKit\Smtp\Model\Diagnostics;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

class Check extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Smtp::probe';

    public function __construct(
        Action\Context $context,
        private readonly JsonFactory $json,
        private readonly StoreManagerInterface $stores,
        private readonly Diagnostics $diagnostics,
        private readonly CacheInterface $cache,
        private readonly LockManagerInterface $locks
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('KramKit_Smtp::config');
    }

    public function execute(): Json
    {
        $result = $this->json->create();
        try {
            $code = $this->getRequest()->getPost('store');
            $store = is_string($code) ? ($this->stores->getStores(false, true)[$code] ?? null) : null;
            if (!$store) {
                return $result->setData(['ok' => false, 'messages' => [(string) __('Select a valid store view.')]]);
            }
            $key = 'kramkit_smtp_probe_' . (int) $store->getId();
            $busy = ['ok' => false, 'messages' => [(string) __('Wait 30 seconds before checking this store again.')]];
            if (!$this->locks->lock($key, 0)) {
                return $result->setData($busy);
            }
            try {
                if ($this->cache->load($key) || !$this->cache->save('1', $key, [], 30)) {
                    return $result->setData($busy);
                }
                $report = $this->diagnostics->inspect($store, true);
            } finally {
                $this->locks->unlock($key);
            }
            $messages = [];
            foreach ($report['relays'] as $role => $relay) {
                $reason = match ($relay['status']) {
                    'authenticated' => __('TLS and authentication succeeded.'),
                    'authentication_failed' => __('Check credentials and the provider’s permitted authentication methods.'),
                    'negotiation_failed' => __('Check the certificate, TLS mode and STARTTLS support.'),
                    default => __('Check the host, port, certificate and outbound network access.'),
                };
                $messages[] = (string) __('%1 — %2', $role === 'primary' ? __('Primary') : __('Standby'), $reason);
            }
            return $result->setData([
                'ok' => $report['ok'],
                'messages' => $messages ?: [$report['guidance'] ?? (string) __('Correct the saved relay settings for this store first.')],
            ]);
        } catch (\Throwable) {
            return $result->setData(['ok' => false, 'messages' => [(string) __('Unable to check the saved connections.')]]);
        }
    }
}
