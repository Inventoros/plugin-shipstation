<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Models\Plugin;
use App\Models\Role;
use App\Models\Shipping\Shipment;
use App\Services\PluginService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Support\Migrations;
use Inventoros\Plugins\ShipStation\Support\Permissions;
use Inventoros\Plugins\ShipStation\Tests\Concerns\ShipStationWorld;
use Inventoros\Plugins\ShipStation\Tests\TestCase;

final class LifecycleTest extends TestCase
{
    use ShipStationWorld;

    private const TABLES = [
        'plg_shipstation_connections',
        'plg_shipstation_sync_runs',
        'plg_shipstation_sync_logs',
        'plg_shipstation_webhook_inbox',
        'plg_shipstation_mappings',
        'plg_shipstation_cursors',
        'plg_shipstation_outbox',
        'plg_shipstation_dead_letters',
    ];

    public function test_activation_marks_the_plugin_active_and_creates_its_tables(): void
    {
        $this->assertTrue((bool) Plugin::where('slug', 'shipstation')->value('is_active'));

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} should exist after activation");
        }
    }

    public function test_migrations_are_recorded_under_the_plugin_prefix(): void
    {
        $ran = DB::table('migrations')->where('migration', 'like', '%_plg_shipstation_%')->pluck('migration');

        $this->assertCount(count(glob(Migrations::path().'/*.php')), $ran);
    }

    public function test_deactivating_keeps_the_data_and_reactivating_is_idempotent(): void
    {
        Connection::create([
            'organization_id' => $this->organization->id,
            'name' => 'Warehouse account',
            'shop_domain' => 'account-1234',
            'credentials' => ['api_key' => 'key-value-1234', 'api_secret' => 'secret-value-5678'],
            'status' => Connection::CONNECTED,
        ]);

        $plugins = app(PluginService::class);
        $plugins->deactivatePlugin('shipstation');

        $this->assertFalse((bool) Plugin::where('slug', 'shipstation')->value('is_active'));
        $this->assertTrue(Schema::hasTable('plg_shipstation_connections'));

        $plugins->activatePlugin('shipstation');

        $this->assertSame('Warehouse account', Connection::query()->sole()->name);
        $this->assertSame('secret-value-5678', Connection::query()->sole()->credential('api_secret'));
    }

    public function test_uninstall_drops_only_the_plugin_tables_and_permissions(): void
    {
        $role = Role::where('slug', 'system-member')->firstOrFail();
        $role->update(['permissions' => ['view_products', Permissions::VIEW, Permissions::MANAGE]]);
        $coreMigrations = DB::table('migrations')->where('migration', 'not like', '%_plg_shipstation_%')->count();

        $this->runUninstallHook();

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} should be dropped on uninstall");
        }

        $this->assertSame(0, DB::table('migrations')->where('migration', 'like', '%_plg_shipstation_%')->count());
        $this->assertSame($coreMigrations, DB::table('migrations')->count());
        $this->assertSame(['view_products'], $role->fresh()->permissions);
        $this->assertTrue(Schema::hasTable('orders'));
    }

    public function test_uninstall_removes_the_shipstation_webhooks_and_keeps_orders_shipments_and_stock(): void
    {
        $this->setUpWorld();
        $this->mapStores();
        $this->account->update(['remote' => ['webhooks' => [['id' => '76543', 'event' => 'SHIP_NOTIFY']]]]);
        $order = $this->order();
        $this->shipstation->shipments = [$this->shipmentOf($order)];
        $this->shipNotify()->assertOk();
        $ledger = StockAdjustment::query()->count();
        $stock = $this->bolt->fresh()->stock;

        $this->runUninstallHook();

        $this->assertSame(['76543'], $this->shipstation->unsubscribed);
        $this->assertFalse(Schema::hasTable('plg_shipstation_connections'));
        $this->assertNotNull(Order::withoutGlobalScopes()->find($order->id), 'orders are core records and stay');
        $this->assertSame(1, Shipment::withoutGlobalScopes()->where('order_id', $order->id)->count(), 'so are the shipments it recorded');
        $this->assertSame('shipped', Order::withoutGlobalScopes()->find($order->id)->status->value);
        $this->assertSame($stock, $this->bolt->fresh()->stock);
        $this->assertSame($ledger, StockAdjustment::query()->count());
    }

    public function test_uninstall_goes_ahead_when_shipstation_cannot_be_reached(): void
    {
        $this->setUpWorld();
        $this->account->update(['remote' => ['webhooks' => [['id' => '76543', 'event' => 'SHIP_NOTIFY']]]]);
        $this->shipstation->failNext('unsubscribe', new \Inventoros\Plugins\ShipStation\Kit\Exceptions\TransientError('ShipStation had a server error (HTTP 503).'));

        $this->runUninstallHook();

        $this->assertFalse(Schema::hasTable('plg_shipstation_connections'));
    }

    public function test_uninstall_is_safe_to_run_twice(): void
    {
        $this->runUninstallHook();
        $this->runUninstallHook();

        $this->assertFalse(Schema::hasTable('plg_shipstation_connections'));
    }

    public function test_reinstalling_after_uninstall_starts_clean(): void
    {
        $this->runUninstallHook();

        Migrations::run();

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
        $this->assertSame(0, Connection::query()->count());
    }

    /**
     * Run hooks/uninstall.php the way PluginService::deletePlugin() does,
     * without deleting the plugin folder the test suite is running from.
     */
    private function runUninstallHook(): void
    {
        (static function (string $file): void {
            require $file;
        })(dirname(__DIR__, 2).'/hooks/uninstall.php');
    }
}
