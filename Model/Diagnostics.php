<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model;

use KramKit\Smtp\Model\Config\RouteError;
use KramKit\Smtp\Model\Config\Routing;
use KramKit\Smtp\Model\Smtp\Relay;
use Magento\Store\Api\Data\StoreInterface;

class Diagnostics
{
    public function __construct(
        private readonly Routing $routing,
        private readonly Relay $relay,
        private readonly \KramKit\Smtp\Model\Guard\Environment $environment
    ) {
    }

    public function inspect(StoreInterface $store, bool $connect): array
    {
        $id = (int) $store->getId();
        $enabled = $this->routing->enabled($id);
        $disabled = $this->routing->disabled($id);
        $data = [
            'policy' => $this->environment->mode(),
            'store' => (string) $store->getCode(),
            'mode' => $enabled ? 'smtp' : 'native',
            'mail_disabled' => $disabled,
            'ok' => true,
            'relays' => [],
        ];
        if ($connect && $data['policy'] !== 'live') {
            $data['ok'] = false;
            $data['status'] = 'blocked';
            $data['guidance'] = (string) __('Relay checks are blocked by the deployment policy.');
            return $data;
        }
        $selection = $this->routing->selection($id);
        if (!$enabled && $selection === ['primary' => ''] && !$connect) {
            $data['status'] = 'unconfigured';
            return $data;
        }
        try {
            $route = $this->routing->route($store);
        } catch (\Throwable $error) {
            if ($error instanceof RouteError) {
                $data['role'] = $error->role;
                $data['reason'] = $error->reason;
                $data['guidance'] = (string) $error->guidance();
            }
            $data['ok'] = false;
            $data['status'] = 'invalid_route';
            return $data;
        }
        $data['status'] = $connect ? 'authenticated' : 'configured';
        foreach ($route as $role => $profile) {
            $row = ['profile' => $selection[$role], 'security' => $profile->security, 'auth' => $profile->auth];
            if ($connect) {
                $result = $this->relay->run($profile);
                $row += $result->fields();
                if ($result->status !== 'authenticated') {
                    $data['status'] = 'probe_failed';
                    $data['ok'] = false;
                }
            }
            $data['relays'][$role] = $row;
        }
        return $data;
    }
}
