<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Onboarding;

use KramKit\Smtp\Model\Config\Routing;
use KramKit\Smtp\Model\Config\ScopeMap;
use KramKit\Smtp\Model\Diagnostics;
use KramKit\Smtp\Model\Guard\Environment;
use Magento\Email\Model\Transport;
use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginListInterface;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\ObjectManager\ConfigInterface;
use Magento\Store\Model\StoreManagerInterface;

class Overview
{
    public function __construct(
        private readonly ScopeMap $map,
        private readonly StoreManagerInterface $stores,
        private readonly Diagnostics $diagnostics,
        private readonly Environment $environment,
        private readonly ConfigInterface $objects,
        private readonly PluginListInterface $plugins,
        private readonly Routing $routing
    ) {
    }

    public function views(): array
    {
        $map = $this->map->preview();
        $views = [];
        $ambient = $this->routing->disabled((int) $this->stores->getStore()->getId());
        foreach ($this->stores->getStores(true) as $store) {
            $row = $this->diagnostics->inspect($store, false);
            $selection = $this->routing->selection((int) $store->getId());
            $views[] = $row + [
                'selection' => $selection, 'sources' => $map[$store->getCode()]['sources'],
                'ambient_disabled' => $ambient, 'policy' => $this->environment->mode(),
            ];
        }
        return $views;
    }

    public function conflicts(): array
    {
        $transport = $this->objects->getPreference(TransportInterface::class);
        $names = $transport !== Transport::class ? [$transport] : [];
        $next = '__self';
        $seen = [];
        while (!isset($seen[$next]) && $info = $this->plugins->getNext($transport, 'sendMessage', $next)) {
            $seen[$next] = true;
            $next = $info[DefinitionInterface::LISTENER_AROUND] ?? null;
            foreach (array_merge($info[DefinitionInterface::LISTENER_BEFORE] ?? [],
                $info[DefinitionInterface::LISTENER_AFTER] ?? [], [$next]) as $name) {
                if ($name && !in_array($name, ['WindowsSmtpConfig', 'EmailDisable', 'kramkit_smtp_guard',
                        'kramkit_smtp_route', 'kramkit_emailtemplates_delivery'], true)) {
                    $names[] = $name;
                }
            }
            if ($next === null) {
                break;
            }
        }
        return array_values(array_unique($names));
    }
}
