<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\EmailSender;
use App\Contracts\OrderNotificationEmailSender;
use App\Contracts\PasswordResetSender;
use App\Contracts\AdminInvitationSender;
use PHPMailer\PHPMailer\PHPMailer;
use Throwable;

/** Envoie les liens de vérification via le serveur SMTP configuré localement. */
final class SmtpEmailSender implements EmailSender, PasswordResetSender, OrderNotificationEmailSender, AdminInvitationSender
{
    public function __construct(private readonly array $config)
    {
    }

    /** Vérifie la présence du transport, de sa configuration et de PHPMailer. */
    public function isConfigured(): bool
    {
        $credentialsAreComplete = ($this->config['username'] ?? '') === ''
            || ($this->config['password'] ?? '') !== '';

        return ($this->config['transport'] ?? '') === 'smtp'
            && class_exists(PHPMailer::class)
            && ($this->config['host'] ?? '') !== ''
            && filter_var($this->config['from_address'] ?? '', FILTER_VALIDATE_EMAIL) !== false
            && $this->isValidApplicationUrl((string) ($this->config['app_url'] ?? ''))
            && in_array(($this->config['encryption'] ?? ''), ['tls', 'ssl'], true)
            && $credentialsAreComplete;
    }

    /** Construit puis transmet un message texte sans exposer le token aux logs. */
    public function sendVerification(string $email, string $name, string $token): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        $verificationUrl = (string) $this->config['app_url']
            . '/verification-email?token=' . rawurlencode($token);

        return $this->sendMessage(
            $email,
            $name,
            'Vérifiez votre adresse e-mail',
            "Bonjour {$name},\n\n"
                . "Confirmez votre adresse e-mail en ouvrant ce lien valable 24 heures :\n"
                . $verificationUrl
                . "\n\nSi vous n'êtes pas à l'origine de cette demande, ignorez ce message.",
        );
    }

    /** Envoie un lien de réinitialisation via le même transport SMTP. */
    public function sendPasswordReset(string $email, string $name, string $token): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        $resetUrl = (string) $this->config['app_url']
            . '/reinitialiser-mot-de-passe?token=' . rawurlencode($token);

        return $this->sendMessage(
            $email,
            $name,
            'Réinitialisation de votre mot de passe',
            "Bonjour {$name},\n\n"
                . "Choisissez un nouveau mot de passe en ouvrant ce lien valable 15 minutes :\n"
                . $resetUrl
                . "\n\nSi vous n'êtes pas à l'origine de cette demande, ignorez ce message.",
            'PASSWORD_RESET_MAIL_SEND_FAILED',
        );
    }

    /** Envoie un message déjà préparé par l'outbox, hors de toute transaction métier. */
    public function sendOrderNotification(string $email, string $name, string $subject, string $body): bool
    {
        if (!$this->isConfigured() || filter_var($email, FILTER_VALIDATE_EMAIL) === false) return false;
        return $this->sendMessage($email, $name, $subject, $body, 'ORDER_NOTIFICATION_MAIL_SEND_FAILED');
    }

    public function sendAdminInvitation(string $email, string $name, string $token): bool
    {
        if (filter_var($email,FILTER_VALIDATE_EMAIL)===false || preg_match('/^[a-f0-9]{64}$/D',$token)!==1) return false;
        if (!$this->isConfigured()) {
            $this->logSmtpFailure(
                'ADMIN_INVITATION_MAIL_SEND_FAILED',
                'configuration_incomplete',
                null,
                null,
                $email,
                $name,
                'Invitation à l’administration Tout y est',
                '',
            );
            return false;
        }
        $url = rtrim((string)$this->config['app_url'],'/').'/invitation-administrateur?token='.rawurlencode($token);
        $validity=AdminInvitationPolicy::validityLabel();
        $plain="Bonjour {$name},\n\nUn Super Admin vous invite à rejoindre l’administration de Tout y est. Choisissez vous-même votre mot de passe en ouvrant ce lien valable {$validity} :\n{$url}\n\nSi vous n’attendiez pas cette invitation, ignorez ce message.";
        $safeName=htmlspecialchars($name,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $safeUrl=htmlspecialchars($url,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<div style="margin:0;padding:32px 16px;background:#f2f0eb;font-family:Arial,sans-serif;color:#292929"><div style="max-width:560px;margin:auto;padding:28px;background:#fff;border:1px solid #dedbd4;border-radius:16px"><p style="margin:0 0 12px;color:#9a6a00;font-size:13px;font-weight:700;letter-spacing:.06em;text-transform:uppercase">Tout y est · Administration</p><h1 style="margin:0 0 16px;font-size:24px;line-height:1.3">Votre invitation administrateur</h1><p>Bonjour '.$safeName.',</p><p>Un Super Admin vous invite à rejoindre l’administration de Tout y est. Vous choisirez vous-même votre mot de passe; personne ne le connaîtra à votre place.</p><p>Le lien ci-dessous est valable '.$validity.' et ne peut être utilisé qu’une fois.</p><p style="margin:24px 0"><a href="'.$safeUrl.'" style="display:inline-block;padding:13px 20px;border-radius:8px;background:#c89416;color:#171717;font-weight:700;text-decoration:none">Accepter l’invitation</a></p><p style="font-size:13px;color:#555">Si le bouton ne fonctionne pas, copiez ce lien dans votre navigateur :<br><a href="'.$safeUrl.'">'.$safeUrl.'</a></p><p style="font-size:13px;color:#555">Si vous n’attendiez pas cette invitation, ignorez ce message.</p></div></div>';
        return $this->sendMessage($email,$name,'Invitation à l’administration Tout y est',$plain,'ADMIN_INVITATION_MAIL_SEND_FAILED',$html);
    }

    /** Centralise uniquement la construction et l'envoi PHPMailer. */
    private function sendMessage(string $email, string $name, string $subject, string $body, ?string $failureEvent = null, ?string $htmlBody = null): bool
    {
        $mailer = null;

        try {
            $mailer = new PHPMailer(true);
            $mailer->isSMTP();
            $mailer->Host = (string) $this->config['host'];
            $mailer->Port = (int) $this->config['port'];
            $mailer->SMTPAuth = ($this->config['username'] ?? '') !== '';
            $mailer->Username = (string) ($this->config['username'] ?? '');
            $mailer->Password = (string) ($this->config['password'] ?? '');
            $mailer->CharSet = 'UTF-8';

            if (($this->config['encryption'] ?? '') === 'tls') {
                $mailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            } elseif (($this->config['encryption'] ?? '') === 'ssl') {
                $mailer->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            }

            $mailer->setFrom(
                (string) $this->config['from_address'],
                (string) ($this->config['from_name'] ?? 'Tout y est'),
            );
            $mailer->addAddress($email, $name);
            $mailer->Subject = $subject;
            if ($htmlBody !== null) {
                $mailer->isHTML(true);
                $mailer->Body = $htmlBody;
                $mailer->AltBody = $body;
            } else {
                $mailer->Body = $body;
            }

            $sent = $mailer->send();

            if (!$sent && $failureEvent !== null) {
                $this->logSmtpFailure($failureEvent, 'send_returned_false', $mailer, null, $email, $name, $subject, $body);
            }

            return $sent;
        } catch (Throwable $exception) {
            if ($failureEvent !== null) {
                $this->logSmtpFailure($failureEvent, 'exception', $mailer, $exception, $email, $name, $subject, $body);
            }

            return false;
        }
    }

    private function isValidApplicationUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) return false;
        $parts=parse_url($url);
        if(!is_array($parts)||!in_array(strtolower((string)($parts['scheme']??'')),['http','https'],true)||!isset($parts['host'])||isset($parts['user'])||isset($parts['pass']))return false;
        return true;
    }

    /** Journalise les diagnostics SMTP utiles sans enregistrer le contenu ni les identifiants. */
    private function logSmtpFailure(
        string $event,
        string $reason,
        ?PHPMailer $mailer,
        ?Throwable $exception,
        string $recipient,
        string $recipientName,
        string $subject,
        string $body,
    ): void {
        $smtpError = [];
        $smtpReply = '';

        if ($mailer !== null) {
            $smtp = $mailer->getSMTPInstance();
            $smtpError = $smtp->getError();
            $smtpReply = $smtp->getLastReply();
        }

        $sensitiveValues = [
            (string) ($this->config['username'] ?? ''),
            (string) ($this->config['password'] ?? ''),
            (string) ($this->config['from_address'] ?? ''),
            (string) ($this->config['from_name'] ?? ''),
            $recipient,
            $recipientName,
            $subject,
            $body,
        ];
        $safe = fn (string $value): string => $this->sanitizeSmtpDiagnostic($value, $sensitiveValues);
        $code = (string) ($smtpError['smtp_code'] ?? '');
        $extendedCode = (string) ($smtpError['smtp_code_ex'] ?? '');

        $diagnostic = [
            'event' => $event,
            'reason' => $reason,
            'exception' => $exception === null ? null : $exception::class,
            'configuration' => [
                'smtp_transport' => ($this->config['transport'] ?? '') === 'smtp',
                'host_present' => ($this->config['host'] ?? '') !== '',
                'port_valid' => (int) ($this->config['port'] ?? 0) > 0,
                'from_address_valid' => filter_var($this->config['from_address'] ?? '', FILTER_VALIDATE_EMAIL) !== false,
                'app_url_valid' => $this->isValidApplicationUrl((string) ($this->config['app_url'] ?? '')),
                'encryption_valid' => in_array(($this->config['encryption'] ?? ''), ['tls', 'ssl'], true),
                'username_present' => ($this->config['username'] ?? '') !== '',
                'password_present' => ($this->config['password'] ?? '') !== '',
            ],
            'error_info' => $mailer === null ? '' : $safe($mailer->ErrorInfo),
            'smtp_error' => $safe((string) ($smtpError['error'] ?? '')),
            'smtp_detail' => $safe((string) ($smtpError['detail'] ?? '')),
            'smtp_code' => preg_match('/^\d{3}$/', $code) === 1 ? $code : '',
            'smtp_code_ex' => preg_match('/^\d\.\d{1,3}\.\d{1,3}$/', $extendedCode) === 1 ? $extendedCode : '',
            'smtp_reply' => $safe($smtpReply),
        ];

        $encoded = json_encode(
            $diagnostic,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        error_log('SMTP_MAIL_SEND_FAILED ' . ($encoded === false ? '{"reason":"diagnostic_encoding_failed"}' : $encoded));
    }

    /** Filtre les données d'identification, adresses, valeurs opaques et caractères de contrôle. */
    private function sanitizeSmtpDiagnostic(string $value, array $sensitiveValues): string
    {
        foreach (array_filter($sensitiveValues, static fn (string $item): bool => $item !== '') as $sensitiveValue) {
            $value = str_ireplace($sensitiveValue, '[redacted]', $value);
        }

        $value = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email-redacted]', $value) ?? '';
        $value = preg_replace('/\b(password|passwd|token|secret|authorization)\s*[:=]\s*[^\s,;]+/i', '$1=[redacted]', $value) ?? '';
        $value = preg_replace('/\b(?:[A-F0-9]{24,}|[A-Z0-9+\/_=-]{32,})\b/i', '[opaque-redacted]', $value) ?? '';
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';

        return substr(trim($value), 0, 300);
    }
}
