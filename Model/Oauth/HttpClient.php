<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Oauth;

class HttpClient
{
    /** @return array{int, string} HTTP status and response body. */
    public function post(string $url, #[\SensitiveParameter] array $form): array
    {
        try {
            $handle = curl_init();
            if ($handle === false) {
                throw new OAuthError('provider_unavailable');
            }
            $body = '';
            $protocol = defined('CURLOPT_PROTOCOLS_STR')
                ? [constant('CURLOPT_PROTOCOLS_STR') => 'HTTPS']
                : [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
            if (!curl_setopt_array($handle, [
                CURLOPT_URL => $url,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                CURLOPT_PROXY => '',
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/x-www-form-urlencoded',
                    'Accept: application/json',
                ],
                CURLOPT_POSTFIELDS => http_build_query($form, '', '&', PHP_QUERY_RFC3986),
                CURLOPT_WRITEFUNCTION => static function ($handle, #[\SensitiveParameter] string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 65536) {
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ] + $protocol) || curl_exec($handle) === false) {
                throw new OAuthError('provider_unavailable');
            }
            return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $body];
        } catch (\Throwable) {
            throw new OAuthError('provider_unavailable');
        }
    }
}
