<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use App\Models\Order\Order;
use App\Models\Shipping\Shipment;
use Inventoros\Plugins\ShipStation\Kit\Models\DeadLetter;
use Inventoros\Plugins\ShipStation\Kit\Models\WebhookInboxEntry;
use Inventoros\Plugins\ShipStation\Support\Permissions;
use Inventoros\Plugins\ShipStation\Sync\Entities;
use Inventoros\Plugins\ShipStation\Tests\Concerns\ShipStationWorld;
use Inventoros\Plugins\ShipStation\Tests\Fakes\FakeShipStationClient;
use Inventoros\Plugins\ShipStation\Tests\TestCase;

/**
 * Who may see and change what, and two organizations with two ShipStation
 * accounts that never see or touch each other's data.
 */
final class PermissionsAndIsolationTest extends TestCase
{
    use ShipStationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapStores();
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/p/shipstation')->assertRedirect();
        $this->post(route('plg.shipstation.actions.connections.sync', $this->account), ['resource' => 'all'])->assertRedirect();
        $this->assertSame(0, $this->shipstation->callsTo('stores'));
    }

    public function test_a_member_without_the_permissions_sees_nothing_and_changes_nothing(): void
    {
        $user = $this->worker(['view_orders', 'edit_orders']);

        foreach (['/p/shipstation', '/p/shipstation/mappings', '/p/shipstation/activity'] as $page) {
            $this->actingAs($user)->get($page)->assertForbidden();
        }

        $this->actingAs($user)->post(route('plg.shipstation.actions.connections.sync', $this->account), ['resource' => 'all'])->assertForbidden();
        $this->actingAs($user)->post(route('plg.shipstation.actions.connections.store'), ['name' => 'x'])->assertForbidden();
        $this->actingAs($user)->post(route('plg.shipstation.actions.connections.push-order', $this->account), ['order_number' => 'x'])->assertForbidden();
    }

    public function test_view_only_users_see_the_pages_but_cannot_change_anything(): void
    {
        $viewer = $this->worker([Permissions::VIEW]);
        $order = $this->order();

        $this->actingAs($viewer)->get('/p/shipstation')->assertOk()->assertInertia(fn ($page) => $page->where('canManage', false));
        $this->actingAs($viewer)->get('/p/shipstation/mappings')->assertOk()->assertInertia(fn ($page) => $page->has('rows', 1));
        $this->actingAs($viewer)->get('/p/shipstation/activity')->assertOk();

        $this->actingAs($viewer)->post(route('plg.shipstation.actions.connections.sync', $this->account), ['resource' => 'all'])->assertForbidden();
        $this->actingAs($viewer)->post(route('plg.shipstation.actions.mappings.resync', $this->orderMapping($order)))->assertForbidden();
        $this->actingAs($viewer)->post(route('plg.shipstation.actions.mappings.reset', $this->mapping(Entities::WAREHOUSE, '2001')))->assertForbidden();
        $this->actingAs($viewer)->post(route('plg.shipstation.actions.connections.destroy', $this->account))->assertForbidden();
        $this->assertNotNull($this->account->fresh());
    }

    public function test_managers_can_act(): void
    {
        $manager = $this->worker([Permissions::MANAGE]);

        $this->actingAs($manager)->get('/p/shipstation')->assertOk()->assertInertia(fn ($page) => $page->where('canManage', true));
        $this->actingAs($manager)->post(route('plg.shipstation.actions.connections.sync', $this->account), ['resource' => 'stores'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, $this->shipstation->callsTo('stores'));
    }

    public function test_another_organization_cannot_read_or_change_this_ones_records(): void
    {
        $other = $this->makeOrganization('Other');
        $intruder = $this->makeUser($other, 'admin');
        $order = $this->order();
        $letter = DeadLetter::create([
            'organization_id' => $this->organization->id, 'connection_id' => $this->account->id, 'kind' => 'push_order',
            'payload' => ['job' => 'x', 'args' => []], 'error' => 'boom', 'failed_at' => now(),
        ]);

        $this->actingAs($intruder)->get('/p/shipstation')->assertOk()->assertInertia(fn ($page) => $page->has('connections', 0));
        $this->actingAs($intruder)->get('/p/shipstation/mappings?connection='.$this->account->id)->assertOk()->assertInertia(fn ($page) => $page->where('connection', null)->has('rows', 0));
        $this->actingAs($intruder)->get('/p/shipstation/activity?connection='.$this->account->id.'&tab=failed')->assertOk()->assertInertia(fn ($page) => $page->has('deadLetters', 0));

        $this->actingAs($intruder)->post(route('plg.shipstation.actions.connections.sync', $this->account), ['resource' => 'all'])->assertNotFound();
        $this->actingAs($intruder)->post(route('plg.shipstation.actions.connections.update', $this->account), ['name' => 'Mine'])->assertNotFound();
        $this->actingAs($intruder)->post(route('plg.shipstation.actions.connections.destroy', $this->account))->assertNotFound();
        $this->actingAs($intruder)->post(route('plg.shipstation.actions.mappings.link', $this->mapping(Entities::STORE, '12346')), ['warehouse_id' => 'default'])->assertNotFound();
        $this->actingAs($intruder)->post(route('plg.shipstation.actions.mappings.resync', $this->orderMapping($order)))->assertNotFound();
        $this->actingAs($intruder)->post(route('plg.shipstation.actions.failed.retry', $letter))->assertNotFound();

        // Pushing an order by number never finds another organization's order.
        $intruderAccount = $this->connect([], $other, $intruder, 'c1c2c3d4e5f60718293a4b5c6d7e8f90');
        $this->actingAs($intruder)->post(route('plg.shipstation.actions.connections.push-order', $intruderAccount), ['order_number' => $order->order_number])
            ->assertSessionHasErrors('order_number');

        $this->assertSame('Main account', $this->account->fresh()->name);
    }

    public function test_two_organizations_with_two_accounts_sync_independently(): void
    {
        $betaOrg = $this->makeOrganization('Beta');
        $betaAdmin = $this->makeUser($betaOrg, 'admin');
        $betaMain = $this->warehouse('Main', $betaOrg, true);
        $this->warehouse('Annex', $betaOrg);
        $betaBolt = $this->product('BOLT-1', 'Beta bolt', 40, $this->bin('B-01', $betaMain), $betaOrg);
        $betaAccount = $this->connect([], $betaOrg, $betaAdmin, 'd1d2c3d4e5f60718293a4b5c6d7e8f90', 'Beta account');
        $betaAccount->update(['credentials' => array_merge($betaAccount->credentials, ['webhook_token' => str_repeat('B', 40)])]);
        $betaShipStation = new FakeShipStationClient;
        $this->clients->accounts[$betaAccount->id] = $betaShipStation;
        $this->mapStores($betaAccount);

        // An Acme order goes to Acme's account only, a Beta order to Beta's.
        $acmeOrder = $this->order();
        $betaOrder = app(\App\Services\OrderService::class)->create([
            'customer_name' => 'Beta buyer', 'status' => 'processing', 'warehouse_id' => $betaMain->id,
            'items' => [['product_id' => $betaBolt->id, 'quantity' => 1, 'unit_price' => 4]],
        ], $betaAdmin);

        $this->assertSame([(string) $acmeOrder->id], array_map('strval', array_keys($this->shipstation->orders)));
        $this->assertSame([(string) $betaOrder->id], array_map('strval', array_keys($betaShipStation->orders)));

        // Acme's token does not open Beta's inbox.
        $this->shipNotify(null, $betaAccount, self::TOKEN)->assertStatus(401);

        // A shipment from Beta's account naming Acme's order is not Beta's
        // to record: Beta's connection never pushed it.
        $betaShipStation->shipments = [$this->shipmentOf($acmeOrder)];
        $this->shipNotify(null, $betaAccount, str_repeat('B', 40))->assertOk();
        $this->assertSame(0, Shipment::withoutGlobalScopes()->count());
        $this->assertSame($betaOrg->id, WebhookInboxEntry::query()->sole()->organization_id);

        // Beta's own shipment lands on Beta's order.
        $raw = $this->shipmentOf($acmeOrder, null, ['shipmentId' => 60001]);
        $raw['orderKey'] = (string) $betaOrder->id;
        $raw['shipmentItems'] = [array_merge($raw['shipmentItems'][0], ['lineItemKey' => (string) $betaOrder->items()->value('id'), 'sku' => 'BOLT-1', 'quantity' => 1])];
        $betaShipStation->shipments = [$raw];
        $this->shipNotify(['resource_url' => 'https://ssapi.shipstation.com/shipments?batchId=7', 'resource_type' => 'SHIP_NOTIFY'], $betaAccount, str_repeat('B', 40))->assertOk();

        $shipment = Shipment::withoutGlobalScopes()->sole();
        $this->assertSame($betaOrg->id, (int) $shipment->organization_id);
        $this->assertSame($betaOrder->id, (int) $shipment->order_id);
        $this->assertSame('processing', Order::withoutGlobalScopes()->find($acmeOrder->id)->status->value);
        $this->assertSame(0, $this->shipstation->callsTo('resource'));
    }
}
