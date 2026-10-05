<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\ShipStation;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\TransientError;
use Inventoros\Plugins\ShipStation\Kit\Support\CostBudget;
use Inventoros\Plugins\ShipStation\Kit\Support\RetryAfter;

/**
 * ShipStation API v1 over HTTPS with Basic authentication.
 *
 * Rate limit: ShipStation allows 40 requests per minute per API key and
 * reports the window on every response (X-Rate-Limit-Limit,
 * X-Rate-Limit-Remaining, X-Rate-Limit-Reset in seconds). The kit's cost
 * budget paces requests at that rate before sending, and every response
 * corrects it: when Remaining reaches 0 the budget waits out Reset, so the
 * job is re-queued instead of collecting a 429. A 429 throws RateLimited
 * with the Reset (or Retry-After) wait, without using up a retry attempt.
 * The window is fixed (not leaky), so a spent window is remembered until
 * it resets and every request before then waits without being sent.
 *
 * Errors become kit exceptions: 401/403 PermanentError(authentication), 400
 * and 404 PermanentError with ShipStation's message, 5xx and network
 * failures TransientError. Messages never carry the key or secret.
 */
final class HttpShipStationClient implements ShipStationClient
{
    /** ShipStation's window: 40 requests per 60 seconds. */
    public const LIMIT = 40.0;

    public const RATE = 40.0 / 60.0;

    public const PAGE_SIZE = 100;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $apiSecret,
        private readonly CostBudget $budget,
        private readonly int $timeout = 30,
        private readonly string $baseUrl = self::BASE_URL,
        private readonly ?string $windowKey = null,
    ) {}

    public function stores(): array
    {
        $stores = $this->json($this->send('get', 'stores', ['showInactive' => 'true']));

        return array_values(array_map([Normalizer::class, 'store'], array_filter($stores, 'is_array')));
    }

    public function warehouses(): array
    {
        $warehouses = $this->json($this->send('get', 'warehouses'));

        return array_values(array_map([Normalizer::class, 'warehouse'], array_filter($warehouses, 'is_array')));
    }

    public function createOrder(array $order): array
    {
        $body = $this->json($this->send('post', 'orders/createorder', $order));

        if (! isset($body['orderId'])) {
            throw new PermanentError('ShipStation did not return an order id.');
        }

        return [
            'order_id' => (string) $body['orderId'],
            'order_key' => isset($body['orderKey']) ? (string) $body['orderKey'] : null,
            'order_number' => isset($body['orderNumber']) ? (string) $body['orderNumber'] : null,
            'status' => isset($body['orderStatus']) ? (string) $body['orderStatus'] : null,
        ];
    }

    public function markAsShipped(array $payload): void
    {
        $this->send('post', 'orders/markasshipped', $payload);
    }

    public function shipments(array $filters, int $page = 1): Page
    {
        return $this->shipmentPage($filters + ['sortBy' => 'ShipDate', 'sortDir' => 'ASC'], $page);
    }

    public function resource(string $resourceUrl, int $page = 1): Page
    {
        $filters = ResourceUrl::filters($resourceUrl);

        if ($filters === null) {
            throw new PermanentError('The webhook does not point at a ShipStation shipments URL; it was not fetched.');
        }

        return $this->shipmentPage($filters, $page);
    }

    public function subscribe(string $targetUrl, string $event, string $friendlyName): string
    {
        $body = $this->json($this->send('post', 'webhooks/subscribe', [
            'target_url' => $targetUrl,
            'event' => $event,
            'store_id' => null,
            'friendly_name' => mb_substr($friendlyName, 0, 100),
        ]));

        $id = $body['id'] ?? $body['webhookId'] ?? null;

        if (! is_scalar($id) || (string) $id === '') {
            throw new PermanentError("ShipStation did not return an id for the {$event} webhook.");
        }

        return (string) $id;
    }

    public function unsubscribe(string $webhookId): void
    {
        $this->send('delete', 'webhooks/'.rawurlencode($webhookId), [], allowMissing: true);
    }

    public function webhooks(): array
    {
        $body = $this->json($this->send('get', 'webhooks'));
        $list = is_array($body['webhooks'] ?? null) ? $body['webhooks'] : $body;
        $webhooks = [];

        foreach ($list as $webhook) {
            if (! is_array($webhook)) {
                continue;
            }

            $webhooks[] = [
                'id' => (string) ($webhook['WebHookID'] ?? $webhook['webhookId'] ?? $webhook['id'] ?? ''),
                'url' => (string) ($webhook['Url'] ?? $webhook['url'] ?? ''),
                'event' => (string) ($webhook['HookType'] ?? $webhook['event'] ?? ''),
                'name' => isset($webhook['Name']) ? (string) $webhook['Name'] : null,
            ];
        }

        return $webhooks;
    }

    /**
     * @param  array<string, string|int>  $filters
     */
    private function shipmentPage(array $filters, int $page): Page
    {
        $body = $this->json($this->send('get', 'shipments', $filters + [
            'includeShipmentItems' => 'true',
            'page' => max(1, $page),
            'pageSize' => self::PAGE_SIZE,
        ]));

        $items = [];
        foreach (is_array($body['shipments'] ?? null) ? $body['shipments'] : [] as $shipment) {
            if (is_array($shipment) && isset($shipment['shipmentId'])) {
                $items[] = Normalizer::shipment($shipment);
            }
        }

        return new Page(
            $items,
            max(1, (int) ($body['page'] ?? $page)),
            max(1, (int) ($body['pages'] ?? 1)),
            (int) ($body['total'] ?? count($items)),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function send(string $method, string $path, array $data = [], bool $allowMissing = false): ?Response
    {
        $this->waitForWindow();
        $this->budget->reserve(1);

        $url = rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');

        try {
            $response = $this->request()->send(strtoupper($method), $url, in_array($method, ['get', 'delete'], true) ? ['query' => $data] : ['json' => $data]);
        } catch (ConnectionException $error) {
            throw new TransientError('Could not reach ShipStation: '.$this->clean($error->getMessage()));
        }

        $this->observe($response);

        if ($allowMissing && $response->status() === 404) {
            return null;
        }

        $this->checkStatus($response);

        return $response;
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()
            ->withBasicAuth($this->apiKey, $this->apiSecret)
            ->withUserAgent('Inventoros-ShipStation/1.0')
            ->timeout($this->timeout)
            ->connectTimeout(min(10, $this->timeout))
            ->withoutRedirecting();
    }

    /**
     * Correct the local budget from ShipStation's rate-limit headers.
     */
    private function observe(Response $response): void
    {
        $remaining = $response->header('X-Rate-Limit-Remaining');

        if (! is_numeric($remaining)) {
            return;
        }

        $limit = $response->header('X-Rate-Limit-Limit');
        $limit = is_numeric($limit) && (float) $limit > 0 ? (float) $limit : self::LIMIT;
        $reset = $response->header('X-Rate-Limit-Reset');
        $reset = is_numeric($reset) ? max(1, (int) $reset) : 60;

        if ((float) $remaining <= 0) {
            // The window is spent: nothing more until it resets, and then
            // the whole next window is available.
            $this->closeWindow($reset);
            $this->budget->observe($limit, $limit, $limit / 60);

            return;
        }

        $this->budget->observe((float) $remaining, $limit, $limit / 60);
    }

    /**
     * ShipStation's window is fixed, not leaky: once it is spent, no request
     * succeeds until X-Rate-Limit-Reset seconds have passed, however long
     * that is. Remembered per connection, in the cache all workers share.
     */
    private function closeWindow(int $seconds): void
    {
        if ($this->windowKey !== null) {
            Cache::put($this->windowKey, now()->addSeconds($seconds)->getTimestamp(), now()->addSeconds($seconds + 5));
        }
    }

    private function waitForWindow(): void
    {
        $until = $this->windowKey === null ? null : Cache::get($this->windowKey);

        if (is_int($until) && $until > now()->getTimestamp()) {
            throw new RateLimited('ShipStation rate limit reached (40 requests per minute); waiting for the window to reset.', $until - now()->getTimestamp());
        }
    }

    private function checkStatus(Response $response): void
    {
        $status = $response->status();
        $message = $this->message($response);

        if ($status === 429) {
            $wait = $response->header('X-Rate-Limit-Reset');
            $wait = is_numeric($wait) ? max(1, (int) $wait) : RetryAfter::seconds($response->header('Retry-After'), 60);

            $this->closeWindow($wait);

            throw new RateLimited('ShipStation rate limit reached (40 requests per minute); waiting for the window to reset.', $wait);
        }

        if ($status >= 300 && $status < 400) {
            throw new PermanentError("ShipStation redirected the API request (HTTP {$status}).");
        }

        if ($status === 401 || $status === 403) {
            throw new PermanentError("ShipStation refused the API key and secret (HTTP {$status}). Check them in the connection settings.", authentication: true);
        }

        if ($status === 404) {
            throw new PermanentError('ShipStation could not find it (HTTP 404)'.($message === '' ? '.' : ": {$message}"));
        }

        if ($status >= 500) {
            throw new TransientError("ShipStation had a server error (HTTP {$status}).");
        }

        if ($status >= 400) {
            throw new PermanentError("ShipStation rejected the request (HTTP {$status})".($message === '' ? '.' : ": {$message}"));
        }

        if ($response->body() !== '' && ! is_array($response->json())) {
            throw new TransientError("ShipStation answered with something that is not JSON (HTTP {$status}).");
        }
    }

    /**
     * ShipStation errors: {"Message": "...", "ExceptionMessage": "...",
     * "ModelState": {"field": ["problem"]}}.
     */
    private function message(Response $response): string
    {
        $body = $response->json();

        if (! is_array($body)) {
            return '';
        }

        $parts = [];
        foreach (['ExceptionMessage', 'Message', 'message'] as $key) {
            if (is_string($body[$key] ?? null) && $body[$key] !== '') {
                $parts[] = $body[$key];

                break;
            }
        }

        if (is_array($body['ModelState'] ?? null)) {
            foreach ($body['ModelState'] as $field => $problems) {
                foreach ((array) $problems as $problem) {
                    $parts[] = preg_replace('/^[A-Za-z]+\./', '', (string) $field).': '.$problem;
                }
            }
        }

        return $this->clean(implode(' ', $parts));
    }

    /**
     * @return array<int|string, mixed>
     */
    private function json(?Response $response): array
    {
        $body = $response?->json();

        return is_array($body) ? $body : [];
    }

    private function clean(string $message): string
    {
        $message = str_replace([$this->apiKey, $this->apiSecret, base64_encode($this->apiKey.':'.$this->apiSecret)], '[redacted]', $message);
        $message = (string) preg_replace('/(Basic)\s+[^\s"\']+/i', '$1 [redacted]', $message);

        return mb_substr($message, 0, 500);
    }
}
