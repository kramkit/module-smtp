<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Onboarding;

use KramKit\Smtp\Model\Config\Routing;

class SenderChecks
{
    public const IDENTITIES = ['general', 'sales', 'support', 'custom1', 'custom2'];

    public function __construct(private readonly Routing $routing, private readonly DnsRecords $dns)
    {
    }

    public function inspect(int $store, string $identity, ?string $selector): array
    {
        if (!in_array($identity, self::IDENTITIES, true)
            || ($selector !== null && (strlen($selector) > 128
                || !filter_var($selector, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                || str_ends_with($selector, '.')))
        ) {
            throw new \InvalidArgumentException();
        }
        $from = $this->domain($this->routing->value('trans_email/ident_' . $identity . '/email', $store));
        $envelope = $this->routing->value('system/smtp/set_return_path', $store) === '2'
            ? $this->domain($this->routing->value('system/smtp/return_path_email', $store)) : $from;
        if ($from === null || $envelope === null) {
            return ['identity' => $identity, 'address' => 'invalid', 'dns' => 'skipped'];
        }
        return [
            'identity' => $identity,
            'address' => 'valid',
            'from_domain' => $from,
            'envelope_domain' => $envelope,
            'domain_comparison' => $from === $envelope ? 'exact_match' : 'different',
            'spf' => $this->record($envelope, '/^v=spf1(?: |$)/i'),
            'dmarc' => $this->record('_dmarc.' . $from, '/^v=DMARC1\s*(?:;|$)/i'),
            'dkim' => $selector === null ? 'selector_required' :
                $this->record($selector . '._domainkey.' . $from, '/(?:^|;)\s*p\s*=/i', true),
            'provider_authorization' => 'unverified',
        ];
    }

    private function domain(string $address): ?string
    {
        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $name = strtolower(substr(strrchr($address, '@'), 1));
        return filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) && str_contains($name, '.')
            && !filter_var($name, FILTER_VALIDATE_IP) ? $name : null;
    }

    private function record(string $host, string $pattern, bool $dkim = false): string
    {
        $records = $this->dns->txt($host);
        if ($records === null) {
            return 'resolver_error';
        }
        $matches = array_values(preg_grep($pattern, $records));
        return match (true) {
            !$matches => 'not_observed',
            count($matches) > 1 => 'multiple',
            $dkim && preg_match('/(?:^|;)\s*p\s*=\s*(?:;|$)/i', $matches[0]) === 1 => 'revoked',
            default => 'observed',
        };
    }
}
