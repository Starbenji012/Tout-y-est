<?php
declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use OTPHP\InternalClock;
use OTPHP\TOTP;
use PDO;
use Throwable;

/** Persistence and protocol boundary for the administrative second factor. */
final class AdminTotpService
{
    private const PERIOD = 30;
    private const DIGEST = 'sha1';
    private const DIGITS = 6;
    private const SECRET_SIZE_BYTES = 20;
    private const PENDING_SECONDS = 600;
    private const RATE_WINDOW = 600;
    private const RATE_THRESHOLD = 5;
    private const RATE_BASE_DELAY = 30;
    private const RATE_MAX_DELAY = 900;

    private readonly ?string $encryptionKey;

    public function __construct(
        private readonly PDO $database,
        private readonly ?AuthRateLimiter $limiter,
        string $keyBase64,
        private readonly ?AdminActivityLogger $activity = null,
        private readonly ?DateTimeImmutable $now = null,
    ) {
        $key = base64_decode($keyBase64, true);
        $this->encryptionKey = extension_loaded('openssl') && is_string($key) && strlen($key) === 32 ? $key : null;
    }

    public function isReady(): bool
    {
        return $this->encryptionKey !== null && $this->limiter !== null && extension_loaded('iconv')
            && class_exists(\XMLWriter::class) && class_exists(TOTP::class) && class_exists(Writer::class);
    }

    public function status(int $userId): array
    {
        $this->assertReady();
        $query = $this->database->prepare('SELECT enabled_at, pending_expires_at, pending_reason, factor_version FROM admin_totp WHERE id_utilisateur=?');
        $query->execute([$userId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return [
            'enabled' => is_array($row) && $row['enabled_at'] !== null,
            'pending' => is_array($row) && $row['pending_reason'] !== null && $this->timestamp($row['pending_expires_at']) > $this->nowTimestamp(),
            'reason' => is_array($row) ? $row['pending_reason'] : null,
            'version' => is_array($row) ? (int) $row['factor_version'] : 1,
            'recovery_count' => $this->recoveryCount($userId),
        ];
    }

    /** Begins a password-confirmed enrollment or rotation; secret is returned only for this response. */
    public function beginSetup(int $userId, string $reason): array
    {
        $this->assertReady();
        if (!in_array($reason, ['initial', 'rotation'], true)) throw new DomainException('Opération TOTP invalide.', 422);
        $this->database->beginTransaction();
        try {
            $account = $this->account($userId, true);
            if (!$account || !AdminAccessService::isAdministrativeRole((string) $account['role']) || strtolower((string) $account['statut']) !== 'actif' || $account['admin_access_suspended_at'] !== null) throw new DomainException('Accès administrateur indisponible.', 403);
            $existing = $this->lockedState($userId);
            if ($reason === 'initial' && $existing !== null && $existing['enabled_at'] !== null) throw new DomainException('La double authentification est déjà activée.', 409);
            if ($reason === 'rotation' && ($existing === null || $existing['enabled_at'] === null)) throw new DomainException('Aucun authentificateur actif à remplacer.', 409);
            // 160 bits is the interoperable authenticator-app key size; a shorter URI also scans reliably.
            $secret = TOTP::generate(new InternalClock(), self::SECRET_SIZE_BYTES)->getSecret();
            $cipher = $this->encrypt($userId, $secret);
            $expires = gmdate('Y-m-d H:i:s', $this->nowTimestamp() + self::PENDING_SECONDS);
            $save = $this->database->prepare(
                'INSERT INTO admin_totp (id_utilisateur,pending_secret_cipher,pending_expires_at,pending_reason) VALUES (?,?,?,?)
                 ON DUPLICATE KEY UPDATE pending_secret_cipher=VALUES(pending_secret_cipher),pending_expires_at=VALUES(pending_expires_at),pending_reason=VALUES(pending_reason)',
            );
            $save->execute([$userId, $cipher, $expires, $reason]);
            $this->database->commit();
            return $this->provisioning($secret, (string) $account['email']);
        } catch (Throwable $error) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            throw $error;
        }
    }

    public function pendingSetup(int $userId): ?array
    {
        $this->assertReady();
        $query = $this->database->prepare('SELECT pending_secret_cipher,pending_expires_at,pending_reason FROM admin_totp WHERE id_utilisateur=?');
        $query->execute([$userId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['pending_secret_cipher'] === null || $this->timestamp($row['pending_expires_at']) <= $this->nowTimestamp()) return null;
        $account = $this->account($userId);
        if (!$account) return null;
        $secret = $this->decrypt($userId, (string) $row['pending_secret_cipher']);
        return $this->provisioning($secret, (string) $account['email']) + ['reason' => $row['pending_reason']];
    }

    /** First valid TOTP activates the secret and creates ten hashed recovery codes atomically. */
    public function completeSetup(int $userId, string $code, string $ip, int $actorId, string $actorRole, string $setupFingerprint): array
    {
        $this->assertReady();
        $limit = $this->limiter->status($this->rateIdentities($userId, $ip), self::RATE_WINDOW, self::RATE_THRESHOLD, self::RATE_BASE_DELAY, self::RATE_MAX_DELAY);
        if (!$limit['available']) throw new DomainException('Vérification temporairement indisponible.', 503);
        if ($limit['blocked']) throw new DomainException('Trop de tentatives. Patientez avant de réessayer.', 429);
        $this->database->beginTransaction();
        try {
            $state = $this->lockedState($userId);
            if (!$state || !$state['pending_secret_cipher'] || $this->timestamp($state['pending_expires_at']) <= $this->nowTimestamp()) throw new DomainException('La configuration a expiré. Recommencez la confirmation.', 410);
            $secret = $this->decrypt($userId, (string) $state['pending_secret_cipher']);
            if (preg_match('/^[a-f0-9]{64}$/D', $setupFingerprint) !== 1 || !hash_equals(hash('sha256', $secret), $setupFingerprint)) {
                throw new DomainException('Cette configuration a été remplacée. Rechargez la page ou recommencez la configuration.', 409);
            }
            $step = $this->matchingStep($secret, $code);
            if ($step === null) throw new DomainException('Code invalide ou expiré. Vérifiez les six chiffres et l’heure de votre téléphone, puis réessayez.', 422);
            $update = $this->database->prepare('UPDATE admin_totp SET secret_cipher=pending_secret_cipher,pending_secret_cipher=NULL,pending_expires_at=NULL,pending_reason=NULL,enabled_at=UTC_TIMESTAMP(),last_used_timestep=?,factor_version=factor_version+1 WHERE id_utilisateur=?');
            $update->execute([$step, $userId]);
            $this->database->prepare('DELETE FROM admin_totp_recovery_code WHERE id_utilisateur=?')->execute([$userId]);
            $codes = $this->insertRecoveryCodes($userId);
            $this->recordInTransaction($actorId, $actorRole, $state['enabled_at'] === null ? 'admin_totp_enabled' : 'admin_totp_changed', $userId, 'Second facteur administratif configuré.');
            $this->database->commit();
            $this->limiter->clear($this->rateIdentities($userId, $ip));
            return $codes;
        } catch (Throwable $error) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            if ($error instanceof DomainException && $error->getCode() === 422) {
                $this->recordDeduplicated($actorId, $actorRole, 'admin_totp_setup_failed', $userId, 'Échec de confirmation de la configuration TOTP.', 'failure');
                $failed = $this->limiter->recordFailure($this->rateIdentities($userId, $ip), self::RATE_WINDOW, self::RATE_THRESHOLD, self::RATE_BASE_DELAY, self::RATE_MAX_DELAY);
                if (!$failed['available']) throw new DomainException('Vérification temporairement indisponible.', 503);
                if ($failed['blocked']) {
                    $this->recordDeduplicated($actorId, $actorRole, 'admin_totp_setup_blocked', $userId, 'Tentatives de configuration TOTP temporairement limitées.', 'refused');
                    throw new DomainException('Trop de tentatives. Patientez avant de réessayer.', 429);
                }
            }
            throw $error;
        }
    }

    /** Atomically consumes a TOTP timestep or exactly one recovery hash. */
    public function verifyAndConsume(int $userId, string $code, string $ip, int $actorId, string $actorRole): array
    {
        $this->assertReady();
        $limit = $this->limiter->status($this->rateIdentities($userId, $ip), self::RATE_WINDOW, self::RATE_THRESHOLD, self::RATE_BASE_DELAY, self::RATE_MAX_DELAY);
        if (!$limit['available']) throw new DomainException('Vérification temporairement indisponible.', 503);
        if ($limit['blocked']) throw new DomainException('Trop de tentatives. Patientez avant de réessayer.', 429);
        try {
            $result = $this->consumeWithinTransaction($userId, $code);
        } catch (Throwable $error) {
            $failed = $this->limiter->recordFailure($this->rateIdentities($userId, $ip), self::RATE_WINDOW, self::RATE_THRESHOLD, self::RATE_BASE_DELAY, self::RATE_MAX_DELAY);
            if (!$failed['available']) throw new DomainException('Vérification temporairement indisponible.', 503);
            if ($error instanceof DomainException && in_array($error->getCode(), [422, 428], true)) {
                $refused = $error->getCode() === 428;
                $this->recordDeduplicated(
                    $actorId,
                    $actorRole,
                    $refused ? 'admin_totp_verification_refused' : 'admin_totp_verification_failed',
                    $userId,
                    $refused ? 'Vérification TOTP refusée : facteur non configuré.' : 'Échec de vérification TOTP : code invalide, expiré ou déjà utilisé.',
                    $refused ? 'refused' : 'failure',
                );
            }
            if ($failed['blocked']) {
                $this->recordDeduplicated($actorId, $actorRole, 'admin_totp_attempts_blocked', $userId, 'Tentatives de vérification TOTP temporairement limitées.', 'refused');
                throw new DomainException('Trop de tentatives. Patientez avant de réessayer.', 429);
            }
            if ($error instanceof DomainException) throw $error;
            throw new DomainException('Code invalide ou déjà utilisé.', 422);
        }
        $this->limiter->clear($this->rateIdentities($userId, $ip));
        if ($result['recovery']) $this->record($actorId, $actorRole, 'admin_totp_recovery_used', $userId, 'Code de récupération utilisé.');
        return $result;
    }

    public function regenerateRecoveryCodes(int $userId, string $code, string $ip, int $actorId, string $actorRole): array
    {
        $this->assertReady();
        $limit = $this->limiter->status($this->rateIdentities($userId, $ip), self::RATE_WINDOW, self::RATE_THRESHOLD, self::RATE_BASE_DELAY, self::RATE_MAX_DELAY);
        if (!$limit['available']) throw new DomainException('Vérification temporairement indisponible.', 503);
        if ($limit['blocked']) throw new DomainException('Trop de tentatives. Patientez avant de réessayer.', 429);
        try {
            $this->consumeWithinTransaction($userId, $code);
        } catch (Throwable $error) {
            $failed = $this->limiter->recordFailure($this->rateIdentities($userId, $ip), self::RATE_WINDOW, self::RATE_THRESHOLD, self::RATE_BASE_DELAY, self::RATE_MAX_DELAY);
            if (!$failed['available']) throw new DomainException('Vérification temporairement indisponible.', 503);
            if ($error instanceof DomainException && in_array($error->getCode(), [422, 428], true)) {
                $refused = $error->getCode() === 428;
                $this->recordDeduplicated(
                    $actorId,
                    $actorRole,
                    $refused ? 'admin_totp_recovery_regeneration_refused' : 'admin_totp_recovery_regeneration_failed',
                    $userId,
                    $refused ? 'Régénération des codes refusée : facteur non configuré.' : 'Échec de vérification pour la régénération des codes de récupération.',
                    $refused ? 'refused' : 'failure',
                );
            }
            if ($failed['blocked']) throw new DomainException('Trop de tentatives. Patientez avant de réessayer.', 429);
            if ($error instanceof DomainException) throw $error;
            throw new DomainException('Code invalide, expiré ou déjà utilisé. Vérifiez l’heure de votre appareil ou utilisez un autre code de récupération.', 422);
        }
        $this->limiter->clear($this->rateIdentities($userId, $ip));
        $this->database->beginTransaction();
        try {
            $this->lockedState($userId);
            $this->database->prepare('DELETE FROM admin_totp_recovery_code WHERE id_utilisateur=?')->execute([$userId]);
            $codes = $this->insertRecoveryCodes($userId);
            $this->recordInTransaction($actorId, $actorRole, 'admin_totp_recovery_regenerated', $userId, 'Codes de récupération renouvelés.');
            $this->database->commit();
            return $codes;
        } catch (Throwable $error) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            throw $error;
        }
    }

    /** Resets a target factor without changing its account role, status or storefront session. */
    public function resetTarget(int $targetId, int $actorId, string $actorRole): void
    {
        $this->assertReady();
        $this->database->beginTransaction();
        try {
            $target = $this->account($targetId, true);
            if (!$target || !AdminAccessService::isAdministrativeRole((string) $target['role'])) throw new DomainException('Compte administrateur introuvable.', 404);
            $this->database->prepare('DELETE FROM admin_totp_recovery_code WHERE id_utilisateur=?')->execute([$targetId]);
            $this->database->prepare('DELETE FROM admin_totp WHERE id_utilisateur=?')->execute([$targetId]);
            $this->database->prepare('UPDATE utilisateur SET admin_access_version=admin_access_version+1 WHERE id_utilisateur=?')->execute([$targetId]);
            $this->recordInTransaction($actorId, $actorRole, 'admin_totp_reset', $targetId, 'Second facteur réinitialisé; un nouvel enrôlement est requis.');
            $this->database->commit();
        } catch (Throwable $error) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            throw $error;
        }
    }

    /** Records a failed or refused reset with a fixed, non-sensitive explanation. */
    public function recordResetOutcome(?array $actor, ?int $targetId, string $outcome): void
    {
        if (!is_array($actor) || (int) ($actor['id'] ?? 0) < 1
            || !AdminAccessService::isAdministrativeRole((string) ($actor['role'] ?? ''))
            || !in_array($outcome, ['refused_permission', 'refused_reauthentication', 'refused_csrf', 'refused_method', 'failed_target', 'failed_operation'], true)) {
            return;
        }
        $refused = str_starts_with($outcome, 'refused_');
        $reason = match ($outcome) {
            'refused_permission' => 'Droits Super Admin requis; aucune réinitialisation effectuée.',
            'refused_reauthentication' => 'Confirmation administrative récente requise; aucune réinitialisation effectuée.',
            'refused_csrf' => 'Protection de formulaire refusée; aucune réinitialisation effectuée.',
            'refused_method' => 'Méthode HTTP refusée; aucune réinitialisation effectuée.',
            'failed_target' => 'Compte administrateur cible invalide; aucune réinitialisation effectuée.',
            default => 'La réinitialisation TOTP n’a pas abouti; aucune modification confirmée.',
        };
        $actorId = (int) $actor['id'];
        $id = is_int($targetId) && $targetId > 0 ? $targetId : $actorId;
        $this->recordDeduplicated(
            $actorId,
            (string) $actor['role'],
            $refused ? 'admin_totp_reset_refused' : 'admin_totp_reset_failed',
            $id,
            $reason,
            $refused ? 'refused' : 'failure',
        );
    }

    public function recoveryCount(int $userId): int
    {
        $query = $this->database->prepare('SELECT COUNT(*) FROM admin_totp_recovery_code WHERE id_utilisateur=? AND used_at IS NULL');
        $query->execute([$userId]);
        return (int) $query->fetchColumn();
    }

    private function consumeWithinTransaction(int $userId, string $code): array
    {
        $this->database->beginTransaction();
        try {
            $state = $this->lockedState($userId);
            if (!$state || !$state['enabled_at'] || !$state['secret_cipher']) throw new DomainException('La double authentification doit être configurée.', 428);
            if (preg_match('/^\d{6}$/D', $code) === 1) {
                $step = $this->matchingStep($this->decrypt($userId, (string) $state['secret_cipher']), $code, $state['last_used_timestep'] === null ? null : (int) $state['last_used_timestep']);
                if ($step !== null) {
                    $update = $this->database->prepare('UPDATE admin_totp SET last_used_timestep=? WHERE id_utilisateur=? AND (last_used_timestep IS NULL OR last_used_timestep<?)');
                    $update->execute([$step, $userId, $step]);
                    if ($update->rowCount() === 1) { $this->database->commit(); return ['recovery' => false, 'step' => $step]; }
                }
            } else {
                $normalized = strtoupper(str_replace('-', '', trim($code)));
                if (preg_match('/^[A-F0-9]{20}$/D', $normalized) === 1) {
                    $select = $this->database->prepare('SELECT id_recovery_code FROM admin_totp_recovery_code WHERE id_utilisateur=? AND code_hash=? AND used_at IS NULL FOR UPDATE');
                    $select->execute([$userId, $this->recoveryHash($normalized)]);
                    $recoveryId = $select->fetchColumn();
                    if ($recoveryId !== false) {
                        $use = $this->database->prepare('UPDATE admin_totp_recovery_code SET used_at=UTC_TIMESTAMP() WHERE id_recovery_code=? AND used_at IS NULL');
                        $use->execute([(int) $recoveryId]);
                        if ($use->rowCount() === 1) { $this->database->commit(); return ['recovery' => true, 'step' => null]; }
                    }
                }
            }
            throw new DomainException('Code invalide, expiré ou déjà utilisé.', 422);
        } catch (Throwable $error) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            throw $error;
        }
    }

    private function matchingStep(string $secret, string $code, ?int $lastUsedStep = null): ?int
    {
        if (preg_match('/^\d{6}$/D', $code) !== 1) return null;
        $totp = TOTP::create($secret, self::PERIOD, self::DIGEST, self::DIGITS, 0, new InternalClock());
        $current = intdiv($this->nowTimestamp(), self::PERIOD);
        $matches = [];
        foreach ([$current - 1, $current, $current + 1] as $candidate) {
            if ($candidate >= 0 && ($lastUsedStep === null || $candidate > $lastUsedStep) && $totp->verify($code, $candidate * self::PERIOD, 0)) $matches[] = $candidate;
        }
        return $matches === [] ? null : max($matches);
    }

    private function provisioning(string $secret, string $email): array
    {
        $totp = TOTP::create($secret, self::PERIOD, self::DIGEST, self::DIGITS, 0, new InternalClock())->withIssuer('Tout y est')->withLabel($email);
        $renderer = new ImageRenderer(new RendererStyle(240, 8), new SvgImageBackEnd());
        $qr = (new Writer($renderer))->writeString($totp->getProvisioningUri());
        return [
            'secret' => $secret,
            'uri' => $totp->getProvisioningUri(),
            'qr_svg' => $qr,
            // Session-only binding prevents a stale enrollment page from verifying a replacement secret.
            'fingerprint' => hash('sha256', $secret),
        ];
    }

    private function insertRecoveryCodes(int $userId): array
    {
        $codes = [];
        $insert = $this->database->prepare('INSERT INTO admin_totp_recovery_code (id_utilisateur,code_hash) VALUES (?,?)');
        for ($i = 0; $i < 10; $i++) {
            $raw = strtoupper(bin2hex(random_bytes(10)));
            $code = implode('-', str_split($raw, 5));
            $insert->execute([$userId, $this->recoveryHash(str_replace('-', '', $code))]);
            $codes[] = $code;
        }
        return $codes;
    }

    /** A keyed digest keeps high-entropy recovery codes fast to verify and useless after a DB-only leak. */
    private function recoveryHash(string $normalizedCode): string
    {
        if ($this->encryptionKey === null) throw new DomainException('Configuration de sécurité TOTP indisponible.', 503);
        $recoveryKey = hash_hkdf('sha256', $this->encryptionKey, 32, 'tout-y-est/admin-totp/recovery/v1');
        return hash_hmac('sha256', $normalizedCode, $recoveryKey);
    }

    private function encrypt(int $userId, string $secret): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($secret, 'aes-256-gcm', $this->encryptionKey, OPENSSL_RAW_DATA, $nonce, $tag, 'tout-y-est/admin-totp/v1/' . $userId, 16);
        if (!is_string($cipher) || strlen($tag) !== 16) throw new DomainException('Chiffrement TOTP indisponible.', 503);
        return base64_encode($nonce . $tag . $cipher);
    }

    private function decrypt(int $userId, string $encoded): string
    {
        $packed = base64_decode($encoded, true);
        if (!is_string($packed) || strlen($packed) <= 28) throw new DomainException('Configuration de sécurité TOTP invalide.', 503);
        $nonce = substr($packed, 0, 12);
        $tag = substr($packed, 12, 16);
        $plain = openssl_decrypt(substr($packed, 28), 'aes-256-gcm', $this->encryptionKey, OPENSSL_RAW_DATA, $nonce, $tag, 'tout-y-est/admin-totp/v1/' . $userId);
        if (!is_string($plain) || $plain === '') throw new DomainException('Clé de chiffrement TOTP incorrecte; accès administratif suspendu.', 503);
        return $plain;
    }

    private function account(int $userId, bool $lock = false): ?array
    {
        $query = $this->database->prepare('SELECT id_utilisateur,email,mot_de_passe,role,statut,admin_access_suspended_at FROM utilisateur WHERE id_utilisateur=?' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$userId]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function lockedState(int $userId): ?array
    {
        $query = $this->database->prepare('SELECT * FROM admin_totp WHERE id_utilisateur=? FOR UPDATE');
        $query->execute([$userId]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function rateIdentities(int $userId, string $ip): array
    {
        return [
            ['scope' => 'admin-totp-account', 'subject' => (string) $userId],
            ['scope' => 'admin-totp-ip', 'subject' => filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : 'unknown'],
        ];
    }

    private function record(int $actorId, string $role, string $action, int $targetId, string $summary): void
    {
        $this->activity?->record($actorId, $role, $action, 'user', $targetId, $summary);
    }

    private function recordInTransaction(int $actorId, string $role, string $action, int $targetId, string $summary): void
    {
        $this->record($actorId, $role, $action, $targetId, $summary);
    }

    private function recordDeduplicated(int $actorId, string $role, string $action, int $targetId, string $summary, string $result): void
    {
        if ($this->activity === null) return;
        $query = $this->database->prepare("SELECT 1 FROM journal_activite_admin WHERE id_auteur=? AND action=? AND resultat=? AND id_cible=? AND date_creation_utc>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 5 MINUTE) LIMIT 1");
        $query->execute([$actorId, $action, $result, $targetId]);
        if (!$query->fetchColumn()) $this->activity->record($actorId, $role, $action, 'user', $targetId, $summary, $result);
    }

    private function assertReady(): void
    {
        if (!$this->isReady()) throw new DomainException('La double authentification est temporairement indisponible. Contactez le responsable du système.', 503);
    }

    private function nowTimestamp(): int
    {
        return ($this->now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp();
    }

    private function timestamp(mixed $value): int
    {
        return is_string($value) && $value !== '' ? (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp() : 0;
    }
}
