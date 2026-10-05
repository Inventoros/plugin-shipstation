<?php

/**
 * Seeds the README screenshots: run from the Inventoros root after
 * `php artisan db:seed --class=E2ETestSeeder`, with the plugin active and
 * QUEUE_CONNECTION=sync.
 *
 *     php plugins/shipstation/e2e/seed.php
 *
 * Connects an account served by the test suite's fake ShipStation client
 * (the recorded fixtures in tests/Fixtures; nothing reaches ShipStation),
 * reads its stores and warehouses, maps them, pushes a few orders, records
 * shipments for some (one partial) and leaves one shipment in the failed
 * list, so every page has realistic content. Safe to run again.
 */

declare(strict_types=1);

use App\Models\Auth\Organization;
use App\Models\Customer;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrderService;
use Illuminate\Contracts\Console\Kernel;
use Inventoros\Plugins\ShipStation\Jobs\RunSync;
use Inventoros\Plugins\ShipStation\Kit\Mapping\MappingStore;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\ShipStation\Account;
use Inventoros\Plugins\ShipStation\ShipStation\ClientFactory;
use Inventoros\Plugins\ShipStation\ShipStation\SyncPolicy;
use Inventoros\Plugins\ShipStation\Sync\Entities;
use Inventoros\Plugins\ShipStation\Sync\Stores;
use Inventoros\Plugins\ShipStation\Tests\Fakes\FakeClientFactory;
use Inventoros\Plugins\ShipStation\Tests\Fakes\FakeShipStationClient;

$root = getcwd();
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require $root.'/plugins/shipstation/bootstrap.php';

config(['queue.default' => 'sync']);
App\Models\System\SystemSetting::set('installed', true, 'boolean');

$user = User::where('email', 'e2e-test@inventoros.test')->firstOrFail();
$organization = Organization::findOrFail($user->organization_id);
auth()->login($user);

$fake = new FakeShipStationClient;
app()->instance(ClientFactory::class, new FakeClientFactory($fake));

Connection::query()->where('organization_id', $organization->id)->delete();

$warehouse = static fn (string $code, string $name) => Warehouse::updateOrCreate(
    ['organization_id' => $organization->id, 'code' => $code],
    ['name' => $name, 'is_active' => true],
);
$main = $warehouse('SS-MAIN', 'Toronto warehouse');
$annex = $warehouse('SS-ANNEX', 'Mississauga annex');

$bin = ProductLocation::updateOrCreate(
    ['organization_id' => $organization->id, 'code' => 'SS-A-01'],
    ['name' => 'Bin SS-A-01', 'warehouse_id' => $main->id, 'is_active' => true],
);

$product = static function (string $sku, string $name, float $price, array $metadata = []) use ($organization, $bin): Product {
    $product = Product::withTrashed()->updateOrCreate(
        ['organization_id' => $organization->id, 'sku' => $sku],
        ['name' => $name, 'price' => $price, 'purchase_price' => $price / 2, 'currency' => 'USD', 'stock' => 200, 'min_stock' => 5, 'is_active' => true, 'location_id' => $bin->id, 'metadata' => $metadata, 'deleted_at' => null],
    );
    ProductLocationStock::updateOrCreate(
        ['product_id' => $product->id, 'location_id' => $bin->id],
        ['organization_id' => $organization->id, 'quantity' => 200],
    );

    return $product;
};
$bolt = $product('BOLT-1', 'Hex bolt', 4, ['weight' => 0.1, 'weight_unit' => 'lb']);
$widget = $product('WIDGET-1', 'Widget', 12.5, ['weight' => 0.5, 'weight_unit' => 'lb']);
$bracket = $product('BRKT-2', 'Wall bracket', 9);

$customer = Customer::updateOrCreate(
    ['organization_id' => $organization->id, 'email' => 'jane@example.com'],
    ['name' => 'Jane Doe', 'phone' => '4165550199', 'shipping_address' => '55 King St W', 'shipping_city' => 'Toronto', 'shipping_state' => 'ON', 'shipping_zip_code' => 'M5K 1A2', 'shipping_country' => 'CA', 'is_active' => true],
);

$connection = Connection::create([
    'organization_id' => $organization->id,
    'acting_user_id' => $user->id,
    'name' => 'Acme Supply',
    'shop_domain' => Account::fingerprint('screenshot-only-key'),
    'credentials' => ['api_key' => 'screenshot-only-key', 'api_secret' => 'screenshot-only-secret', 'webhook_token' => str_repeat('s', 40)],
    'status' => Connection::CONNECTED,
    'remote' => ['stores' => 3, 'active_stores' => 2, 'store_names' => ['Inventoros Orders', 'Wholesale'], 'webhooks' => [['id' => '76543', 'event' => 'SHIP_NOTIFY']], 'webhooks_registered_at' => now()->subHours(3)->toIso8601String()],
    'settings' => SyncPolicy::sanitize(['shipments_since' => '2026-01-01', 'push_delay_seconds' => 0]),
    'last_tested_at' => now()->subHours(3),
    'last_success_at' => now(),
]);

RunSync::dispatch($connection->id, ['stores'], 'initial', 'user', $user->id);

$mappings = app(MappingStore::class);
$stores = app(Stores::class);
$stores->map($mappings->find($connection, Entities::WAREHOUSE, '2001'), $main->id);
$stores->map($mappings->find($connection, Entities::STORE, '12345'), null);
$stores->map($mappings->find($connection, Entities::STORE, '12346'), $annex->id);

$order = static fn (array $lines, string $status = 'processing', ?int $warehouseId = null) => app(OrderService::class)->create([
    'customer_id' => $customer->id,
    'customer_name' => 'Jane Doe',
    'customer_email' => 'jane@example.com',
    'status' => $status,
    'warehouse_id' => $warehouseId ?? $main->id,
    'items' => array_map(fn (array $line) => ['product_id' => $line[0]->id, 'quantity' => $line[1], 'unit_price' => (float) $line[0]->price], $lines),
], $user);

$shipped = $order([[$bolt, 20], [$widget, 2]]);
$partial = $order([[$widget, 4], [$bracket, 2]]);
$waiting = $order([[$bracket, 6]], 'processing', $annex->id);
$order([[$bolt, 5]], 'pending');
$cancelled = $order([[$bolt, 3]]);

$raw = FakeShipStationClient::fixture('shipments')['shipments'][0];
$shipment = static function (Order $order, array $quantities, int $id, string $tracking, string $carrier, string $service, string $date) use ($raw, $mappings, $connection): array {
    $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get();
    $shipment = array_merge($raw, [
        'shipmentId' => $id,
        'orderId' => (int) $mappings->find($connection, Entities::ORDER, (string) $order->id)->meta('ss_order_id'),
        'orderKey' => (string) $order->id,
        'orderNumber' => $order->order_number,
        'trackingNumber' => $tracking,
        'carrierCode' => $carrier,
        'serviceCode' => $service,
        'shipDate' => $date,
        'createDate' => $date.'T09:15:42.1270000',
    ]);
    $shipment['shipmentItems'] = [];

    foreach ($quantities as $index => $quantity) {
        $shipment['shipmentItems'][] = array_merge($raw['shipmentItems'][0], [
            'lineItemKey' => (string) $items[$index]->id,
            'sku' => $items[$index]->sku,
            'name' => $items[$index]->product_name,
            'quantity' => $quantity,
        ]);
    }

    return $shipment;
};

$fake->shipments = [
    $shipment($shipped, [0 => 20, 1 => 2], 50101, '9400111899223197428490', 'stamps_com', 'usps_priority_mail', now()->subDay()->toDateString()),
    $shipment($partial, [0 => 4], 50102, '1Z999AA10123456784', 'ups_walleted', 'ups_ground', now()->toDateString()),
    $shipment($cancelled, [0 => 3], 50103, '781234567890', 'fedex', 'fedex_ground', now()->toDateString()),
];

// The cancelled order shipped in ShipStation anyway: it lands in the failed list.
app(OrderService::class)->cancel($cancelled->fresh(), $user);

RunSync::dispatch($connection->id, ['shipments'], 'incremental', 'schedule');

echo json_encode(['connection' => $connection->id, 'waiting' => $waiting->order_number]).PHP_EOL;
