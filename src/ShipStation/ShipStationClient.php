<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\ShipStation;

use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\TransientError;

/**
 * What the plugin needs from ShipStation (API v1, https://ssapi.shipstation.com,
 * HTTP Basic with the account's API key and secret). The HTTP client
 * implements it; the tests use a fake built from recorded responses.
 *
 * Every method throws only kit exceptions: RateLimited (429, or the
 * 40 requests per minute budget is spent), TransientError (5xx, timeouts)
 * or PermanentError (rejected credentials, validation errors, 404).
 *
 * Shapes are normalized by Normalizer so the sync code never reads
 * ShipStation's field names directly.
 *
 * @phpstan-type Store array{id: string, name: string, marketplace: string|null, active: bool}
 * @phpstan-type Warehouse array{id: string, name: string, is_default: bool}
 * @phpstan-type ShipmentItem array{line_item_key: string|null, sku: string|null, name: string|null, quantity: int}
 * @phpstan-type Shipment array{id: string, order_id: string|null, order_key: string|null, order_number: string|null, created_at: \Carbon\CarbonInterface|null, ship_date: string|null, tracking_number: string|null, carrier_code: string|null, service_code: string|null, cost: string|null, warehouse_id: string|null, store_id: string|null, voided: bool, is_return_label: bool, weight_oz: string|null, length_in: string|null, width_in: string|null, height_in: string|null, items: array<int, ShipmentItem>}
 *
 * @throws RateLimited|TransientError|PermanentError
 */
interface ShipStationClient
{
    public const BASE_URL = 'https://ssapi.shipstation.com';

    public const HOST = 'ssapi.shipstation.com';

    /**
     * The account's stores (order sources), GET /stores?showInactive=true.
     *
     * @return array<int, Store>
     */
    public function stores(): array;

    /**
     * Ship-from locations, GET /warehouses.
     *
     * @return array<int, Warehouse>
     */
    public function warehouses(): array;

    /**
     * Create or update an order, POST /orders/createorder. Idempotent by
     * orderKey: the same key updates the existing order.
     *
     * @param  array<string, mixed>  $order
     * @return array{order_id: string, order_key: string|null, order_number: string|null, status: string|null}
     */
    public function createOrder(array $order): array;

    /**
     * Mark an order shipped without a ShipStation label,
     * POST /orders/markasshipped.
     *
     * @param  array<string, mixed>  $payload
     */
    public function markAsShipped(array $payload): void;

    /**
     * GET /shipments with filters (shipDateStart, ...), with line items.
     *
     * @param  array<string, string|int>  $filters
     * @return Page<Shipment>
     */
    public function shipments(array $filters, int $page = 1): Page;

    /**
     * Fetch the resource a SHIP_NOTIFY webhook points at. Only ShipStation's
     * own shipments endpoint is ever requested (see ResourceUrl).
     *
     * @return Page<Shipment>
     */
    public function resource(string $resourceUrl, int $page = 1): Page;

    /**
     * POST /webhooks/subscribe; returns the webhook id.
     */
    public function subscribe(string $targetUrl, string $event, string $friendlyName): string;

    /**
     * DELETE /webhooks/{id}. A webhook that no longer exists is not an error.
     */
    public function unsubscribe(string $webhookId): void;

    /**
     * GET /webhooks.
     *
     * @return array<int, array{id: string, url: string, event: string, name: string|null}>
     */
    public function webhooks(): array;
}
