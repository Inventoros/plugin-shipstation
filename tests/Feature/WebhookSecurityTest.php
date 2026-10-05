<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use App\Models\Shipping\Shipment;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\WebhookInboxEntry;
use Inventoros\Plugins\ShipStation\Tests\Concerns\ShipStationWorld;
use Inventoros\Plugins\ShipStation\Tests\TestCase;

/**
 * ShipStation webhooks are not signed. The inbox accepts a delivery only
 * with the connection's secret token in the URL and a ShipStation
 * shipments resource URL in the body, and what it records is fetched back
 * from ShipStation, never taken from the body.
 */
final class WebhookSecurityTest extends TestCase
{
    use ShipStationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapStores();
        $this->shipstation->shipments = [$this->shipmentOf($this->order())];
    }

    public function test_a_wrong_token_is_refused_and_nothing_is_stored_or_fetched(): void
    {
        $this->shipNotify(token: str_repeat('x', 40))->assertStatus(401);
        $this->shipNotify(token: substr(self::TOKEN, 0, 39).'X')->assertStatus(401);

        $this->assertSame(0, WebhookInboxEntry::query()->count());
        $this->assertSame(0, $this->shipstation->callsTo('resource'));
        $this->assertSame(0, Shipment::withoutGlobalScopes()->count());
    }

    public function test_a_missing_or_malformed_token_never_reaches_the_inbox(): void
    {
        $this->call('POST', '/webhooks/plugins/shipstation/'.$this->account->id, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertNotFound();
        $this->call('POST', '/webhooks/plugins/shipstation/'.$this->account->id.'/short', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertNotFound();

        $this->assertSame(0, WebhookInboxEntry::query()->count());
    }

    public function test_an_unknown_connection_is_a_404(): void
    {
        $other = clone $this->account;
        $other->id = $this->account->id + 999;

        $this->shipNotify(null, $other)->assertNotFound();
    }

    public function test_one_connections_token_does_not_open_another_connections_inbox(): void
    {
        $second = $this->connect([], null, null, 'b1b2c3d4e5f60718293a4b5c6d7e8f90', 'Second account');
        $second->update(['credentials' => array_merge($second->credentials, ['webhook_token' => str_repeat('Z', 40)])]);

        $this->shipNotify(null, $second, self::TOKEN)->assertStatus(401);
        $this->assertSame(0, WebhookInboxEntry::query()->count());
    }

    public function test_a_resource_url_outside_shipstation_is_refused_and_never_fetched(): void
    {
        foreach ([
            'https://attacker.example.com/shipments?batchId=1',
            'https://ssapi.shipstation.com.attacker.example.com/shipments?batchId=1',
            'http://ssapi.shipstation.com/shipments?batchId=1',
            'https://ssapi.shipstation.com/orders?orderStatus=awaiting_shipment',
            'https://ssapi.shipstation.com/shipments',
        ] as $url) {
            $this->shipNotify(['resource_url' => $url, 'resource_type' => 'SHIP_NOTIFY'])->assertStatus(400);
        }

        $this->assertSame(0, WebhookInboxEntry::query()->count());
        $this->assertSame(0, $this->shipstation->callsTo('resource'));
    }

    public function test_the_body_is_never_trusted_only_the_fetched_shipment_is(): void
    {
        // A forged body with shipment data in it: only the URL is used, and
        // the shipment recorded is what ShipStation returns for it.
        $this->shipNotify([
            'resource_url' => 'https://ssapi.shipstation.com/shipments?batchId=12345678',
            'resource_type' => 'SHIP_NOTIFY',
            'shipments' => [['shipmentId' => 1, 'trackingNumber' => 'FORGED']],
        ])->assertOk();

        $this->assertSame('9400111899223197428490', Shipment::withoutGlobalScopes()->sole()->tracking_number);
        $this->assertStringNotContainsString('FORGED', WebhookInboxEntry::query()->sole()->payload, 'only the URL and type are stored');
    }

    public function test_other_event_types_are_acknowledged_and_dropped(): void
    {
        $this->shipNotify(['resource_url' => 'https://ssapi.shipstation.com/orders?importBatch=1', 'resource_type' => 'ORDER_NOTIFY'])
            ->assertOk()->assertJson(['message' => 'Event not handled.']);

        $this->assertSame(0, WebhookInboxEntry::query()->count());
    }

    public function test_a_body_that_is_not_json_is_refused(): void
    {
        $this->shipNotify('resource_url=https://ssapi.shipstation.com/shipments?batchId=1')->assertStatus(400);
        $this->shipNotify(str_repeat('{"a":1}', 4000))->assertStatus(400);
    }

    public function test_deliveries_wait_in_the_inbox_while_the_connection_cannot_sync(): void
    {
        Connection::query()->whereKey($this->account->id)->update(['status' => Connection::ERROR]);

        $this->shipNotify()->assertOk();

        $this->assertSame(WebhookInboxEntry::RECEIVED, WebhookInboxEntry::query()->sole()->status);
        $this->assertSame(0, Shipment::withoutGlobalScopes()->count());

        Connection::query()->whereKey($this->account->id)->update(['status' => Connection::CONNECTED]);
        WebhookInboxEntry::query()->update(['updated_at' => now()->subMinutes(5)]);
        $this->artisan('shipstation:sync')->assertSuccessful();

        $this->assertSame(WebhookInboxEntry::PROCESSED, WebhookInboxEntry::query()->sole()->status);
        $this->assertSame(1, Shipment::withoutGlobalScopes()->count());
    }
}
