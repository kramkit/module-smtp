<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Smtp;

use KramKit\Smtp\Model\Config\Profile;
use KramKit\Smtp\Model\Oauth\OAuthError;
use KramKit\Smtp\Model\Oauth\Tokens;
use Symfony\Component\Mime\Message;

class Relay
{
    public function __construct(private readonly Tokens $tokens)
    {
    }

    /** A null message is an authentication-only probe. No envelope is created. */
    public function run(#[\SensitiveParameter] Profile $profile, #[\SensitiveParameter] ?Message $message = null): Result
    {
        $session = null;
        try {
            try {
                $access = $profile->oauthKey === null ? null : $this->tokens->access($profile->oauthKey);
            } catch (\Throwable $error) {
                $transient = $error instanceof OAuthError && in_array($error->reason, ['busy', 'provider_unavailable'], true);
                return new Result($transient ? 'temporary_failure' : 'authentication_failed', 'oauth');
            }
            $session = new Session($profile, $access);
            $session->start();
            if ($message === null) {
                return new Result('authenticated', 'ready');
            }
            $session->send($message);
            return new Result('accepted', 'confirmation', 250);
        } catch (\Throwable $exception) {
            return Result::failure($session?->stage() ?? 'configuration', $exception);
        } finally {
            try {
                $session?->stop();
            } catch (\Throwable) {
                // A cleanup failure must never change acceptance or trigger another submission.
            }
        }
    }
}
