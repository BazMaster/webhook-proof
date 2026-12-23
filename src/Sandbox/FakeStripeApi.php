<?php

declare(strict_types=1);

namespace WebhookProof\Sandbox;

use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\StreamingClientInterface;
use WebhookProof\Exceptions\ExternalCallBlocked;

/**
 * Stands between the Stripe SDK and the internet.
 *
 * It answers with the examples given by the user, refuses everything else and
 * remembers the calls that would create or change something at Stripe.
 */
final class FakeStripeApi implements ClientInterface, StreamingClientInterface
{
    /** @var list<string> */
    private array $writes = [];

    /** @var list<string> */
    private array $blocked = [];

    /**
     * @param  array<string, array<string, mixed>>  $answers
     */
    public function __construct(private readonly array $answers) {}

    /**
     * The interface has changed between versions of the SDK, so only the
     * arguments that are used here have names.
     *
     * @param  string  $method
     * @param  string  $absUrl
     * @param  array<array-key, mixed>  $headers
     * @param  array<array-key, mixed>  $params
     * @param  bool  $hasFile
     * @return array{string, int, array<string, string>}
     */
    public function request($method, $absUrl, $headers, $params, $hasFile, ...$rest): array
    {
        $method = strtoupper((string) $method);
        $call = $method.' '.parse_url((string) $absUrl, PHP_URL_PATH);

        if ($method !== 'GET') {
            $this->writes[] = $call.$this->idempotencyKey((array) $headers);
        }

        if (! array_key_exists($call, $this->answers)) {
            $this->blocked[] = $call;

            throw new ExternalCallBlocked(self::explain($call));
        }

        return [json_encode($this->answers[$call], JSON_THROW_ON_ERROR), 200, []];
    }

    /**
     * Downloads of files. There are no example answers for them.
     *
     * @param  string  $method
     * @param  string  $absUrl
     * @param  array<array-key, mixed>  $headers
     * @param  array<array-key, mixed>  $params
     * @param  bool  $hasFile
     * @param  callable  $readBodyChunkCallable
     */
    public function requestStream($method, $absUrl, $headers, $params, $hasFile, $readBodyChunkCallable, ...$rest): never
    {
        $this->blocked[] = $call = strtoupper($method).' '.parse_url($absUrl, PHP_URL_PATH);

        throw new ExternalCallBlocked(self::explain($call));
    }

    public static function explain(string $call): string
    {
        return "The handler called the Stripe API: {$call}. Webhook Proof never sends requests to Stripe. "
            ."Give an example answer with ->stripeAnswers(['{$call}' => [...]]).";
    }

    /**
     * @return list<string>
     */
    public function takeWrites(): array
    {
        [$writes, $this->writes] = [$this->writes, []];

        return $writes;
    }

    /**
     * @return list<string>
     */
    public function takeBlocked(): array
    {
        [$blocked, $this->blocked] = [$this->blocked, []];

        return $blocked;
    }

    /**
     * @param  array<array-key, mixed>  $headers
     */
    private function idempotencyKey(array $headers): string
    {
        foreach ($headers as $name => $value) {
            $line = is_string($name) ? "{$name}: ".(is_scalar($value) ? $value : '') : (is_scalar($value) ? (string) $value : '');

            if (stripos($line, 'Idempotency-Key:') === 0) {
                return ' #'.trim(substr($line, strlen('Idempotency-Key:')));
            }
        }

        return '';
    }
}
