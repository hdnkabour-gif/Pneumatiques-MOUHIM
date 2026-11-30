<?php

namespace App\Support;

/**
 * Backup-failure e-mails must be able to leave the application before go-live (pre-activation
 * review 26/11/2026: "e-mail alerts will not reach anyone"). The in-app alert does not depend on
 * mail; this check only covers the e-mail copy.
 *
 * - log / array send nothing, and failover / roundrobin can fall back to them without a sound;
 * - Railway Hobby blocks outbound SMTP, so on Railway the HTTPS "brevo" mailer is required
 *   (docs/MAIL_HTTPS_RELEASE.md);
 * - the brevo mailer needs its key, and neither the sender nor the backup recipient may be a
 *   placeholder; the recipient must be set on its own (BACKUP_NOTIFY_EMAIL), not fall back to
 *   the sender address.
 *
 * problem() returns null when ready, otherwise a reason. It never sends anything and never
 * prints a secret.
 */
class MailAlertReadiness
{
    private const SILENT = ['log', 'array', 'failover', 'roundrobin'];

    private const PLACEHOLDER_DOMAINS = ['example.com', 'example.org', 'example.net', 'localhost'];

    private const PLACEHOLDER_SUFFIXES = ['.example', '.test', '.invalid', '.localhost'];

    public function problem(): ?string
    {
        $mailer = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$mailer}.transport", $mailer);

        if ($mailer === '' || in_array($transport, self::SILENT, true)) {
            return "MAIL_MAILER [{$mailer}] does not send e-mail (or may silently fall back to a mailer that does not): use MAIL_MAILER=brevo.";
        }
        if ($transport === 'smtp' && (string) getenv('RAILWAY_ENVIRONMENT_NAME') !== '') {
            return 'MAIL_MAILER [smtp]: Railway Hobby blocks outbound SMTP: use MAIL_MAILER=brevo (HTTPS).';
        }
        if ($transport === 'brevo' && trim((string) config('services.brevo.key')) === '') {
            return 'MAIL_MAILER [brevo]: BREVO_API_KEY is not set.';
        }

        $from = (string) config('mail.from.address');
        if ($this->placeholder($from)) {
            return "MAIL_FROM_ADDRESS [{$from}] is missing or a placeholder: use the sender verified with the provider.";
        }
        $to = (string) config('backup.notifications.mail.to');
        if ($this->placeholder($to)) {
            return "BACKUP_NOTIFY_EMAIL [{$to}] is missing or a placeholder: use a mailbox the owner reads.";
        }
        if (strcasecmp($to, $from) === 0) {
            return 'BACKUP_NOTIFY_EMAIL is not set: backup alerts would go to the sender address.';
        }

        return null;
    }

    private function placeholder(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return true;
        }
        $domain = strtolower(substr($address, strrpos($address, '@') + 1));

        return in_array($domain, self::PLACEHOLDER_DOMAINS, true)
            || collect(self::PLACEHOLDER_SUFFIXES)->contains(fn ($suffix) => str_ends_with($domain, $suffix));
    }
}
