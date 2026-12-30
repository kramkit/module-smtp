<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Config;

use Magento\Config\App\Config\Source\EnvironmentConfigSource;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Config\File\ConfigFilePool;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/** Preview the merged route before Magento mutates any rows, including inherited child views. */
class ScopeMap
{
    private const FIELDS = ['enabled' => '0', 'primary' => '', 'standby' => '', 'log_success' => '0'];
    private const PREFIX = 'kramkit_smtp/routing/';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly DeploymentConfig $deployment,
        private readonly EnvironmentConfigSource $environment,
        private readonly Routing $routing,
        private readonly DeploymentConfig\Reader $files
    ) {
    }

    public function changes(string $scope, mixed $code, array $fields, ?string $lock = null): void
    {
        $target = match ($scope) {
            'stores', 'store' => 'stores/' . $this->stores->getStore($code)->getCode(),
            'websites', 'website' => 'websites/' . $this->stores->getWebsite($code)->getCode(),
            default => 'default'
        };
        $edits = [];
        foreach (array_intersect_key($fields, self::FIELDS) as $key => $field) {
            if (isset($field['value']) || !empty($field['inherit'])) {
                $edits[$key] = empty($field['inherit']) ? (string) $field['value'] : null;
            }
        }
        if ($edits) {
            $this->calculate($target, $edits, [], $lock);
        }
    }

    public function imports(array $data): void
    {
        $this->calculate('import', [], $data);
    }

    public function preview(): array
    {
        return $this->calculate(null, []);
    }

    private function calculate(?string $target, array $edits, array $import = [], ?string $lock = null): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->resource->getTableName('core_config_data'))
            ->where('path IN (?)', array_map(static fn ($f) => self::PREFIX . $f, array_keys(self::FIELDS))));
        $values = [];
        foreach ($rows as $row) {
            $values[$row['scope']][(int) $row['scope_id']][substr($row['path'], strlen(self::PREFIX))] = $row['value'];
        }
        $env = $this->environment->get();
        $deployment = (array) $this->deployment->get('system', []);
        // A CLI lock replaces the file value. Applying it as a database edit would mask it with the old lock.
        if ($lock !== null) {
            $section = $target === 'default' ? ['default'] : explode('/', $target, 2);
            $node = &$deployment;
            foreach ($section as $part) {
                $node = &$node[$part];
            }
            foreach ($edits as $name => $value) {
                $node['kramkit_smtp']['routing'][$name] = $value;
            }
            unset($node);
            if ($lock === ConfigFilePool::APP_CONFIG) {
                $deployment = array_replace_recursive($deployment, $this->files->load(ConfigFilePool::APP_ENV)['system'] ?? []);
            }
        }
        $views = [];
        foreach ($this->stores->getStores(true) as $store) {
            $website = $this->stores->getWebsite($store->getWebsiteId());
            $chain = [
                ['default', 0, 'default'],
                ['websites', (int) $website->getId(), (string) $website->getCode()],
                ['stores', (int) $store->getId(), (string) $store->getCode()],
            ];
            $effective = self::FIELDS;
            $sources = array_fill_keys(array_keys($effective), 'module');
            $affected = $target === 'import';
            foreach ($chain as [$scope, $id, $code]) {
                $prefix = $scope === 'default' ? $scope : "$scope/$code";
                $dbValues = $values[$scope][$id] ?? [];
                if ($target === $prefix) {
                    $affected = true;
                    if ($lock === null) {
                        $dbValues = array_replace($dbValues, $edits);
                    }
                }
                foreach (['database' => $dbValues, 'deployment' => $deployment, 'import' => $import, 'environment' => $env] as $source => $data) {
                    if ($source !== 'database') {
                        $section = $scope === 'default' ? ($data['default'] ?? []) : ($data[$scope][$code] ?? $data[$scope][strtolower($code)] ?? []);
                        $data = $section['kramkit_smtp']['routing'] ?? [];
                    }
                    foreach (array_intersect_key($data, self::FIELDS) as $field => $value) {
                        if ($value !== null) {
                            $effective[$field] = (string) $value;
                            $sources[$field] = $prefix . ' · ' . $source;
                        }
                    }
                }
            }
            if ($affected && !in_array($effective['enabled'], ['0', '1'], true)) {
                throw new LocalizedException(__('Choose Yes or No for SMTP routing.'));
            }
            if ($affected && $effective['enabled'] === '1') {
                $selection = ['primary' => $effective['primary']];
                if ($effective['standby'] !== '') {
                    $selection['standby'] = $effective['standby'];
                }
                try {
                    $this->routing->resolve($store, $selection);
                } catch (RouteError $error) {
                    throw new LocalizedException(__('Cannot enable SMTP for %1. %2', $store->getCode(), $error->guidance()));
                } catch (\Throwable) {
                    throw new LocalizedException(__('The route for %1 could not be validated.', $store->getCode()));
                }
            }
            $views[$store->getCode()] = ['sources' => $sources, 'values' => $effective];
        }
        return $views;
    }
}
