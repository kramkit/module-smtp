<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Onboarding;

use Magento\Framework\App\DeploymentConfig;
use KramKit\Smtp\Model\OperatorError;

class Recipes
{
    public function __construct(private readonly DeploymentConfig $deployment)
    {
    }

    public function all(): array
    {
        $choices = [
            'postmark' => ['Postmark', 'smtp.postmarkapp.com', __('Use the SMTP token access key and secret for a transactional stream.')],
            'sendgrid' => ['SendGrid', 'smtp.sendgrid.net', __('Use the literal username apikey and a restricted mail-send API key.')],
            'mailgun' => ['Mailgun US', 'smtp.mailgun.org', __('Use domain-specific SMTP credentials from this region.')],
            'mailgun_eu' => ['Mailgun EU', 'smtp.eu.mailgun.org', __('Use domain-specific SMTP credentials from this region.')],
            'mailgun_au' => ['Mailgun AU', 'smtp.au.mailgun.org', __('Use domain-specific SMTP credentials from this region.')],
            'brevo' => ['Brevo', 'smtp-relay.brevo.com', __('Use the SMTP login and an SMTP key from the provider console.')],
            'mailjet' => ['Mailjet', 'in-v3.mailjet.com', __('Use the API key as username and secret key as password.')],
        ];
        foreach (['us-east-1', 'us-east-2', 'us-west-2', 'eu-west-1', 'eu-west-2', 'eu-central-1', 'ap-southeast-1',
                  'ap-southeast-2', 'ap-northeast-1', 'ca-central-1'] as $region) {
            $choices['ses_' . $region] = [
                'Amazon SES ' . $region, 'email-smtp.' . $region . '.amazonaws.com',
                __('Use regional SMTP credentials. Verify the sender and sandbox restrictions in this region.'),
            ];
        }
        $choices['custom'] = [__('Custom relay'), '', __('Choose an exact host authorized in kramkit_smtp/custom_hosts in env.php.')];
        return $choices;
    }

    public function customHosts(): array
    {
        return array_values(array_filter((array) $this->deployment->get('kramkit_smtp/custom_hosts', []),
            static fn ($host) => is_string($host) && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)));
    }

    public function validate(array $settings): void
    {
        $recipe = $this->all()[$settings['recipe']] ?? null;
        $custom = $settings['recipe'] === 'custom';
        if (!$recipe || ($custom ? !in_array($settings['host'], $this->customHosts(), true)
                : $settings['host'] !== $recipe[1])
            || !in_array([$settings['port'], $settings['security']], $custom
                ? [[465, 'implicit'], [587, 'starttls'], [2525, 'starttls']] : [[587, 'starttls']], true)
            || !in_array($settings['auth'], ['plain', 'login'], true)
            || ($settings['recipe'] === 'sendgrid' && $settings['username'] !== 'apikey')
        ) {
            throw new OperatorError(__('Check the recipe, approved host, port and authentication method.'));
        }
    }
}
