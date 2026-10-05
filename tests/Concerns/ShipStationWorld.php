<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Concerns;

use App\Models\Auth\Organization;
use App\Models\Customer;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrderService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inventoros\Plugins\ShipStation\Kit\Mapping\MappingStore;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\Mapping;
use Inventoros\Plugins\ShipStation\ShipStation\Account;
use Inventoros\Plugins\ShipStation\ShipStation\SyncPolicy;
use Inventoros\Plugins\ShipStation\Sync\Entities;
use Inventoros\Plugins\ShipStation\Sync\Stores;
use Inventoros\Plugins\ShipStation\Tests\Fakes\FakeShipStationClient;

/**
 * A small warehouse operation for the sync tests, matching the recorded
 * ShipStation fixtures: two warehouses (Main is the default) with a bin
 * each, BOLT-1 (10 in bin A-01, weighs nothing known), WIDGET-1 (8, with a
 * weight in its metadata), a T-shirt sold by variant (TEE-S 5, 200 g), and
 * a customer in Toronto. Orders are created through core OrderService, so
 * their stock leaves at creation exactly as in production.
 */
trait ShipStationWorld
{
    protected Warehouse $main;

    protected Warehouse $annex;

    protected ProductLocation $binA;

    protected Product $bolt;

    protected Product $widget;

    protected Product $tee;

    protected ProductVariant $teeS;

    protected Customer $customer;

    protected Connection $account;

    protected const API_KEY = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    protected const API_SECRET = 'f0e1d2c3b4a5968778695a4b3c2d1e0f';

    protected const TOKEN = 'TokenTokenTokenTokenTokenTokenTokenToken';

    protected function setUpWorld(array $settings = []): void
    {
        Mail::fake();
        Notification::fake();

        $this->main = $this->warehouse('Main', null, true);
        $this->annex = $this->warehouse('Annex');
        $this->binA = $this->bin('A-01', $this->main);

        $this->bolt = $this->product('BOLT-1', 'Hex bolt', 10, $this->binA);
        $this->widget = $this->product('WIDGET-1', 'Widget', 8, null, null, ['weight' => 0.5, 'weight_unit' => 'lb']);

        $this->tee = Product::create([
            'organization_id' => $this->organization->id,
            'sku' => 'TEE',
            'name' => 'T-shirt',
            'price' => 15,
            'currency' => 'USD',
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
            'has_variants' => true,
        ]);
        $this->teeS = ProductVariant::create([
            'product_id' => $this->tee->id,
            'organization_id' => $this->organization->id,
            'sku' => 'TEE-S',
            'title' => 'S',
            'option_values' => ['Size' => 'S'],
            'price' => 15,
            'stock' => 5,
            'min_stock' => 0,
            'weight' => 0.2,
            'weight_unit' => 'kg',
            'is_active' => true,
        ]);

        $this->customer = Customer::create([
            'organization_id' => $this->organization->id,
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'phone' => '4165550199',
            'shipping_address' => '55 King St W',
            'shipping_city' => 'Toronto',
            'shipping_state' => 'ON',
            'shipping_zip_code' => 'M5K 1A2',
            'shipping_country' => 'CA',
            'is_active' => true,
        ]);

        $this->account = $this->connect($settings);
    }

    protected function warehouse(string $name, ?Organization $organization = null, bool $default = false): Warehouse
    {
        return Warehouse::create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'name' => $name,
            'code' => strtoupper(substr($name, 0, 3)).'-'.bin2hex(random_bytes(2)),
            'is_active' => true,
            'is_default' => $default,
        ]);
    }

    protected function bin(string $code, Warehouse $warehouse): ProductLocation
    {
        return ProductLocation::create([
            'organization_id' => $warehouse->organization_id,
            'name' => 'Bin '.$code,
            'code' => $code.'-'.bin2hex(random_bytes(2)),
            'warehouse_id' => $warehouse->id,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    protected function product(string $sku, string $name, int $stock, ?ProductLocation $bin = null, ?Organization $organization = null, ?array $metadata = null): Product
    {
        $product = Product::create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'sku' => $sku,
            'name' => $name,
            'price' => 4,
            'purchase_price' => 2,
            'currency' => 'USD',
            'stock' => $stock,
            'min_stock' => 0,
            'is_active' => true,
            'location_id' => $bin?->id,
            'metadata' => $metadata,
        ]);

        if ($bin !== null && $stock > 0) {
            ProductLocationStock::create([
                'organization_id' => $product->organization_id,
                'product_id' => $product->id,
                'location_id' => $bin->id,
                'quantity' => $stock,
            ]);
        }

        return $product;
    }

    /**
     * A tested, connected account (no ShipStation call: as if the
     * connection test passed). Pushes are not delayed.
     *
     * @param  array<string, mixed>  $settings
     */
    protected function connect(array $settings = [], ?Organization $organization = null, ?User $actor = null, string $key = self::API_KEY, string $name = 'Main account'): Connection
    {
        $organization ??= $this->organization;

        return Connection::create([
            'organization_id' => $organization->id,
            'acting_user_id' => ($actor ?? $this->admin)->id,
            'name' => $name,
            'shop_domain' => Account::fingerprint($key),
            'credentials' => ['api_key' => $key, 'api_secret' => self::API_SECRET, 'webhook_token' => self::TOKEN],
            'status' => Connection::CONNECTED,
            'remote' => ['stores' => 3, 'active_stores' => 2],
            'settings' => SyncPolicy::sanitize($settings + ['shipments_since' => '2026-01-01', 'push_delay_seconds' => 0]),
            'last_success_at' => now(),
        ]);
    }

    /**
     * An order through core OrderService (stock leaves at creation).
     *
     * @param  array<int, array{0: Product, 1: int, 2?: ProductVariant|null}>  $lines
     * @param  array<string, mixed>  $data
     */
    protected function order(array $lines = [], string $status = 'processing', array $data = [], ?User $creator = null): Order
    {
        $lines = $lines === [] ? [[$this->bolt, 2], [$this->widget, 3]] : $lines;

        $items = array_map(fn (array $line) => array_filter([
            'product_id' => $line[0]->id,
            'product_variant_id' => ($line[2] ?? null)?->id,
            'quantity' => $line[1],
            'unit_price' => $line[0]->id === $this->widget->id ? 12.5 : 4,
        ], fn ($value) => $value !== null), $lines);

        return app(OrderService::class)->create($data + [
            'customer_id' => $this->customer->id,
            'customer_name' => 'Jane Doe',
            'customer_email' => 'jane@example.com',
            'status' => $status,
            'warehouse_id' => $this->main->id,
            'items' => $items,
        ], $creator ?? $this->admin);
    }

    /**
     * @return array<int, int> order line ids, in order
     */
    protected function lineIds(Order $order): array
    {
        return OrderItem::query()->where('order_id', $order->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Main warehouse <- ShipStation 2001, Annex <- 2002; store 12345 is the
     * default store, 12346 takes the Annex's orders.
     */
    protected function mapStores(?Connection $connection = null): void
    {
        $connection ??= $this->account;
        $mappings = app(MappingStore::class);
        $stores = app(Stores::class);

        $stores->map($mappings->remember($connection, Entities::WAREHOUSE, '2001', ['external_label' => 'Main warehouse']), $this->warehouseNamed($connection, 'Main'));
        $stores->map($mappings->remember($connection, Entities::WAREHOUSE, '2002', ['external_label' => 'Annex']), $this->warehouseNamed($connection, 'Annex'));
        $stores->map($mappings->remember($connection, Entities::STORE, '12345', ['external_label' => 'Inventoros Orders']), null);
        $stores->map($mappings->remember($connection, Entities::STORE, '12346', ['external_label' => 'Wholesale']), $this->warehouseNamed($connection, 'Annex'));
    }

    private function warehouseNamed(Connection $connection, string $name): int
    {
        return (int) Warehouse::query()->withoutGlobalScopes()->where('organization_id', $connection->organization_id)->where('name', $name)->value('id');
    }

    protected function mapping(string $entity, string $externalId, ?Connection $connection = null): ?Mapping
    {
        return Mapping::query()
            ->where('connection_id', ($connection ?? $this->account)->id)
            ->where('entity', $entity)
            ->where('external_id', $externalId)
            ->first();
    }

    protected function orderMapping(Order $order, ?Connection $connection = null): ?Mapping
    {
        return $this->mapping(Entities::ORDER, (string) $order->id, $connection);
    }

    /**
     * A raw ShipStation shipment of $order (from the recorded fixture),
     * shipping $lines (line index => quantity; default: the fixture's 2 + 3).
     *
     * @param  array<int, int>|null  $lines
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function shipmentOf(Order $order, ?array $lines = null, array $overrides = []): array
    {
        $raw = FakeShipStationClient::fixture('shipments')['shipments'][0];
        $ids = $this->lineIds($order);
        $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get();
        $ssOrder = $this->orderMapping($order)?->meta('ss_order_id') ?? '94113592';

        $raw['orderId'] = (int) $ssOrder;
        $raw['orderKey'] = (string) $order->id;
        $raw['orderNumber'] = (string) $order->order_number;
        $raw['advancedOptions']['customField1'] = 'Inventoros '.$order->order_number;

        $template = $raw['shipmentItems'][0];
        $raw['shipmentItems'] = [];

        foreach ($lines ?? array_combine(array_keys($ids), $items->pluck('quantity')->all()) as $index => $quantity) {
            $item = $items[$index];
            $raw['shipmentItems'][] = array_merge($template, [
                'orderItemId' => 128123091 + $index,
                'lineItemKey' => (string) $ids[$index],
                'sku' => $item->sku,
                'name' => $item->product_name,
                'quantity' => $quantity,
                'unitPrice' => (float) $item->unit_price,
            ]);
        }

        return array_merge($raw, $overrides);
    }

    /**
     * Deliver a SHIP_NOTIFY webhook the way ShipStation does.
     *
     * @param  array<string, mixed>|string|null  $payload
     */
    protected function shipNotify(array|string|null $payload = null, ?Connection $connection = null, ?string $token = null): TestResponse
    {
        $connection ??= $this->account;
        $payload ??= json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/webhooks/ship_notify.json'), true);
        $body = is_string($payload) ? $payload : (string) json_encode($payload);

        return $this->call('POST', '/webhooks/plugins/shipstation/'.$connection->id.'/'.($token ?? self::TOKEN), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_USER_AGENT' => 'ShipStation/1.0',
        ], $body);
    }

    /**
     * A member holding exactly these permissions (through a custom role).
     *
     * @param  array<int, string>  $permissions
     */
    protected function worker(array $permissions, ?Organization $organization = null): User
    {
        $organization ??= $this->organization;
        $user = $this->makeUser($organization, 'member');
        $role = Role::create([
            'slug' => 'worker-'.bin2hex(random_bytes(3)),
            'name' => 'Worker',
            'is_system' => false,
            'organization_id' => $organization->id,
            'permissions' => $permissions,
        ]);
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user->fresh();
    }
}
