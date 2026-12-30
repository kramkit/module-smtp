<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Guard;

use KramKit\Smtp\Model\Config\Profile;
use KramKit\Smtp\Model\Config\Profiles;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\MailException;
use Symfony\Component\Mime\Email;

/** Environment isolation is owned by the deployment, outside the restorable database. */
class Environment
{
    public function __construct(private readonly DeploymentConfig $deployment, private readonly Profiles $profiles)
    {
    }

    public function mode(): string
    {
        $policy = $this->deployment->get('kramkit_smtp/policy', 'live');
        if (getenv('MAGENTO_CLOUD_ENVIRONMENT') !== false
            && $this->deployment->get('kramkit_smtp/cloud_egress') !== true && $policy === 'live') {
            return 'cloud';
        }
        return in_array($policy, ['live', 'sink'], true) ? $policy : 'block';
    }

    public function sinkProfile(string $store): Profile
    {
        $key = (string) $this->deployment->get('kramkit_smtp/sink_profile', '');
        if (!preg_match('/^[a-z][a-z0-9_-]{0,47}$/D', $key)
            || !is_array($this->deployment->get('kramkit_smtp/profiles/' . $key))
        ) {
            throw new MailException(__('Define a deployment SMTP profile for the test sink.'));
        }
        return $this->profiles->get($key, $store);
    }

    public function sinkMessage(string $reference): Email
    {
        $from = $this->address('sink_sender');
        $to = $this->address('sink_recipient');
        // Rebuilding avoids leaking Bcc, links, attachments, provider metadata or customer content.
        return (new Email())->from($from)->to($to)->subject((string) __('Isolated store mail check'))
            ->text((string) __('Customer delivery was suppressed. Reference %1.', $reference));
    }

    public function address(string $name): string
    {
        $address = $this->deployment->get('kramkit_smtp/' . $name);
        if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_EMAIL)
            || preg_match('/[\x00-\x1f\x7f]/', $address)
        ) {
            throw new MailException(__('Configure a valid deployment test address.'));
        }
        return $address;
    }
}
