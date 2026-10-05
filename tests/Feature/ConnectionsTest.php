<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use App\Models\Order\Order;
use App\Models\Shipping\Shipment;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\TransientError;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\Mapping;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncLog;
use Inventoros\Plugins\ShipStation\ShipStation\Account;
use Inventoros\Plugins\ShipStation\Sync\Entities;
use Inventoros\Plugins\ShipStation\Tests\Concerns\ShipStationWorld;
use Inventoros\Plugins\ShipStation\Tests\TestCase;

/**
 * Connecting, testing, changing and disconnecting a ShipStation account,
 * and the SHIP_NOTIFY subscription that goes with it.
 */
final class ConnectionsTest extends TestCase
{
    use ShipStationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        // These tests connect their own account.
        $this->account->delete();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Main account',
            'api_key' => self::API_KEY,
            'api_secret' => self::API_SECRET,
            'push_trigger' => 'processing',
            'push_cancellations' => true,
            'push_shipped' => true,
            'only_mapped_warehouses' => false,
            'import_shipments' => true,
            'notify_customer' => false,
            'shipments_since' => '2026-09-01',
            'order_key_prefix' => '',
        ], $overrides);
    }

    private function publicUrl(): void
    {
        config(['app.url' => 'https://inventory.example.com']);
        url()->forceRootUrl('https://inventory.example.com');
        url()->forceScheme('https');
    }

    public function test_connecting_stores_encrypted_credentials_tests_them_and_subscribes_the_webhook(): void
    {
        $this->publicUrl();

        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.store'), $this->form())->assertSessionHasNoErrors()->assertRedirect();

        $connection = Connection::query()->sole();
        $this->assertSame(Connection::CONNECTED, $connection->status, 'the queued test ran and passed');
        $this->assertSame(Account::fingerprint(self::API_KEY), $connection->shop_domain);
        $this->assertSame(2, $connection->remote['active_stores']);
        $this->assertSame($this->admin->id, $connection->acting_user_id);
        $this->assertSame(self::API_SECRET, $connection->credential('api_secret'));
        $this->assertSame(40, strlen((string) $connection->credential('webhook_token')));

        $raw = (string) DB::table('plg_shipstation_connections')->value('credentials');
        $this->assertStringNotContainsString(self::API_KEY, $raw, 'encrypted at rest');
        $this->assertStringNotContainsString(self::API_SECRET, $raw);
        $this->assertStringNotContainsString(self::API_KEY, (string) DB::table('plg_shipstation_connections')->value('shop_domain'));

        $this->assertCount(1, $this->shipstation->subscriptions);
        $subscription = array_values($this->shipstation->subscriptions)[0];
        $this->assertSame('SHIP_NOTIFY', $subscription['event']);
        $this->assertSame('https://inventory.example.com/webhooks/plugins/shipstation/'.$connection->id.'/'.$connection->credential('webhook_token'), $subscription['url']);
        $this->assertSame([['id' => '76543', 'event' => 'SHIP_NOTIFY']], $connection->remote['webhooks']);

        $this->assertSame(3, Mapping::query()->where('entity', Entities::STORE)->count(), 'stores read after the test');
        $this->assertSame(2, Mapping::query()->where('entity', Entities::WAREHOUSE)->count());
    }

    public function test_testing_again_replaces_the_subscription_instead_of_adding_one(): void
    {
        $this->publicUrl();
        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.store'), $this->form());
        $connection = Connection::query()->sole();

        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.test', $connection))->assertRedirect();

        $this->assertCount(1, $this->shipstation->subscriptions);
        $this->assertSame(['76543'], $this->shipstation->unsubscribed);
        $this->assertSame('76544', $connection->fresh()->remote['webhooks'][0]['id']);
    }

    public function test_the_webhook_is_not_subscribed_on_a_non_public_address(): void
    {
        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.store'), $this->form())->assertSessionHasNoErrors();

        $this->assertSame([], $this->shipstation->subscriptions);
        $log = SyncLog::query()->where('action', 'webhooks')->sole();
        $this->assertStringContainsString('public https address', $log->message);
        $this->assertStringNotContainsString((string) Connection::query()->sole()->credential('webhook_token'), $log->message, 'the token is masked');
    }

    public function test_a_failing_test_leaves_the_connection_in_error_without_leaking_the_secret(): void
    {
        $this->shipstation->failNext('stores', new PermanentError('ShipStation refused the API key and secret (HTTP 401). Check them in the connection settings.', authentication: true));

        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.store'), $this->form());

        $connection = Connection::query()->sole();
        $this->assertSame(Connection::ERROR, $connection->status);
        $this->assertStringContainsString('refused the API key', $connection->last_error);
        $this->assertSame([], $this->shipstation->subscriptions);
        $this->assertStringNotContainsString(self::API_SECRET, (string) SyncLog::query()->pluck('message')->implode(' '));
    }

    public function test_the_same_account_cannot_be_connected_twice_by_one_organization(): void
    {
        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.store'), $this->form());
        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.store'), $this->form(['name' => 'Again']))
            ->assertSessionHasErrors('api_key');

        $this->assertSame(1, Connection::query()->count());
    }

    public function test_settings_are_validated(): void
    {
        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.store'), $this->form([
            'push_trigger' => 'whenever',
            'order_key_prefix' => 'has spaces!',
            'api_secret' => '',
        ]))->assertSessionHasErrors(['push_trigger', 'order_key_prefix', 'api_secret']);

        $this->assertSame(0, Connection::query()->count());
    }

    public function test_updating_settings_keeps_credentials_left_blank(): void
    {
        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.store'), $this->form());
        $connection = Connection::query()->sole();
        $token = $connection->credential('webhook_token');

        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.update', $connection), $this->form([
            'name' => 'Renamed', 'api_key' => '', 'api_secret' => '', 'push_trigger' => 'approved', 'notify_customer' => true,
        ]))->assertSessionHasNoErrors();

        $connection->refresh();
        $this->assertSame('Renamed', $connection->name);
        $this->assertSame(self::API_SECRET, $connection->credential('api_secret'));
        $this->assertSame($token, $connection->credential('webhook_token'));
        $this->assertSame('approved', $connection->settings['push_trigger']);
        $this->assertTrue($connection->settings['notify_customer']);
        $this->assertSame(Connection::CONNECTED, $connection->status, 'no retest without new credentials');
    }

    public function test_the_order_key_prefix_is_fixed_once_orders_were_pushed(): void
    {
        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.store'), $this->form(['order_key_prefix' => 'inv-']));
        $connection = Connection::query()->sole();
        $order = $this->order();
        $this->assertSame([], $this->shipstation->orders, 'edits within 30 seconds are sent as one push');
        $this->travel(31)->seconds();
        $this->artisan('shipstation:sync')->assertSuccessful();

        $this->assertArrayHasKey('inv-'.$order->id, $this->shipstation->orders);

        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.update', $connection), $this->form(['order_key_prefix' => 'other-', 'api_key' => '', 'api_secret' => '']))
            ->assertSessionHasErrors('order_key_prefix');
        $this->assertSame('inv-', $connection->fresh()->settings['order_key_prefix']);
    }

    public function test_the_pages_never_receive_credentials_or_the_webhook_token(): void
    {
        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.store'), $this->form());
        $token = (string) Connection::query()->sole()->credential('webhook_token');

        foreach (['/p/shipstation', '/p/shipstation/mappings', '/p/shipstation/activity'] as $page) {
            $content = (string) $this->actingAs($this->admin)->get($page)->assertOk()->getContent();

            $this->assertStringNotContainsString(self::API_KEY, $content, $page);
            $this->assertStringNotContainsString(self::API_SECRET, $content, $page);
            $this->assertStringNotContainsString($token, $content, $page);
        }

        $this->actingAs($this->admin)->get('/p/shipstation')->assertInertia(fn ($page) => $page
            ->where('connections.0.has_api_key', true)
            ->where('connections.0.webhook_url', fn ($url) => str_ends_with($url, '/TOKEN')));
    }

    public function test_disconnecting_removes_the_webhook_and_the_connection_and_keeps_orders_and_shipments(): void
    {
        $this->publicUrl();
        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.store'), $this->form());
        $connection = Connection::query()->sole();
        $this->mapStores($connection);
        $order = $this->order();
        $this->travel(31)->seconds();
        $this->artisan('shipstation:sync')->assertSuccessful();
        $this->shipstation->shipments = [$this->shipmentOf($order)];
        $this->shipNotify(null, $connection, (string) $connection->credential('webhook_token'))->assertOk();

        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.destroy', $connection))->assertRedirect(route('plg.shipstation.overview'));

        $this->assertSame(['76543'], $this->shipstation->unsubscribed);
        $this->assertSame(0, Connection::query()->count());
        $this->assertSame(0, Mapping::query()->count());
        $this->assertNotNull(Order::withoutGlobalScopes()->find($order->id));
        $this->assertSame(1, Shipment::withoutGlobalScopes()->where('order_id', $order->id)->count());
    }

    public function test_disconnecting_retries_when_shipstation_is_down_and_still_removes_the_connection_in_the_end(): void
    {
        $this->publicUrl();
        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.store'), $this->form());
        $connection = Connection::query()->sole();
        $this->shipstation->failNext('unsubscribe', new TransientError('ShipStation had a server error (HTTP 503).'), 10);

        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.destroy', $connection));

        // The sync queue runs every retry at once; after the last one the
        // connection goes regardless.
        $this->assertSame(0, Connection::query()->count());
        $this->assertSame(5, $this->shipstation->callsTo('unsubscribe'));
    }

    public function test_a_disconnecting_account_stops_receiving_webhooks_at_once(): void
    {
        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.store'), $this->form());
        $connection = Connection::query()->sole();
        $connection->update(['status' => Connection::DISCONNECTED]);

        $this->shipNotify(null, $connection, (string) $connection->credential('webhook_token'))->assertNotFound();
    }
}
