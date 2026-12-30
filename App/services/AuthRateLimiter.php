<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/** Compteur partagé entre workers PHP pour les tentatives d'authentification. */
final class AuthRateLimiter
{
    /** La production exige une clé HMAC imprévisible; les environnements de développement gardent le repli pseudonyme. */
    public static function configurationIsSafe(string $environment, string $key): bool
    {
        return strtolower(trim($environment)) !== 'production' || strlen($key) >= 32;
    }

    public function __construct(
        private readonly PDO $database,
        private readonly string $key = '',
        private readonly ?DateTimeImmutable $now = null,
    ) {
    }

    /** Retourne un blocage commun aux portées compte/IP, sans révéler laquelle a déclenché. */
    public function status(array $identities, int $windowSeconds, int $threshold, int $baseDelaySeconds, int $maxDelaySeconds): array
    {
        try {
            $retryAfter = 0;
            $count = 0;
            foreach ($this->normalizeIdentities($identities) as [$scope, $subjectHash]) {
                $statement = $this->database->prepare(
                    'SELECT failure_count, window_started_at, blocked_until FROM auth_rate_limit WHERE scope = ? AND subject_hash = ? LIMIT 1',
                );
                $statement->execute([$scope, $subjectHash]);
                $row = $statement->fetch();
                if (!is_array($row)) continue;
                if ($this->parseTimestamp((string) $row['window_started_at']) > $this->timestamp() - $windowSeconds) {
                    $count = max($count, (int) $row['failure_count']);
                }
                $retryAfter = max($retryAfter, $this->secondsRemaining($row['blocked_until'] ?? null));
            }
            return ['available' => true, 'blocked' => $retryAfter > 0, 'retryAfter' => $retryAfter, 'count' => $count];
        } catch (Throwable) {
            return ['available' => false, 'blocked' => true, 'retryAfter' => 0, 'count' => 0];
        }
    }

    /** Enregistre un échec sous verrou, avec fenêtre glissante et délai exponentiel plafonné. */
    public function recordFailure(array $identities, int $windowSeconds, int $threshold, int $baseDelaySeconds, int $maxDelaySeconds): array
    {
        $now = $this->timestamp();
        $this->database->beginTransaction();
        try {
            $count = 0;
            $retryAfter = 0;
            foreach ($this->normalizeIdentities($identities) as [$scope, $subjectHash]) {
                $this->ensureRow($scope, $subjectHash, $now);
                $select = $this->database->prepare(
                    'SELECT failure_count, window_started_at, blocked_until FROM auth_rate_limit WHERE scope = ? AND subject_hash = ? FOR UPDATE',
                );
                $select->execute([$scope, $subjectHash]);
                $row = $select->fetch();
                if (!is_array($row)) throw new \RuntimeException('Rate-limit bucket unavailable.');

                $windowStart = $this->parseTimestamp((string) $row['window_started_at']);
                $failures = $windowStart <= $now - $windowSeconds ? 0 : (int) $row['failure_count'];
                $windowStart = $windowStart <= $now - $windowSeconds ? $now : $windowStart;
                $failures++;
                $delay = $failures < $threshold
                    ? 0
                    : min($maxDelaySeconds, $baseDelaySeconds * (2 ** min(20, $failures - $threshold)));
                $blockedUntil = max($this->parseNullableTimestamp($row['blocked_until'] ?? null), $delay > 0 ? $now + $delay : 0);
                $expiresAt = $now + $windowSeconds + $maxDelaySeconds + 60;

                $update = $this->database->prepare(
                    'UPDATE auth_rate_limit SET failure_count = ?, window_started_at = ?, blocked_until = ?, expires_at = ? WHERE scope = ? AND subject_hash = ?',
                );
                $update->execute([
                    $failures,
                    $this->formatTimestamp($windowStart),
                    $blockedUntil > $now ? $this->formatTimestamp($blockedUntil) : null,
                    $this->formatTimestamp($expiresAt),
                    $scope,
                    $subjectHash,
                ]);
                $count = max($count, $failures);
                $retryAfter = max($retryAfter, max(0, $blockedUntil - $now));
            }

            $this->database->commit();
            $this->opportunisticCleanup();
            return ['available' => true, 'blocked' => $retryAfter > 0, 'retryAfter' => $retryAfter, 'count' => $count];
        } catch (Throwable) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            return ['available' => false, 'blocked' => true, 'retryAfter' => 0, 'count' => 0];
        }
    }

    /** Réserve une demande de reset atomiquement pour empêcher le contournement par requêtes simultanées. */
    public function allowRequest(array $identities, int $windowSeconds, int $threshold, int $baseDelaySeconds, int $maxDelaySeconds, int $minimumIntervalSeconds = 0): array
    {
        $minimumIntervalSeconds = max(0, min(86400, $minimumIntervalSeconds));
        $now = $this->timestamp();
        $this->database->beginTransaction();
        try {
            $rows = [];
            foreach ($this->normalizeIdentities($identities) as [$scope, $subjectHash]) {
                $this->ensureRow($scope, $subjectHash, $now);
                $select = $this->database->prepare(
                    'SELECT failure_count, window_started_at, blocked_until FROM auth_rate_limit WHERE scope = ? AND subject_hash = ? FOR UPDATE',
                );
                $select->execute([$scope, $subjectHash]);
                $row = $select->fetch();
                if (!is_array($row)) throw new \RuntimeException('Rate-limit bucket unavailable.');
                $retryAfter = $this->parseNullableTimestamp($row['blocked_until'] ?? null) - $now;
                if ($retryAfter > 0) {
                    $this->database->commit();
                    return ['available' => true, 'allowed' => false, 'retryAfter' => $retryAfter];
                }
                $rows[] = [$scope, $subjectHash, $row];
            }

            foreach ($rows as [$scope, $subjectHash, $row]) {
                $windowStart = $this->parseTimestamp((string) $row['window_started_at']);
                $failures = $windowStart <= $now - $windowSeconds ? 0 : (int) $row['failure_count'];
                $windowStart = $windowStart <= $now - $windowSeconds ? $now : $windowStart;
                $failures++;
                $delay = $failures < $threshold
                    ? 0
                    : min($maxDelaySeconds, $baseDelaySeconds * (2 ** min(20, $failures - $threshold)));
                $blockedUntil = max(
                    $minimumIntervalSeconds > 0 ? $now + $minimumIntervalSeconds : 0,
                    $delay > 0 ? $now + $delay : 0,
                );
                $update = $this->database->prepare(
                    'UPDATE auth_rate_limit SET failure_count = ?, window_started_at = ?, blocked_until = ?, expires_at = ? WHERE scope = ? AND subject_hash = ?',
                );
                $update->execute([
                    $failures,
                    $this->formatTimestamp($windowStart),
                    $blockedUntil > $now ? $this->formatTimestamp($blockedUntil) : null,
                    $this->formatTimestamp($now + $windowSeconds + $maxDelaySeconds + 60),
                    $scope,
                    $subjectHash,
                ]);
            }

            $this->database->commit();
            $this->opportunisticCleanup();
            return ['available' => true, 'allowed' => true, 'retryAfter' => 0];
        } catch (Throwable) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            return ['available' => false, 'allowed' => false, 'retryAfter' => 0];
        }
    }

    /** Efface seulement les portées demandées; l'IP reste chaude après une connexion valide. */
    public function clear(array $identities): void
    {
        $delete = $this->database->prepare('DELETE FROM auth_rate_limit WHERE scope = ? AND subject_hash = ?');
        foreach ($this->normalizeIdentities($identities) as [$scope, $subjectHash]) {
            $delete->execute([$scope, $subjectHash]);
        }
    }

    private function normalizeIdentities(array $identities): array
    {
        $normalized = [];
        foreach ($identities as $identity) {
            if (!is_array($identity) || !is_string($identity['scope'] ?? null) || !is_string($identity['subject'] ?? null)) continue;
            $scope = strtolower(trim($identity['scope']));
            $subject = trim($identity['subject']);
            if ($scope === '' || $subject === '' || strlen($scope) > 32 || strlen($subject) > 512) continue;
            $material = $scope . "\0" . $subject;
            $hash = $this->key !== '' ? hash_hmac('sha256', $material, $this->key) : hash('sha256', $material);
            $normalized[$scope . ':' . $hash] = [$scope, $hash];
        }
        ksort($normalized, SORT_STRING);
        return array_values($normalized);
    }

    private function ensureRow(string $scope, string $hash, int $now): void
    {
        $insert = $this->database->prepare(
            'INSERT IGNORE INTO auth_rate_limit (scope, subject_hash, failure_count, window_started_at, blocked_until, expires_at) VALUES (?, ?, 0, ?, NULL, ?)',
        );
        $insert->execute([$scope, $hash, $this->formatTimestamp($now), $this->formatTimestamp($now + 86400)]);
    }

    private function opportunisticCleanup(): void
    {
        if (random_int(1, 100) !== 1) return;
        $this->database->exec('DELETE FROM auth_rate_limit WHERE expires_at < UTC_TIMESTAMP() LIMIT 100');
    }

    private function timestamp(): int
    {
        return ($this->now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->getTimestamp();
    }

    private function secondsRemaining(mixed $value): int
    {
        return max(0, $this->parseNullableTimestamp($value) - $this->timestamp());
    }

    private function parseNullableTimestamp(mixed $value): int
    {
        if (!is_string($value) || $value === '') return 0;
        return $this->parseTimestamp($value);
    }

    private function parseTimestamp(string $value): int
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp();
    }

    private function formatTimestamp(int $value): string
    {
        return gmdate('Y-m-d H:i:s', $value);
    }
}
