<?php

use App\Models\Customer;
use App\Models\Sale;
use App\Support\MailAlertReadiness;

it('runs a read-only go-live audit without deleting operational or reference records', function () {
    $owner = owner();
    $customer = Customer::factory()->create();

    $this->artisan('app:go-live-audit')
        ->expectsOutput('READ-ONLY GO-LIVE AUDIT — NO DATA HAS BEEN DELETED')
        ->assertSuccessful();

    expect($customer->fresh())->not->toBeNull()
        ->and($owner->fresh())->not->toBeNull()
        ->and(Sale::query()->count())->toBe(0);
});

it('refuses to declare a database clean while customer records remain, without deleting them', function () {
    owner();
    $customer = Customer::factory()->create();

    $this->artisan('app:go-live-audit', ['--strict' => true])
        ->expectsOutputToContain('GO_LIVE_NOT_READY')
        ->assertFailed();

    expect($customer->fresh())->not->toBeNull();
});

it('accepts a new empty operating ledger with the owner, three sites and catalogues preserved', function () {
    owner();
    readyAlertMail();

    $this->artisan('app:go-live-audit', ['--strict' => true])
        ->expectsOutputToContain('Backup alert e-mail: PASS (configuration only; delivery needs a received test e-mail)')
        ->expectsOutputToContain('GO_LIVE_CLEAN_BASE_VERIFIED')
        ->assertSuccessful();
});

it('refuses go-live while backup alert e-mails cannot leave, and says why (diagnostic mode only reports it)', function () {
    owner();
    readyAlertMail(['mail.default' => 'log']);

    $this->artisan('app:go-live-audit')
        ->expectsOutputToContain('Backup alert e-mail: FAIL — MAIL_MAILER does not send e-mail through a configured provider')
        ->assertSuccessful();

    $this->artisan('app:go-live-audit', ['--strict' => true])
        ->expectsOutputToContain('Backup alert e-mail configured: no')
        ->expectsOutputToContain('GO_LIVE_NOT_READY')
        ->assertFailed();
});

it('checks that backup alert e-mails can leave, without sending anything or printing a value', function (array $overrides, bool $onRailway, ?string $problem) {
    readyAlertMail($overrides);
    putenv($onRailway ? 'RAILWAY_ENVIRONMENT_NAME=production' : 'RAILWAY_ENVIRONMENT_NAME');

    try {
        $found = app(MailAlertReadiness::class)->problem();
    } finally {
        putenv('RAILWAY_ENVIRONMENT_NAME');
    }

    // Diagnostics name the variable, never its value (keys, addresses, raw malformed config).
    foreach (['synthetic-test-key', '@', 'nonexistent-mailer', 'smtp.relay.pneu-mouhim.ma', '127.0.0.1'] as $value) {
        expect((string) $found)->not->toContain($value);
    }
    $problem === null ? expect($found)->toBeNull() : expect($found)->toContain($problem);
})->with([
    'brevo, key, real sender and recipient' => [[], true, null],
    'recipient set explicitly to the sender address (owner configuration)' => [['mouhim.backup.notify_email' => 'alertes@pneu-mouhim.ma', 'backup.notifications.mail.to' => 'alertes@pneu-mouhim.ma'], true, null],
    'same address with different case and spaces' => [['mouhim.backup.notify_email' => ' Alertes@Pneu-Mouhim.ma ', 'backup.notifications.mail.to' => 'alertes@pneu-mouhim.ma'], true, null],
    'recipient omitted: falls back to the sender' => [['mouhim.backup.notify_email' => null, 'backup.notifications.mail.to' => 'alertes@pneu-mouhim.ma'], true, 'BACKUP_NOTIFY_EMAIL is not set'],
    'recipient blank' => [['mouhim.backup.notify_email' => '   ', 'backup.notifications.mail.to' => 'alertes@pneu-mouhim.ma'], true, 'BACKUP_NOTIFY_EMAIL is not set'],
    'recipient placeholder' => [['mouhim.backup.notify_email' => 'backups@example.com', 'backup.notifications.mail.to' => 'backups@example.com'], true, 'BACKUP_NOTIFY_EMAIL is invalid or a placeholder'],
    'recipient on a test domain' => [['mouhim.backup.notify_email' => 'owner@shop.test', 'backup.notifications.mail.to' => 'owner@shop.test'], true, 'BACKUP_NOTIFY_EMAIL is invalid or a placeholder'],
    'recipient invalid' => [['mouhim.backup.notify_email' => 'not-an-address', 'backup.notifications.mail.to' => 'not-an-address'], true, 'BACKUP_NOTIFY_EMAIL is invalid or a placeholder'],
    'spatie not addressed to BACKUP_NOTIFY_EMAIL' => [['backup.notifications.mail.to' => 'other@pneu-mouhim.ma'], true, 'not addressed to BACKUP_NOTIFY_EMAIL'],
    'placeholder sender' => [['mail.from.address' => 'hello@example.com'], true, 'MAIL_FROM_ADDRESS is missing, invalid or a placeholder'],
    'sender not a string' => [['mail.from.address' => ['alertes@pneu-mouhim.ma']], true, 'MAIL_FROM_ADDRESS is missing, invalid or a placeholder'],
    'nonexistent mailer' => [['mail.default' => 'nonexistent-mailer'], false, 'MAIL_MAILER is not a mailer defined in config/mail.php'],
    'mailer name not a string' => [['mail.default' => ['brevo']], false, 'MAIL_MAILER is not a mailer defined in config/mail.php'],
    'mailer defined without a transport' => [['mail.default' => 'broken', 'mail.mailers.broken' => ['host' => 'x']], false, 'MAIL_MAILER is not a mailer defined in config/mail.php'],
    'brevo without its key' => [['services.brevo.key' => ' '], true, 'BREVO_API_KEY is not set'],
    'log sends nothing' => [['mail.default' => 'log'], false, 'MAIL_MAILER does not send e-mail through a configured provider'],
    'array sends nothing' => [['mail.default' => 'array'], false, 'MAIL_MAILER does not send e-mail through a configured provider'],
    'failover may fall back to log' => [['mail.default' => 'failover'], false, 'MAIL_MAILER does not send e-mail through a configured provider'],
    'unconfigured provider (postmark) outside Railway' => [['mail.default' => 'postmark'], false, 'MAIL_MAILER does not send e-mail through a configured provider'],
    'SMTP on Railway Hobby' => [['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.relay.pneu-mouhim.ma'], true, 'MAIL_MAILER must be brevo on Railway'],
    'another provider (postmark) on Railway' => [['mail.default' => 'postmark'], true, 'MAIL_MAILER must be brevo on Railway'],
    'SMTP outside Railway, real host' => [['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.relay.pneu-mouhim.ma'], false, null],
    'SMTP outside Railway, default local host' => [['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1'], false, 'MAIL_HOST is missing or local'],
]);

it('decides from the configuration (config:cache safe), not from the runtime environment', function () {
    // As with a cached configuration: BACKUP_NOTIFY_EMAIL is absent from the process environment,
    // but the value captured in the configuration is used.
    readyAlertMail();
    putenv('BACKUP_NOTIFY_EMAIL');
    expect(app(MailAlertReadiness::class)->problem())->toBeNull();

    // And the reverse: present in the environment, absent from the (cached) configuration.
    putenv('BACKUP_NOTIFY_EMAIL=proprietaire@pneu-mouhim.ma');
    try {
        readyAlertMail(['mouhim.backup.notify_email' => null]);
        expect(app(MailAlertReadiness::class)->problem())->toContain('BACKUP_NOTIFY_EMAIL is not set');
    } finally {
        putenv('BACKUP_NOTIFY_EMAIL');
    }
});

it('records BACKUP_NOTIFY_EMAIL in the configuration only when it is set', function () {
    // Laravel reads $_SERVER, then $_ENV, then getenv(): set all three, then restore them.
    $saved = [$_SERVER['BACKUP_NOTIFY_EMAIL'] ?? null, $_ENV['BACKUP_NOTIFY_EMAIL'] ?? null, getenv('BACKUP_NOTIFY_EMAIL')];
    $read = function (?string $value) {
        unset($_SERVER['BACKUP_NOTIFY_EMAIL'], $_ENV['BACKUP_NOTIFY_EMAIL']);
        putenv('BACKUP_NOTIFY_EMAIL');
        if ($value !== null) {
            $_SERVER['BACKUP_NOTIFY_EMAIL'] = $_ENV['BACKUP_NOTIFY_EMAIL'] = $value;
            putenv("BACKUP_NOTIFY_EMAIL={$value}");
        }

        return (require config_path('mouhim.php'))['backup']['notify_email'];
    };

    try {
        expect($read(null))->toBeNull()
            ->and((string) $read(''))->toBe('')
            ->and($read('proprietaire@pneu-mouhim.ma'))->toBe('proprietaire@pneu-mouhim.ma');
    } finally {
        unset($_SERVER['BACKUP_NOTIFY_EMAIL'], $_ENV['BACKUP_NOTIFY_EMAIL']);
        putenv('BACKUP_NOTIFY_EMAIL');
        [$server, $env, $process] = $saved;
        if ($server !== null) {
            $_SERVER['BACKUP_NOTIFY_EMAIL'] = $server;
        }
        if ($env !== null) {
            $_ENV['BACKUP_NOTIFY_EMAIL'] = $env;
        }
        if ($process !== false) {
            putenv("BACKUP_NOTIFY_EMAIL={$process}");
        }
    }
});
