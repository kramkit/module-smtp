<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Onboarding;

class DnsRecords
{
    /** @return list<string>|null A resolver failure is distinct from an empty answer. */
    public function txt(string $host): ?array
    {
        if (strlen($host) > 253 || !function_exists('dns_get_record')) {
            return null;
        }
        try {
            $rows = @dns_get_record($host . '.', DNS_TXT);
            return is_array($rows) ? array_column($rows, 'txt') : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
