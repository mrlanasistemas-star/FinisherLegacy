<?php

namespace Tests\Support;

use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/**
 * Stands in for stripe-php's cURL client so the REAL SDK code paths run
 * without network or real keys. Register canned JSON per "METHOD /path"
 * (regex on the path); every request is recorded for assertions.
 *
 *   $stripe = FakeStripeHttpClient::install();
 *   $stripe->on('post', '#^/v1/payment_intents$#', ['id' => 'pi_1', ...]);
 *   ... ; $stripe->requests  // [['method' => 'post', 'path' => ..., 'params' => [...]]]
 *
 * Always call FakeStripeHttpClient::uninstall() (afterEach).
 */
class FakeStripeHttpClient implements ClientInterface
{
    /** @var list<array{method: string, pattern: string, body: array<string, mixed>|\Closure, status: int}> */
    private array $routes = [];

    /** @var list<array{method: string, path: string, params: array<string, mixed>, headers: array<int, string>}> */
    public array $requests = [];

    public static function install(): self
    {
        $client = new self;
        ApiRequestor::setHttpClient($client);

        return $client;
    }

    public static function uninstall(): void
    {
        ApiRequestor::setHttpClient(null);
    }

    /**
     * @param  array<string, mixed>|\Closure(array<string, mixed>): array<string, mixed>  $body
     */
    public function on(string $method, string $pattern, array|\Closure $body, int $status = 200): self
    {
        // Latest registration wins (lets a test re-stub the same route).
        array_unshift($this->routes, ['method' => strtolower($method), 'pattern' => $pattern, 'body' => $body, 'status' => $status]);

        return $this;
    }

    /**
     * @return list<array{method: string, path: string, params: array<string, mixed>, headers: array<int, string>}>
     */
    public function requestsTo(string $method, string $pattern): array
    {
        return array_values(array_filter(
            $this->requests,
            fn (array $r) => $r['method'] === strtolower($method) && preg_match($pattern, $r['path']) === 1,
        ));
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $path = (string) parse_url($absUrl, PHP_URL_PATH);
        $query = (string) parse_url($absUrl, PHP_URL_QUERY);
        $all = is_array($params) ? $params : [];

        if ($query !== '') {
            parse_str($query, $fromQuery);
            $all = [...$fromQuery, ...$all];
        }

        $this->requests[] = ['method' => strtolower($method), 'path' => $path, 'params' => $all, 'headers' => $headers];

        foreach ($this->routes as $route) {
            if ($route['method'] === strtolower($method) && preg_match($route['pattern'], $path) === 1) {
                $body = $route['body'] instanceof \Closure ? ($route['body'])($all) : $route['body'];

                return [json_encode($body), $route['status'], ['request-id' => 'req_fake']];
            }
        }

        return [json_encode(['error' => ['type' => 'invalid_request_error', 'message' => "Unstubbed {$method} {$path}"]]), 404, []];
    }
}
