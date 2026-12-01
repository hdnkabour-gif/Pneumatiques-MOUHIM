<?php

use App\Enums\RoleName;
use App\Services\Backups\BackupAlerts;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\Config\Config as BackupConfig;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/*
| Audit 16/11/2026: backup:clean and backup:run failed every night (exit code 1) and nobody
| was told. Every failure of a scheduled backup task must reach the owners.
*/

beforeEach(function () {
    // As in production: queued jobs wait for a worker. The alert must not depend on one.
    config(['queue.default' => 'database']);
});

function backupTaskEvent(string $task): Event
{
    return collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains((string) $e->command, $task));
}

it('alerts every active owner, in their language, when a scheduled backup task fails', function (string $task) {
    $owner = owner();
    $arabicOwner = owner();
    $arabicOwner->update(['locale' => 'ar']);
    $formerOwner = owner();
    $formerOwner->update(['is_active' => false]);
    $seller = userWithRole(RoleName::Seller);

    $event = backupTaskEvent($task);
    $event->exitCode = 1;
    $event->callAfterCallbacks(app());

    expect($owner->notifications()->count())->toBe(1)
        ->and($owner->notifications()->first()->data['title'])->toBe('Sauvegarde : échec')
        ->and($arabicOwner->notifications()->first()->data['title'])->toBe('النسخ الاحتياطي: فشل')
        ->and($formerOwner->notifications()->count())->toBe(0)
        ->and($seller->notifications()->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
})->with(['backup:run', 'backup:monitor']);

it('stays silent when the backup task succeeds', function () {
    $owner = owner();

    $event = backupTaskEvent('backup:run');
    $event->exitCode = 0;
    $event->callAfterCallbacks(app());

    expect($owner->notifications()->count())->toBe(0);
});

/*
| Brevo HTTPS mail (docs/MAIL_HTTPS_RELEASE.md, remaining work 3). spatie mails the backup failure
| itself, synchronously, from inside the failing command. When that e-mail cannot be sent, the real
| command must still end in failure (so the scheduler's onFailure runs) and the owners must still get
| the in-app alert, which never uses mail. Every HTTP exchange is mocked; synthetic key and addresses.
*/

/** The real "brevo" mailer, whose HTTPS client answers every request with $response(). */
function brevoMailer(Closure $response, array &$requests): MockHttpClient
{
    $client = new MockHttpClient(function (string $method, string $url, array $options) use ($response, &$requests) {
        $requests[] = ['method' => $method, 'url' => $url, 'body' => json_decode($options['body'], true)];

        return $response();
    });
    app()->instance('mail.brevo.http_client', $client);
    config([
        'mail.default' => 'brevo',
        'services.brevo.key' => 'synthetic-test-key',
        'backup.notifications.mail.to' => 'owner-alerts@example.test',
    ]);
    app()->forgetInstance(BackupConfig::class); // spatie reads its config once per scope

    return $client;
}

/** Every log line written from now on, with the exceptions in full (message and trace). */
function capturedLogs(): ArrayObject
{
    $logs = new ArrayObject;
    Events::listen(MessageLogged::class, function (MessageLogged $log) use ($logs) {
        $logs[] = $log->message.' '.collect($log->context)
            ->map(fn ($value) => $value instanceof Throwable ? (string) $value : json_encode($value))->implode(' ');
    });

    return $logs;
}

/** Runs an Artisan command exactly as `php artisan` does (uncaught errors become exit code 1). */
function artisanExitCode(string $command, BufferedOutput $output, array $options = []): int
{
    return app(ConsoleKernel::class)->handle(new ArrayInput(['command' => $command, ...$options]), $output);
}

$mailFailures = [
    'quota (HTTP 429)' => [fn () => new MockResponse('{"message":"SENSITIVE_PROVIDER_RESPONSE"}', ['http_code' => 429]), 'rate limit or quota (HTTP 429)'],
    'timeout' => [fn () => new MockResponse((function () {
        yield '';
    })(), ['http_code' => 201]), 'provider unreachable or timed out, delivery status unknown'],
    'provider down (HTTP 503)' => [fn () => new MockResponse('<html>SENSITIVE_PROVIDER_RESPONSE</html>', ['http_code' => 503]), 'provider unavailable (HTTP 503)'],
];

it('still fails the backup and alerts the owners in the app when the failure e-mail cannot be sent', function (Closure $response, string $category) {
    $owner = owner();
    Storage::fake('backups_local');
    $requests = [];
    $client = brevoMailer($response, $requests);
    // A real backup failure: the database to dump does not exist (pg_dump fails). The backup
    // command caches its configuration at boot, so it gets a dedicated one (as BackupRestoreTest).
    $backupConfig = config('backup');
    $backupConfig['backup']['source']['databases'] = ['missing_backup_source'];
    $backupConfig['backup']['source']['files']['include'] = [];
    $backupConfig['backup']['destination']['disks'] = ['backups_local'];
    config([
        'database.connections.missing_backup_source' => [...config('database.connections.pgsql'), 'database' => 'mouhim_missing_backup_source'],
        'backup_brevo_test' => $backupConfig,
    ]);
    $logs = capturedLogs();
    $output = new BufferedOutput;

    $exit = artisanExitCode('backup:run', $output, ['--config' => 'backup_brevo_test']);

    expect($exit)->toBe(1)
        ->and($client->getRequestsCount())->toBe(1)
        ->and($requests[0]['url'])->toBe('https://api.brevo.com/v3/smtp/email')
        ->and($requests[0]['body']['to'][0]['email'])->toBe('owner-alerts@example.test');

    // The scheduler runs `php artisan backup:run` in its own process and sees that exit code.
    $event = backupTaskEvent('backup:run');
    $event->exitCode = $exit;
    $event->callAfterCallbacks(app());

    $written = implode("\n", [...$logs, $output->fetch()]);
    expect($owner->notifications()->count())->toBe(1)
        ->and($owner->notifications()->first()->data['title'])->toBe('Sauvegarde : échec')
        ->and($client->getRequestsCount())->toBe(1) // the in-app alert sent no e-mail
        ->and($written)->toContain("Brevo HTTPS mail failed: {$category}.")
        ->and($written)->not->toContain('synthetic-test-key')
        ->and($written)->not->toContain('SENSITIVE_PROVIDER_RESPONSE');
})->with($mailFailures);

it('still fails the monitor and alerts the owners in the app when the unhealthy-backup e-mail cannot be sent', function () {
    $owner = owner();
    Storage::fake('backups_local'); // no backup at all: unhealthy
    $requests = [];
    $client = brevoMailer(fn () => new MockResponse('{"message":"SENSITIVE_PROVIDER_RESPONSE"}', ['http_code' => 429]), $requests);

    $exit = artisanExitCode('backup:monitor', new BufferedOutput);

    expect($exit)->toBe(1)->and($client->getRequestsCount())->toBe(1);

    $event = backupTaskEvent('backup:monitor');
    $event->exitCode = $exit;
    $event->callAfterCallbacks(app());

    expect($owner->notifications()->count())->toBe(1)
        ->and($client->getRequestsCount())->toBe(1);
});

it('sends the in-app alert without touching mail at all, even when mail is broken', function () {
    $owner = owner();
    $requests = [];
    $client = brevoMailer(fn () => test()->fail('The in-app alert must not send any e-mail.'), $requests);

    app(BackupAlerts::class)->taskFailed('backup:run');

    expect($owner->notifications()->count())->toBe(1)
        ->and($client->getRequestsCount())->toBe(0);
});
