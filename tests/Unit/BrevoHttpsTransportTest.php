<?php

use App\Services\Mail\BrevoHttpsTransport;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;

it('registers the Brevo mailer and refuses a missing API key', function () {
    config(['services.brevo.key' => null]);

    expect(fn () => Mail::mailer('brevo'))->toThrow(TransportException::class, 'BREVO_API_KEY');
});

it('sends a transactional message over HTTPS without an SMTP connection', function () {
    $client = new MockHttpClient(function ($method, $url, $options) {
        expect($method)->toBe('POST');
        expect($url)->toBe('https://api.brevo.com/v3/smtp/email');

        return new MockResponse('{"messageId":"<synthetic-test@brevo.test>"}', ['http_code' => 201]);
    });

    $message = (new Email)
        ->from('sender@example.test')
        ->to('recipient@example.test')
        ->subject('Synthetic operational alert')
        ->text('Test only');

    $sent = BrevoHttpsTransport::make('synthetic-test-key', $client)->send($message);

    expect($sent)->not->toBeNull();
    expect($client->getRequestsCount())->toBe(1);
});

it('fails closed without exposing provider response text', function (int $status) {
    $client = new MockHttpClient(new MockResponse(
        '{"code":"failure","message":"SENSITIVE_PROVIDER_RESPONSE"}',
        ['http_code' => $status],
    ));
    $message = (new Email)
        ->from('sender@example.test')
        ->to('recipient@example.test')
        ->subject('Synthetic alert')
        ->text('Test only');

    try {
        BrevoHttpsTransport::make('synthetic-test-key', $client)->send($message);
        test()->fail('A rejected request must not be reported as successful.');
    } catch (TransportException $error) {
        expect($error->getMessage())->toContain('Brevo HTTPS mail failed');
        expect($error->getMessage())->not->toContain('SENSITIVE_PROVIDER_RESPONSE', 'synthetic-test-key');
        expect($error->getPrevious())->toBeNull();
    }
})->with([400, 401, 403, 429, 500, 503]);
