<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The Paystack calls that selling practice tests needs, through Laravel's HTTP client: start a payment on
 * Paystack's own page, and ask how it went.
 */
class Paystack
{
    public static function isConfigured(): bool
    {
        return (string) config('services.paystack.secret_key') !== '';
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return string the address of Paystack's payment page
     *
     * @throws RuntimeException when Paystack cannot start the payment
     */
    public function initialize(string $email, int $amountKobo, string $reference, string $callbackUrl, array $metadata = []): string
    {
        $data = $this->call('post', 'transaction/initialize', [
            'email' => $email,
            'amount' => $amountKobo,
            'currency' => 'NGN',
            'reference' => $reference,
            'callback_url' => $callbackUrl,
            'metadata' => $metadata,
        ]);

        return (string) ($data['authorization_url'] ?? throw new RuntimeException('Paystack did not give a payment page.'));
    }

    /**
     * @return array{status: string, amount: int, currency: string, reference: string, id: ?string, channel: ?string}
     *
     * @throws RuntimeException when Paystack cannot be asked
     */
    public function verify(string $reference): array
    {
        return self::transaction($this->call('get', 'transaction/verify/'.rawurlencode($reference)));
    }

    /**
     * The parts of a Paystack transaction that a sale looks at.
     *
     * @param  array<string, mixed>  $data
     * @return array{status: string, amount: int, currency: string, reference: string, id: ?string, channel: ?string}
     */
    public static function transaction(array $data): array
    {
        return [
            'status' => (string) ($data['status'] ?? ''),
            'amount' => (int) ($data['amount'] ?? 0),
            'currency' => (string) ($data['currency'] ?? ''),
            'reference' => (string) ($data['reference'] ?? ''),
            'id' => isset($data['id']) ? (string) $data['id'] : null,
            'channel' => isset($data['channel']) ? (string) $data['channel'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> the response's data
     */
    private function call(string $method, string $path, array $payload = []): array
    {
        if (! self::isConfigured()) {
            throw new RuntimeException('Paying online is not set up yet.');
        }

        try {
            $response = $this->client()->{$method}($path, $payload);
        } catch (ConnectionException) {
            throw new RuntimeException('Paystack could not be reached. Please try again in a few minutes.');
        }

        if (! $response->successful() || ! $response->json('status')) {
            throw new RuntimeException('Paystack said: '.($response->json('message') ?: 'the request failed').'.');
        }

        return (array) $response->json('data', []);
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl((string) config('services.paystack.url'))
            ->withToken((string) config('services.paystack.secret_key'))
            ->acceptJson()
            ->withOptions(['force_ip_resolve' => 'v4']) // some networks fail to look Paystack up over IPv6
            ->timeout(20);
    }
}
