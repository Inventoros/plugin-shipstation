<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Fakes;

use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\ShipStation\Normalizer;
use Inventoros\Plugins\ShipStation\ShipStation\Page;
use Inventoros\Plugins\ShipStation\ShipStation\ResourceUrl;
use Inventoros\Plugins\ShipStation\ShipStation\ShipStationClient;
use Throwable;

/**
 * An in-memory ShipStation account built from the recorded responses in
 * tests/Fixtures/api. It behaves like ShipStation where the plugin depends
 * on it: createorder is idempotent by orderKey (the same key updates the
 * same order), shipments are filtered by orderId, webhooks get ids.
 * Every call is recorded; failNext() makes the next call to a method throw.
 */
final class FakeShipStationClient implements ShipStationClient
{
    /** @var array<int, array{0: string, 1: array<int, mixed>}> */
    public array $calls = [];

    /** @var array<string, array{order_id: string, payload: array<string, mixed>, status: string, writes: int}> by orderKey */
    public array $orders = [];

    /** @var array<int, array<string, mixed>> marked shipped payloads */
    public array $markedShipped = [];

    /** @var array<int, array<string, mixed>> raw ShipStation shipments served by shipments() and resource() */
    public array $shipments = [];

    /** @var array<string, array{url: string, event: string, name: string}> */
    public array $subscriptions = [];

    /** @var array<int, string> unsubscribed webhook ids */
    public array $unsubscribed = [];

    /** @var array<string, array<int, Throwable>> */
    private array $failures = [];

    private int $nextOrderId = 94113592;

    private int $nextWebhookId = 76543;

    public static function fixture(string $name): mixed
    {
        return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/api/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function failNext(string $method, Throwable $error, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->failures[$method][] = $error;
        }
    }

    public function callsTo(string $method): int
    {
        return count(array_filter($this->calls, fn (array $call) => $call[0] === $method));
    }

    public function stores(): array
    {
        $this->record(__FUNCTION__);

        return array_map([Normalizer::class, 'store'], self::fixture('stores'));
    }

    public function warehouses(): array
    {
        $this->record(__FUNCTION__);

        return array_map([Normalizer::class, 'warehouse'], self::fixture('warehouses'));
    }

    public function createOrder(array $order): array
    {
        $this->record(__FUNCTION__, $order);

        $key = (string) ($order['orderKey'] ?? '');

        if ($key === '') {
            throw new PermanentError('ShipStation rejected the request (HTTP 400): orderKey is required.');
        }

        $existing = $this->orders[$key] ?? null;

        if ($existing !== null && ! in_array($existing['status'], ['awaiting_payment', 'awaiting_shipment', 'on_hold', 'cancelled'], true)) {
            throw new PermanentError("ShipStation rejected the request (HTTP 400): Order {$key} is {$existing['status']} and cannot be updated.");
        }

        $this->orders[$key] = [
            'order_id' => $existing['order_id'] ?? (string) $this->nextOrderId++,
            'payload' => $order,
            'status' => (string) ($order['orderStatus'] ?? 'awaiting_shipment'),
            'writes' => ($existing['writes'] ?? 0) + 1,
        ];

        return [
            'order_id' => $this->orders[$key]['order_id'],
            'order_key' => $key,
            'order_number' => $order['orderNumber'] ?? null,
            'status' => $this->orders[$key]['status'],
        ];
    }

    public function markAsShipped(array $payload): void
    {
        $this->record(__FUNCTION__, $payload);
        $this->markedShipped[] = $payload;

        foreach ($this->orders as $key => $order) {
            if ((string) $order['order_id'] === (string) ($payload['orderId'] ?? '')) {
                $this->orders[$key]['status'] = 'shipped';
            }
        }
    }

    public function shipments(array $filters, int $page = 1): Page
    {
        $this->record(__FUNCTION__, $filters, $page);

        $items = array_values(array_filter($this->shipments, function (array $shipment) use ($filters) {
            if (isset($filters['orderId']) && (string) $shipment['orderId'] !== (string) $filters['orderId']) {
                return false;
            }

            return ! isset($filters['shipDateStart']) || (string) $shipment['shipDate'] >= (string) $filters['shipDateStart'];
        }));

        return $this->page($items, $page);
    }

    public function resource(string $resourceUrl, int $page = 1): Page
    {
        $this->record(__FUNCTION__, $resourceUrl, $page);

        if (! ResourceUrl::valid($resourceUrl)) {
            throw new PermanentError('The webhook does not point at a ShipStation shipments URL; it was not fetched.');
        }

        return $this->page($this->shipments, $page);
    }

    public function subscribe(string $targetUrl, string $event, string $friendlyName): string
    {
        $this->record(__FUNCTION__, $targetUrl, $event, $friendlyName);

        $id = (string) $this->nextWebhookId++;
        $this->subscriptions[$id] = ['url' => $targetUrl, 'event' => $event, 'name' => $friendlyName];

        return $id;
    }

    public function unsubscribe(string $webhookId): void
    {
        $this->record(__FUNCTION__, $webhookId);

        unset($this->subscriptions[$webhookId]);
        $this->unsubscribed[] = $webhookId;
    }

    public function webhooks(): array
    {
        $this->record(__FUNCTION__);

        return array_map(fn (string $id, array $hook) => ['id' => $id, 'url' => $hook['url'], 'event' => $hook['event'], 'name' => $hook['name']], array_keys($this->subscriptions), $this->subscriptions);
    }

    /**
     * @param  array<int, array<string, mixed>>  $raw
     */
    private function page(array $raw, int $page): Page
    {
        $size = 100;
        $pages = max(1, (int) ceil(count($raw) / $size));
        $slice = array_slice($raw, ($page - 1) * $size, $size);

        return new Page(array_map([Normalizer::class, 'shipment'], $slice), $page, $pages, count($raw));
    }

    private function record(string $method, mixed ...$args): void
    {
        $this->calls[] = [$method, $args];

        if (($this->failures[$method] ?? []) !== []) {
            throw array_shift($this->failures[$method]);
        }
    }
}
