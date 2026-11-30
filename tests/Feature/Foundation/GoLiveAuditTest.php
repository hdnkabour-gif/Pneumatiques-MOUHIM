<?php

use App\Models\Customer;
use App\Models\Sale;
use App\Support\MailAlertReadiness;

/** Backup alerts able to leave over Brevo HTTPS (synthetic key; nothing is ever sent here). */
function readyAlertMail(array $overrides = []): void
{
    config([
        'mail.default' => 'brevo',
        'services.brevo.key' => 'synthetic-test-key',
        'mail.from.address' => 'alertes@pneu-mouhim.ma',
        'backup.notifications.mail.to' => 'proprietaire@pneu-mouhim.ma',
        ...$overrides,
    ]);
}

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
        ->expectsOutputToContain('Backup alert e-mail: PASS')
        ->expectsOutputToContain('GO_LIVE_CLEAN_BASE_VERIFIED')
        ->assertSuccessful();
});

it('refuses go-live while backup alert e-mails cannot leave, and says why (diagnostic mode only reports it)', function () {
    owner();
    readyAlertMail(['mail.default' => 'log']);

    $this->artisan('app:go-live-audit')
        ->expectsOutputToContain('Backup alert e-mail: FAIL — MAIL_MAILER [log] does not send e-mail')
        ->assertSuccessful();

    $this->artisan('app:go-live-audit', ['--strict' => true])
        ->expectsOutputToContain('Backup alert e-mail can leave: no')
        ->expectsOutputToContain('GO_LIVE_NOT_READY')
        ->assertFailed();
});

it('checks that backup alert e-mails can leave, without sending anything or printing the key', function (array $overrides, bool $onRailway, ?string $problem) {
    readyAlertMail($overrides);
    putenv($onRailway ? 'RAILWAY_ENVIRONMENT_NAME=production' : 'RAILWAY_ENVIRONMENT_NAME');

    try {
        $found = app(MailAlertReadiness::class)->problem();
    } finally {
        putenv('RAILWAY_ENVIRONMENT_NAME');
    }

    expect((string) $found)->not->toContain('synthetic-test-key');
    $problem === null ? expect($found)->toBeNull() : expect($found)->toContain($problem);
})->with([
    'brevo, key, real sender and recipient' => [[], true, null],
    'log sends nothing' => [['mail.default' => 'log'], false, 'MAIL_MAILER [log] does not send e-mail'],
    'array sends nothing' => [['mail.default' => 'array'], false, 'MAIL_MAILER [array] does not send e-mail'],
    'failover may fall back to log' => [['mail.default' => 'failover'], false, 'MAIL_MAILER [failover]'],
    'SMTP on Railway Hobby' => [['mail.default' => 'smtp'], true, 'Railway Hobby blocks outbound SMTP'],
    'SMTP outside Railway' => [['mail.default' => 'smtp'], false, null],
    'brevo without its key' => [['services.brevo.key' => ' '], true, 'BREVO_API_KEY is not set'],
    'placeholder sender' => [['mail.from.address' => 'hello@example.com'], true, 'MAIL_FROM_ADDRESS [hello@example.com] is missing or a placeholder'],
    'placeholder recipient' => [['backup.notifications.mail.to' => 'backups@example.com'], true, 'BACKUP_NOTIFY_EMAIL [backups@example.com] is missing or a placeholder'],
    'test-domain recipient' => [['backup.notifications.mail.to' => 'owner@shop.test'], true, 'BACKUP_NOTIFY_EMAIL [owner@shop.test]'],
    'invalid recipient' => [['backup.notifications.mail.to' => 'not-an-address'], true, 'BACKUP_NOTIFY_EMAIL [not-an-address]'],
    'recipient falls back to the sender' => [['backup.notifications.mail.to' => 'ALERTES@pneu-mouhim.ma'], true, 'BACKUP_NOTIFY_EMAIL is not set'],
]);
