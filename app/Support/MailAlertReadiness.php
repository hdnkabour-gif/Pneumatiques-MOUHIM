<?php

namespace App\Support;

/**
 * Backup-failure e-mails must be able to leave the application before go-live (pre-activation
 * review 26/11/2026: "e-mail alerts will not reach anyone"). The in-app alert does not depend on
 * mail; this check only covers the e-mail copy.
 *
 * Static configuration only: it never sends anything, so a PASS is not proof of delivery (only a
 * received test e-mail is). Diagnostics name the variable, never its value.
 *
 * - the mailer must be defined in config/mail.php;
 * - on Railway (Hobby blocks outbound SMTP) it must be the HTTPS "brevo" mailer
 *   (docs/MAIL_HTTPS_RELEASE.md); elsewhere only brevo or a non-local SMTP host is accepted, so
 *   log / array / failover / roundrobin or an unconfigured provider never pass;
 * - brevo needs BREVO_API_KEY;
 * - the sender and BACKUP_NOTIFY_EMAIL must be valid, non-placeholder addresses. BACKUP_NOTIFY_EMAIL
 *   must be set explicitly (it may be the same address as the sender): the implicit fallback to
 *   the sender address is not accepted.
 */
class MailAlertReadiness
{
    private const ALLOWED_OFF_RAILWAY = ['brevo', 'smtp'];

    private const LOCAL_HOSTS = ['', '127.0.0.1', 'localhost', '::1', 'mailpit', 'mailhog'];

    private const PLACEHOLDER_DOMAINS = ['example.com', 'example.org', 'example.net', 'localhost'];

    private const PLACEHOLDER_SUFFIXES = ['.example', '.test', '.invalid', '.localhost'];

    public function problem(): ?string
    {
        $mailer = config('mail.default');
        $definition = is_string($mailer) ? config("mail.mailers.{$mailer}") : null;
        $transport = is_array($definition) ? ($definition['transport'] ?? null) : null;

        if (! is_string($transport) || $transport === '') {
            return 'MAIL_MAILER is not a mailer defined in config/mail.php: use MAIL_MAILER=brevo.';
        }
        if ((string) getenv('RAILWAY_ENVIRONMENT_NAME') !== '' && $transport !== 'brevo') {
            return 'MAIL_MAILER must be brevo on Railway: Hobby blocks outbound SMTP and other mailers are not configured for this application.';
        }
        if (! in_array($transport, self::ALLOWED_OFF_RAILWAY, true)) {
            return 'MAIL_MAILER does not send e-mail through a configured provider (log, array, failover, roundrobin and unconfigured providers are refused): use MAIL_MAILER=brevo.';
        }
        if ($transport === 'brevo' && trim((string) config('services.brevo.key')) === '') {
            return 'BREVO_API_KEY is not set.';
        }
        if ($transport === 'smtp' && in_array(strtolower(trim((string) ($definition['host'] ?? ''))), self::LOCAL_HOSTS, true)) {
            return 'MAIL_HOST is missing or local: SMTP would not reach anyone.';
        }

        if ($this->placeholder(config('mail.from.address'))) {
            return 'MAIL_FROM_ADDRESS is missing, invalid or a placeholder: use the sender verified with the provider.';
        }
        $explicit = config('mouhim.backup.notify_email');
        if (! is_string($explicit) || trim($explicit) === '') {
            return 'BACKUP_NOTIFY_EMAIL is not set: backup alerts would only fall back to the sender address.';
        }
        if ($this->placeholder($explicit)) {
            return 'BACKUP_NOTIFY_EMAIL is invalid or a placeholder: use a mailbox the owner reads.';
        }
        if (strcasecmp(trim($explicit), trim((string) config('backup.notifications.mail.to'))) !== 0) {
            return 'Backup notifications are not addressed to BACKUP_NOTIFY_EMAIL (stale configuration cache?).';
        }

        return null;
    }

    private function placeholder(mixed $address): bool
    {
        if (! is_string($address) || filter_var(trim($address), FILTER_VALIDATE_EMAIL) === false) {
            return true;
        }
        $domain = strtolower(substr(trim($address), strrpos(trim($address), '@') + 1));

        return in_array($domain, self::PLACEHOLDER_DOMAINS, true)
            || collect(self::PLACEHOLDER_SUFFIXES)->contains(fn ($suffix) => str_ends_with($domain, $suffix));
    }
}
