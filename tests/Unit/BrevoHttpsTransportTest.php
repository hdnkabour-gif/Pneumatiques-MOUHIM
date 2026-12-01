<?php

use App\Services\Mail\BrevoHttpsTransport;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Dsn;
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

/*
| Completion of the prepared tests (docs/MAIL_HTTPS_RELEASE.md, remaining work 2): exact locked bridge
| behaviour (symfony/brevo-mailer v8.1.10), negative paths and redaction. Synthetic key and addresses
| only; every HTTP exchange is mocked, nothing leaves the test.
*/

function syntheticBrevoAlert(): Email
{
    return (new Email)
        ->from('sender@example.test')
        ->to('recipient@example.test')
        ->subject('Synthetic operational alert')
        ->text('Synthetic body');
}

/** Sends through the wrapper and returns the sanitized error (fails the test if it was a success). */
function brevoFailure(MockHttpClient $client): TransportException
{
    try {
        BrevoHttpsTransport::make('synthetic-test-key', $client)->send(syntheticBrevoAlert());
    } catch (TransportException $error) {
        return $error;
    }
    test()->fail('A failed or unconfirmed send must never be reported as successful.');
}

it('posts the api-key header and the JSON payload with bounded HTTP options, and returns the provider message id', function () {
    $seen = [];
    $client = new MockHttpClient(function ($method, $url, $options) use (&$seen) {
        $seen = $options;

        return new MockResponse('{"messageId":"<synthetic-id@brevo.test>"}', ['http_code' => 201]);
    });

    $sent = BrevoHttpsTransport::make('synthetic-test-key', $client)->send(syntheticBrevoAlert());
    $body = json_decode($seen['body'], true);

    expect($seen['normalized_headers']['api-key'])->toBe(['api-key: synthetic-test-key'])
        ->and([$seen['timeout'], $seen['max_duration'], $seen['max_redirects']])->toBe([10.0, 20.0, 0])
        ->and($body['sender']['email'])->toBe('sender@example.test')
        ->and($body['to'][0]['email'])->toBe('recipient@example.test')
        ->and($body['subject'])->toBe('Synthetic operational alert')
        ->and($body['textContent'])->toBe('Synthetic body')
        // Accepted by the provider (HTTP 201 + id); delivery is a separate fact.
        ->and($sent->getMessageId())->toBe('<synthetic-id@brevo.test>');
});

it('never returns the HTTP debug log, which holds the api-key request header', function () {
    $debug = "> POST /v3/smtp/email HTTP/2\r\n> api-key: synthetic-test-key\r\n";
    $response = fn () => new MockResponse('{"messageId":"<synthetic-id@brevo.test>"}', ['http_code' => 201, 'debug' => $debug]);

    // Control: the bridge alone appends that log to the sent message.
    $bare = (new BrevoTransportFactory(client: new MockHttpClient($response())))->create(new Dsn('brevo+api', 'default', 'synthetic-test-key'));
    expect($bare->send(syntheticBrevoAlert())->getDebug())->toContain('synthetic-test-key');

    $sent = BrevoHttpsTransport::make('synthetic-test-key', new MockHttpClient($response()))->send(syntheticBrevoAlert());

    expect($sent->getDebug())->toBe('')
        ->and($sent->getMessageId())->toBe('<synthetic-id@brevo.test>');
});

it('fails closed with a category when the provider is unreachable or times out', function (MockResponse $response) {
    $error = brevoFailure(new MockHttpClient($response));

    expect($error->getMessage())->toBe('Brevo HTTPS mail failed: provider unreachable or timed out, delivery status unknown.')
        ->and($error->getPrevious())->toBeNull();
})->with([
    'idle timeout while reading the answer' => fn () => new MockResponse((function () {
        yield '';
    })(), ['http_code' => 201]),
    'connection error' => fn () => new MockResponse('', ['error' => 'Could not resolve host: api.brevo.com']),
]);

it('fails closed on an invalid provider response, as delivery status unknown', function (MockResponse $response, string $expected) {
    expect(brevoFailure(new MockHttpClient($response))->getMessage())->toBe("Brevo HTTPS mail failed: {$expected}.");
})->with([
    '201 that is not JSON' => [fn () => new MockResponse('<html>SENSITIVE_PROVIDER_RESPONSE</html>', ['http_code' => 201]), 'invalid provider response, delivery status unknown (HTTP 201)'],
    '201 without messageId' => [fn () => new MockResponse('{"accepted":true}', ['http_code' => 201]), 'unexpected provider response, delivery status unknown'],
    '201 with a null messageId' => [fn () => new MockResponse('{"messageId":null}', ['http_code' => 201]), 'unexpected provider response, delivery status unknown'],
    '201 with an empty messageId' => [fn () => new MockResponse('{"messageId":""}', ['http_code' => 201]), 'invalid provider response, delivery status unknown (empty message id)'],
    '201 with a blank messageId' => [fn () => new MockResponse('{"messageId":"   "}', ['http_code' => 201]), 'invalid provider response, delivery status unknown (empty message id)'],
    '200 instead of 201' => [fn () => new MockResponse('{"messageId":"<x@brevo.test>"}', ['http_code' => 200]), 'invalid provider response, delivery status unknown (HTTP 200)'],
    '502 HTML page' => [fn () => new MockResponse('<html>Bad gateway</html>', ['http_code' => 502]), 'provider unavailable (HTTP 502)'],
]);

it('names the failure category from the provider HTTP status (quota included)', function (int $status, string $category) {
    $error = brevoFailure(new MockHttpClient(new MockResponse('{"code":"x","message":"SENSITIVE_PROVIDER_RESPONSE"}', ['http_code' => $status])));

    expect($error->getMessage())->toBe("Brevo HTTPS mail failed: {$category} (HTTP {$status}).");
})->with([
    [400, 'request rejected'],
    [401, 'authentication or authorization'],
    [402, 'rate limit or quota'],
    [403, 'authentication or authorization'],
    [429, 'rate limit or quota'],
    [500, 'provider unavailable'],
    [503, 'provider unavailable'],
]);

it('keeps the key, the provider text and the HTTP debug log out of the error, its trace and its debug data', function () {
    $client = new MockHttpClient(new MockResponse(
        '{"code":"unauthorized","message":"Key not found: synthetic-test-key SENSITIVE_PROVIDER_RESPONSE"}',
        ['http_code' => 401, 'debug' => "> api-key: synthetic-test-key\r\n< SENSITIVE_PROVIDER_RESPONSE\r\n"],
    ));

    $error = brevoFailure($client);
    $everything = $error->getMessage()."\n".$error."\n".$error->getDebug();

    expect($everything)->not->toContain('synthetic-test-key')
        ->and($everything)->not->toContain('SENSITIVE_PROVIDER_RESPONSE')
        ->and($error->getPrevious())->toBeNull()
        ->and($error->getMessage())->toBe('Brevo HTTPS mail failed: authentication or authorization (HTTP 401).');
});

it('resolves the configured brevo mailer lazily, without any HTTP request', function () {
    $client = new MockHttpClient(fn () => test()->fail('No request may be made just by resolving the mailer.'));
    app()->instance('mail.brevo.http_client', $client);
    config(['services.brevo.key' => 'synthetic-test-key']);

    expect((string) Mail::mailer('brevo')->getSymfonyTransport())->toBe('brevo+api')
        ->and($client->getRequestsCount())->toBe(0);
});
