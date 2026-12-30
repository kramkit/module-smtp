<?php
declare(strict_types=1);

namespace KramKit\Smtp\Plugin;

use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;

/** Keep the originating store when the builder is reused or store emulation ends before send. */
class TemplateScope
{
    private \WeakMap $builders;
    private \WeakMap $transports;

    public function __construct(private readonly StoreManagerInterface $stores)
    {
        $this->builders = new \WeakMap();
        $this->transports = new \WeakMap();
    }

    public function beforeSetTemplateOptions(TransportBuilder $subject, $templateOptions): void
    {
        $store = $templateOptions['store'] ?? null;
        $this->builders[$subject] = $store instanceof StoreInterface ? $store->getId() : $store;
    }

    public function aroundGetTransport(TransportBuilder $subject, callable $proceed): TransportInterface
    {
        $scope = $this->builders[$subject] ?? null;
        unset($this->builders[$subject]);
        $transport = $proceed();
        $this->transports[$transport] = $scope;
        return $transport;
    }

    public function store(TransportInterface $transport): StoreInterface
    {
        return $this->stores->getStore($this->transports[$transport] ?? null);
    }
}
