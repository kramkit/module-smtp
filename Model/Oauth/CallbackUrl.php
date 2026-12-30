<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Oauth;

use Magento\Backend\Model\UrlFactory;
use Magento\Framework\HTTP\PhpEnvironment\Request;

class CallbackUrl
{
    public function __construct(private readonly UrlFactory $urls)
    {
    }

    public function get(): string
    {
        $url = $this->urls->create()->getUrl('kramkit_smtp/oauth/callback', [
            '_secure' => true,
            '_nosecret' => true,
            '_nosid' => true,
        ]);
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? null) !== 'https'
            || !isset($parts['host'], $parts['path']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || !str_ends_with($parts['path'], '/kramkit_smtp/oauth/callback/')
        ) {
            throw new OAuthError('redirect');
        }
        return $url;
    }

    public function matches(Request $request): bool
    {
        $target = parse_url($this->get());
        $incoming = parse_url($request->getScheme() . '://' . $request->getHttpHost(false));
        $path = explode('?', $request->getRequestUri(), 2)[0];
        return $incoming !== false && ($incoming['scheme'] ?? null) === 'https'
            && strcasecmp($incoming['host'] ?? '', $target['host']) === 0
            && ($incoming['port'] ?? 443) === ($target['port'] ?? 443)
            && !isset($incoming['user']) && !isset($incoming['pass']) && !isset($incoming['path'])
            && !isset($incoming['query']) && !isset($incoming['fragment'])
            && $path === $target['path'];
    }
}
