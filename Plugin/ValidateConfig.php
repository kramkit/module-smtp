<?php
declare(strict_types=1);

namespace KramKit\Smtp\Plugin;

use KramKit\Smtp\Model\Config\ScopeMap;
use Magento\Config\Console\Command\ConfigSet\ProcessorFacade;
use Magento\Framework\Config\File\ConfigFilePool;
use Magento\Config\Model\Config;
use Magento\Config\Model\Config\Importer;

class ValidateConfig
{
    public function __construct(private readonly ScopeMap $map)
    {
    }

    public function beforeSave(Config $subject): void
    {
        if ($subject->getSection() !== 'kramkit_smtp') {
            return;
        }
        $scope = $subject->getScope() ?: ($subject->getStore() ? 'stores' : ($subject->getWebsite() ? 'websites' : 'default'));
        $code = $subject->getScopeId() ?? $subject->getScopeCode() ?? ($subject->getStore() ?: $subject->getWebsite());
        $this->map->changes($scope, $code, $subject->getGroups()['routing']['fields'] ?? []);
    }

    public function beforeImport(Importer $subject, array $data): void
    {
        $this->map->imports($data);
    }

    public function beforeProcessWithLockTarget(
        ProcessorFacade $subject,
        $path,
        $value,
        $scope,
        $scopeCode,
        $lock,
        $lockTarget = ConfigFilePool::APP_ENV
    ): void {
        if ($lock && str_starts_with((string) $path, 'kramkit_smtp/routing/')) {
            $this->map->changes((string) $scope, $scopeCode, [basename($path) => ['value' => $value]], $lockTarget);
        }
    }
}
