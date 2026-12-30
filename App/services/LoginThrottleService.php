<?php

declare(strict_types=1);

namespace App\Services;

/** Politique de limitation persistante combinant l'adresse de compte et l'IP cliente. */
final class LoginThrottleService
{
    private const WINDOW_SECONDS = 600;
    private const THROTTLE_THRESHOLD = 5;
    private const BASE_DELAY_SECONDS = 30;
    private const MAX_DELAY_SECONDS = 900;

    public function __construct(private readonly ?AuthRateLimiter $limiter)
    {
    }

    public function status(string $email, string $ip): array
    {
        if ($this->limiter === null) return $this->unavailable();
        $state = $this->limiter->status($this->identities($email, $ip), self::WINDOW_SECONDS, self::THROTTLE_THRESHOLD, self::BASE_DELAY_SECONDS, self::MAX_DELAY_SECONDS);
        if (!$state['available']) return $this->unavailable();
        return $state + ['showHelp' => $state['count'] >= 3];
    }

    public function recordFailure(string $email, string $ip): array
    {
        if ($this->limiter === null) return $this->unavailable();
        $state = $this->limiter->recordFailure($this->identities($email, $ip), self::WINDOW_SECONDS, self::THROTTLE_THRESHOLD, self::BASE_DELAY_SECONDS, self::MAX_DELAY_SECONDS);
        if (!$state['available']) return $this->unavailable();
        return $state + ['showHelp' => $state['count'] >= 3];
    }

    /** Une connexion valide efface la portée compte, sans réinitialiser le budget de l'IP partagée. */
    public function clear(string $email): void
    {
        $this->limiter?->clear([['scope' => 'login-account', 'subject' => $this->normalizeEmail($email)]]);
    }

    private function identities(string $email, string $ip): array
    {
        $normalizedEmail = $this->normalizeEmail($email);
        $normalizedIp = filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : 'unknown';
        return [
            ['scope' => 'login-account', 'subject' => $normalizedEmail !== '' ? $normalizedEmail : '[invalid-email]'],
            ['scope' => 'login-ip', 'subject' => $normalizedIp],
        ];
    }

    private function normalizeEmail(string $email): string
    {
        $email = strtolower(trim($email));
        return strlen($email) <= 254 ? $email : '[invalid-email]';
    }

    private function unavailable(): array
    {
        return ['available' => false, 'blocked' => true, 'retryAfter' => 0, 'count' => 0, 'showHelp' => false];
    }
}
