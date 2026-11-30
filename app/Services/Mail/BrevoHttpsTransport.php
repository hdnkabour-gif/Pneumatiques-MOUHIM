<?php

namespace App\Services\Mail;

use SensitiveParameter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class BrevoHttpsTransport implements TransportInterface
{
    private function __construct(private readonly TransportInterface $transport) {}

    public static function make(#[SensitiveParameter] ?string $key, ?HttpClientInterface $client = null): self
    {
        if ($key === null || trim($key) === '') {
            throw new TransportException('Brevo HTTPS mail is not configured: BREVO_API_KEY is required.');
        }

        $client ??= HttpClient::create([
            'timeout' => 10.0,
            'max_duration' => 20.0,
            'max_redirects' => 0,
        ]);

        return new self((new BrevoTransportFactory(client: $client))->create(
            new Dsn('brevo+api', 'default', $key),
        ));
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            return $this->transport->send($message, $envelope);
        } catch (\Throwable $error) {
            // Provider responses and HTTP debug information can contain private
            // message content or credentials. Do not chain the raw exception.
            $code = (int) $error->getCode();
            $category = match (true) {
                $code === 401 || $code === 403 => 'authentication or authorization',
                $code === 429 => 'rate limit or quota',
                $code >= 500 && $code <= 599 => 'provider unavailable',
                $code >= 400 && $code <= 499 => 'request rejected',
                default => 'transport failure or unknown delivery status',
            };

            throw new TransportException('Brevo HTTPS mail failed: '.$category.'.');
        }
    }

    public function __toString(): string
    {
        return 'brevo+api';
    }
}
