<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Config;

use Magento\Framework\Phrase;

/** Only fixed, local remediation text may be presented to operators. */
final class RouteError extends \InvalidArgumentException
{
    public function __construct(public readonly string $role, public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function guidance(): Phrase
    {
        $action = match ($this->reason) {
            'mixed_credentials' => __('Use either an OAuth application or an SMTP password for a profile.'),
            'oauth_configuration' => __('Review the OAuth client, account, tenant and fixed server settings.'),
            'missing_profile' => __('Select a deployed profile and save the configuration.'),
            'store_denied' => __('Check the profile name and its list of allowed store codes.'),
            'missing_secret' => __('Make the username and password available to this PHP process.'),
            'duplicate_endpoint' => __('Choose a different host or port from the primary relay.'),
            default => __('Check host, port, TLS mode, authentication and timeout in the deployment profile.'),
        };
        return __('%1 — %2', $this->role === 'primary' ? __('Primary') : __('Standby'), $action);
    }
}
