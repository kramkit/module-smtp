<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Oauth;

use Magento\Framework\Stdlib\DateTime\DateTime;

abstract class Provider
{
    public function __construct(protected readonly HttpClient $http, private readonly DateTime $clock)
    {
    }

    abstract protected function endpoint(Account $account, string $operation): string;

    abstract protected function mailScope(): string;

    abstract protected function scopes(): array;

    abstract protected function issueParameters(): array;

    abstract protected function validIdentity(Account $account, array $claims): bool;

    protected function tokenParameters(bool $refresh): array
    {
        return [];
    }

    public function authorizationUrl(
        Account $account,
        string $redirect,
        #[\SensitiveParameter] string $state,
        #[\SensitiveParameter] string $nonce,
        #[\SensitiveParameter] string $verifier
    ): string {
        return $this->endpoint($account, 'authorize') . '?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $account->clientId,
            'redirect_uri' => $redirect,
            'scope' => implode(' ', $this->scopes()),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::encode(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ] + $this->issueParameters(), '', '&', PHP_QUERY_RFC3986);
    }

    public function exchange(
        Account $account,
        string $redirect,
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] string $verifier,
        #[\SensitiveParameter] string $nonce
    ): Grant {
        $startedAt = $this->clock->gmtTimestamp();
        $data = $this->tokenRequest($account, [
            'grant_type' => 'authorization_code',
            'redirect_uri' => $redirect,
            'code' => $code,
            'code_verifier' => $verifier,
        ]);
        $grant = $this->parseGrant($data, $startedAt);
        $this->validateIdentity($account, $data['id_token'] ?? null, $nonce, $grant->access);
        return $grant;
    }

    public function refresh(Account $account, #[\SensitiveParameter] string $refresh): Grant
    {
        $startedAt = $this->clock->gmtTimestamp();
        $data = $this->tokenRequest($account, [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
        ]);
        return $this->parseGrant($data, $startedAt, $refresh);
    }

    /** Return true when the provider confirmed revocation. */
    public function revoke(#[\SensitiveParameter] string $refresh): bool
    {
        return false;
    }

    private function tokenRequest(Account $account, #[\SensitiveParameter] array $form): array
    {
        [$status, $body] = $this->http->post($this->endpoint($account, 'token'), $form + [
            'client_id' => $account->clientId,
            'client_secret' => $account->clientSecret,
        ] + $this->tokenParameters($form['grant_type'] === 'refresh_token'));
        $data = json_decode($body, true, 8);
        if ($status === 200 && is_array($data) && !array_key_exists('error', $data)) {
            return $data;
        }
        $reason = 'provider_unavailable';
        if (in_array($status, [400, 401, 403], true)) {
            $reason = match ($data['error'] ?? null) {
                'invalid_grant', 'interaction_required', 'consent_required', 'access_denied' => 'reauthorize',
                'invalid_client', 'unauthorized_client', 'invalid_scope' => 'provider_configuration',
                default => $reason,
            };
        }
        throw new OAuthError($reason);
    }

    private function parseGrant(
        #[\SensitiveParameter] array $data,
        int $startedAt,
        #[\SensitiveParameter] ?string $previousRefresh = null
    ): Grant {
        $access = $data['access_token'] ?? null;
        $refresh = array_key_exists('refresh_token', $data) ? $data['refresh_token'] : $previousRefresh;
        $type = $data['token_type'] ?? null;
        $lifetime = $data['expires_in'] ?? null;
        if (!self::validToken($access) || !is_string($type) || strcasecmp($type, 'Bearer') !== 0
            || (!is_int($lifetime) && !is_string($lifetime)) || !preg_match('/^[1-9][0-9]{0,5}$/D', (string) $lifetime)
            || (int) $lifetime <= $this->clock->gmtTimestamp() - $startedAt
        ) {
            throw new OAuthError('provider_unavailable');
        }
        if ($refresh === null && $previousRefresh === null) {
            throw new OAuthError('missing_refresh');
        }
        if (!self::validToken($refresh)) {
            throw new OAuthError('provider_unavailable');
        }
        if (array_key_exists('scope', $data)
            && (!is_string($data['scope'])
                || !in_array($this->mailScope(), array_map('rawurldecode', explode(' ', $data['scope'])), true))
        ) {
            throw new OAuthError('reauthorize');
        }
        return new Grant($access, $refresh, $startedAt + (int) $lifetime);
    }

    private function validateIdentity(
        Account $account,
        #[\SensitiveParameter] mixed $identity,
        #[\SensitiveParameter] string $nonce,
        #[\SensitiveParameter] string $access
    ): void {
        // OIDC Core 3.1.3.7 allows direct TLS server validation for an ID token
        // received from the fixed, authenticated token endpoint in the code flow.
        if (!is_string($identity) || !preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*$/D', $identity)) {
            throw new OAuthError('identity');
        }
        [$header, $payload, $signature] = explode('.', $identity);
        $header = self::decode($header);
        $claims = self::decode($payload);
        $now = $this->clock->gmtTimestamp();
        $expires = $claims['exp'] ?? null;
        $issued = $claims['iat'] ?? null;
        $notBefore = $claims['nbf'] ?? $issued;
        $audience = $claims['aud'] ?? null;
        $authorizedParty = $claims['azp'] ?? $account->clientId;
        $tokenNonce = $claims['nonce'] ?? null;
        $subject = $claims['sub'] ?? null;
        $expectedHash = self::encode(substr(hash('sha256', $access, true), 0, 16));
        $accessHash = $claims['at_hash'] ?? $expectedHash;
        $algorithm = $header['alg'] ?? null;
        $validAlgorithm = ($algorithm === 'RS256' && $signature !== '')
            || ($account->provider === 'microsoft' && $algorithm === 'none' && $signature === '');

        if (!$validAlgorithm
            || ($audience !== $account->clientId && $audience !== [$account->clientId])
            || $authorizedParty !== $account->clientId
            || !is_string($tokenNonce) || !hash_equals($nonce, $tokenNonce)
            || !is_string($subject) || $subject === ''
            || !is_int($expires) || $expires <= $now
            || !is_int($issued) || $issued < $now - 600 || $issued > $now + 60
            || !is_int($notBefore) || $notBefore > $now + 60
            || !is_string($accessHash) || !hash_equals($expectedHash, $accessHash)
            || !$this->validIdentity($account, $claims)
        ) {
            throw new OAuthError('identity');
        }
    }

    private static function decode(#[\SensitiveParameter] string $encoded): array
    {
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        $value = $decoded === false ? null : json_decode($decoded, true, 8);
        if (!is_array($value)) {
            throw new OAuthError('identity');
        }
        return $value;
    }

    private static function encode(#[\SensitiveParameter] string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function validToken(#[\SensitiveParameter] mixed $token): bool
    {
        return is_string($token) && strlen($token) <= 16384 && preg_match('/^[!-~]+$/D', $token) === 1;
    }
}
