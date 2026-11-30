<?php

namespace App\Services\Mail;

use SensitiveParameter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface as HttpClientTransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Transactional mail through Brevo's HTTPS API (Railway Hobby blocks outbound SMTP), using the
 * official Symfony Brevo bridge.
 *
 * - Bounded: a slow provider cannot hold a backup alert or a request for long.
 * - Fail closed: anything but HTTP 201 with a message id is a failure. A success means the
 *   provider ACCEPTED the message, not that it was delivered.
 * - No leak: provider responses and the HTTP client's debug log (which holds the api-key request
 *   header) are never chained, returned or logged. Errors carry a category and the HTTP status only.
 */
final class BrevoHttpsTransport implements TransportInterface
{
    /** Applied by decorating the client, so an injected client (tests) gets the same bounds. */
    public const HTTP_OPTIONS = ['timeout' => 10.0, 'max_duration' => 20.0, 'max_redirects' => 0];

    private function __construct(private readonly TransportInterface $transport) {}

    public static function make(#[SensitiveParameter] ?string $key, ?HttpClientInterface $client = null): self
    {
        if ($key === null || trim($key) === '') {
            throw new TransportException('Brevo HTTPS mail is not configured: BREVO_API_KEY is required.');
        }

        $client = ScopingHttpClient::forBaseUri($client ?? HttpClient::create(), 'https://api.brevo.com/', self::HTTP_OPTIONS);

        return new self((new BrevoTransportFactory(client: $client))->create(
            new Dsn('brevo+api', 'default', $key),
        ));
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            $sent = $this->transport->send($message, $envelope);
        } catch (\Throwable $error) {
            // Provider responses and HTTP debug information can contain private
            // message content or credentials. Do not chain the raw exception.
            throw new TransportException('Brevo HTTPS mail failed: '.self::describe($error).'.');
        }

        if ($sent === null) {
            return null;
        }

        // The bridge accepts any string as the provider id, including "" (a null id fails above).
        if (trim($sent->getMessageId()) === '') {
            throw new TransportException('Brevo HTTPS mail failed: invalid provider response, delivery status unknown (empty message id).');
        }

        // Keep the provider's message id, drop the HTTP debug log appended by the bridge.
        $clean = new SentMessage($sent->getOriginalMessage(), $sent->getEnvelope());
        $clean->setMessageId($sent->getMessageId());

        return $clean;
    }

    /** A category and the HTTP status only: nothing from the provider's response body. */
    private static function describe(\Throwable $error): string
    {
        if ($error->getPrevious() instanceof HttpClientTransportException) {
            return 'provider unreachable or timed out, delivery status unknown';
        }

        if (! $error instanceof HttpTransportException) {
            // E.g. HTTP 201 without a message id: the provider may have accepted the message.
            return 'unexpected provider response, delivery status unknown';
        }

        try {
            $status = $error->getResponse()->getStatusCode();
        } catch (\Throwable) {
            return 'provider unreachable or timed out, delivery status unknown';
        }

        $category = match (true) {
            $status >= 200 && $status <= 299 => 'invalid provider response, delivery status unknown',
            $status === 401 || $status === 403 => 'authentication or authorization',
            $status === 402 || $status === 429 => 'rate limit or quota',
            $status >= 500 && $status <= 599 => 'provider unavailable',
            $status >= 400 && $status <= 499 => 'request rejected',
            default => 'unexpected provider response',
        };

        return "{$category} (HTTP {$status})";
    }

    public function __toString(): string
    {
        return 'brevo+api';
    }
}
