<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use App\Jobs\WebhookDeliveryJob;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Plugins\PluginWebhookEventRegistry;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inventoros\Plugins\ShipStation\Jobs\PushOrder;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Support\Permissions;
use Inventoros\Plugins\ShipStation\Tests\Concerns\ShipStationWorld;
use Inventoros\Plugins\ShipStation\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

/**
 * The shipstation_sync_status MCP tool and the shipstation.shipment_imported
 * and shipstation.sync_failed webhook events.
 */
final class McpAndEventsTest extends TestCase
{
    use ShipStationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapStores();
    }

    private function rpc(string $method, array $params = []): TestResponse
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params === [] ? (object) [] : $params,
        ])->assertOk();
    }

    /**
     * @return array<int, string>
     */
    private function toolNames(): array
    {
        $names = [];
        $cursor = null;
        $pages = 0;

        do {
            $response = $this->rpc('tools/list', $cursor === null ? [] : ['cursor' => $cursor]);
            $names = array_merge($names, collect($response->json('result.tools'))->pluck('name')->all());
            $cursor = $response->json('result.nextCursor');
        } while ($cursor !== null && ++$pages < 20);

        return $names;
    }

    public function test_the_status_tool_reports_this_organizations_connections(): void
    {
        $this->order();
        $viewer = $this->worker([Permissions::VIEW]);
        Sanctum::actingAs($viewer, ['*']);
        $this->connect([], $this->makeOrganization('Other'), null, 'e1e2c3d4e5f60718293a4b5c6d7e8f90', 'Other account');

        $this->assertContains('shipstation_sync_status', $this->toolNames());

        $response = $this->rpc('tools/call', ['name' => 'shipstation_sync_status', 'arguments' => (object) []]);
        $payload = json_decode((string) $response->json('result.content.0.text'), true);

        $this->assertCount(1, $payload['connections']);
        $this->assertSame('Main account', $payload['connections'][0]['name']);
        $this->assertSame('healthy', $payload['connections'][0]['state']);
        $this->assertSame(1, $payload['connections'][0]['orders_pushed']);
        $this->assertSame(0, $payload['connections'][0]['shipments_imported']);
        $this->assertArrayHasKey('queue_depth', $payload['connections'][0]);
        $this->assertArrayHasKey('error_rate', $payload['connections'][0]);
        $this->assertStringNotContainsString(self::API_SECRET, (string) $response->getContent());
        $this->assertStringNotContainsString(self::TOKEN, (string) $response->getContent());
    }

    public function test_the_status_tool_is_hidden_from_users_without_the_permission(): void
    {
        Sanctum::actingAs($this->worker(['view_orders']), ['*']);

        $this->assertNotContains('shipstation_sync_status', $this->toolNames());
    }

    public function test_both_webhook_events_are_registered(): void
    {
        $registry = app(PluginWebhookEventRegistry::class);

        $this->assertTrue($registry->has('shipstation.shipment_imported'));
        $this->assertTrue($registry->has('shipstation.sync_failed'));
    }

    public function test_a_recorded_shipment_is_announced_to_subscribed_webhooks(): void
    {
        Queue::fake([WebhookDeliveryJob::class]);
        $this->subscribe(['shipstation.shipment_imported']);
        $order = $this->order();
        $this->shipstation->shipments = [$this->shipmentOf($order)];

        $this->shipNotify()->assertOk();

        $delivery = WebhookDelivery::query()->where('event', 'shipstation.shipment_imported')->sole();
        $this->assertSame('50001', $delivery->payload['data']['shipstation_shipment_id']);
        $this->assertSame($order->order_number, $delivery->payload['data']['order_number']);
        $this->assertSame('9400111899223197428490', $delivery->payload['data']['tracking_number']);
        $this->assertSame('USPS', $delivery->payload['data']['carrier']);
        Queue::assertPushed(WebhookDeliveryJob::class);
    }

    public function test_a_failure_that_gives_up_is_announced(): void
    {
        Queue::fake([WebhookDeliveryJob::class]);
        $this->subscribe(['shipstation.sync_failed']);
        $this->account->update(['settings' => array_merge($this->account->settings, ['push_trigger' => 'manual'])]);
        $order = $this->order();
        $this->shipstation->failNext('createOrder', new PermanentError('ShipStation rejected the request (HTTP 400): shipTo.country is invalid.'));

        dispatch(new PushOrder($this->account->id, $order->id, true));

        $delivery = WebhookDelivery::query()->where('event', 'shipstation.sync_failed')->sole();
        $this->assertSame('push_order', $delivery->payload['data']['kind']);
        $this->assertStringContainsString('shipTo.country', $delivery->payload['data']['error']);
    }

    /**
     * @param  array<int, string>  $events
     */
    private function subscribe(array $events): void
    {
        Webhook::create([
            'organization_id' => $this->organization->id,
            'created_by' => $this->admin->id,
            'name' => 'Ops',
            'url' => 'https://hooks.example.com/inventoros',
            'events' => $events,
            'is_active' => true,
        ]);
    }
}
