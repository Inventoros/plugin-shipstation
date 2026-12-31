<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Inventory\StockAdjustment;
use App\Services\OrderService;
use App\Services\Shipping\ShipmentService;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\ShipStation\Jobs\PushOrder;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\Mapping;
use Inventoros\Plugins\ShipStation\Kit\Models\OutboxEntry;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncLog;
use Inventoros\Plugins\ShipStation\Sync\OrderPusher;
use Inventoros\Plugins\ShipStation\Tests\Concerns\ShipStationWorld;
use Inventoros\Plugins\ShipStation\Tests\TestCase;

/**
 * Orders go to ShipStation through POST /orders/createorder, idempotent by
 * orderKey: when they become ready, again when they change, cancelled when
 * they are cancelled, never twice for the same state.
 */
final class OrderPushTest extends TestCase
{
    use ShipStationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapStores();
    }

    public function test_a_processing_order_is_pushed_once_with_its_lines_ship_to_store_and_warehouse(): void
    {
        $order = $this->order();

        $this->assertCount(1, $this->shipstation->orders);
        $sent = $this->shipstation->orders[(string) $order->id];
        $payload = $sent['payload'];
        [$boltLine, $widgetLine] = $this->lineIds($order);

        $this->assertSame((string) $order->id, $payload['orderKey']);
        $this->assertSame($order->order_number, $payload['orderNumber']);
        $this->assertSame('awaiting_shipment', $payload['orderStatus']);
        $this->assertSame(['name' => 'Jane Doe', 'company' => null, 'street1' => '55 King St W', 'street2' => null, 'city' => 'Toronto', 'state' => 'ON', 'postalCode' => 'M5K 1A2', 'country' => 'CA', 'phone' => '4165550199'], $payload['shipTo']);
        $this->assertSame('jane@example.com', $payload['customerEmail']);

        $this->assertSame((string) $boltLine, $payload['items'][0]['lineItemKey']);
        $this->assertSame('BOLT-1', $payload['items'][0]['sku']);
        $this->assertSame(2, $payload['items'][0]['quantity']);
        $this->assertArrayNotHasKey('weight', $payload['items'][0], 'unknown weights are left to ShipStation');
        $this->assertSame((string) $widgetLine, $payload['items'][1]['lineItemKey']);
        $this->assertSame(3, $payload['items'][1]['quantity']);
        $this->assertSame(12.5, $payload['items'][1]['unitPrice']);
        $this->assertSame(['value' => 8.0, 'units' => 'ounces'], $payload['items'][1]['weight'], '0.5 lb');

        $this->assertSame(12345, $payload['advancedOptions']['storeId'], 'Main has no store of its own: the default store');
        $this->assertSame(2001, $payload['advancedOptions']['warehouseId']);

        $mapping = $this->orderMapping($order);
        $this->assertTrue($mapping->isMapped());
        $this->assertSame($order->id, $mapping->internal_id);
        $this->assertSame($sent['order_id'], $mapping->meta('ss_order_id'));
        $this->assertSame('awaiting_shipment', $mapping->meta('ss_status'));
    }

    public function test_the_uk_country_alias_is_sent_as_gb(): void
    {
        $this->customer->update(['shipping_country' => 'UK']);
        $order = $this->order();
        $this->assertSame('GB', $this->shipstation->orders[(string) $order->id]['payload']['shipTo']['country']);
    }

    public function test_product_metadata_accepts_singular_weight_units(): void
    {
        $this->widget->update(['metadata' => ['weight' => 0.5, 'weight_unit' => ' Pound ']]);
        $order = $this->order([[$this->widget, 2]]);
        $payload = $this->shipstation->orders[(string) $order->id]['payload'];
        $this->assertSame(8.0, $payload['items'][0]['weight']['value']);
        $this->assertSame(16.0, $payload['weight']['value']);
    }

    public function test_variant_weights_are_converted_to_ounces(): void
    {
        $order = $this->order([[$this->tee, 2, $this->teeS]]);

        $item = $this->shipstation->orders[(string) $order->id]['payload']['items'][0];
        $this->assertSame('TEE-S', $item['sku']);
        $this->assertSame('T-shirt / S', $item['name']);
        $this->assertSame(['value' => 7.05, 'units' => 'ounces'], $item['weight'], '200 g');
        $this->assertSame(['value' => 14.1, 'units' => 'ounces'], $this->shipstation->orders[(string) $order->id]['payload']['weight']);
    }

    public function test_pushing_the_same_order_again_never_creates_a_second_shipstation_order(): void
    {
        $order = $this->order();

        // Every way a push can repeat: the hook firing again, a manual push,
        // a retry from the failed list.
        $order->update(['notes' => 'Leave at the door']);
        $order->update(['notes' => 'Leave at the door']);
        dispatch(new PushOrder($this->account->id, $order->id, force: true));
        dispatch(new PushOrder($this->account->id, $order->id));

        $this->assertCount(1, $this->shipstation->orders, 'one ShipStation order per orderKey');
        $this->assertSame(1, Mapping::query()->where('entity', 'order')->count());
        $this->assertSame('Leave at the door', $this->shipstation->orders[(string) $order->id]['payload']['internalNotes']);
    }

    public function test_an_unchanged_order_is_not_sent_again(): void
    {
        $order = $this->order();
        $writes = $this->shipstation->callsTo('createOrder');

        $order->touch();
        $order->update(['status' => OrderStatus::PROCESSING]);

        $this->assertSame($writes, $this->shipstation->callsTo('createOrder'));
    }

    public function test_an_updated_order_is_pushed_again_under_the_same_key(): void
    {
        $order = $this->order();

        // An edit the way the order form saves one: new lines, new totals.
        DB::transaction(function () use ($order) {
            $orders = app(OrderService::class);
            $locked = $order->fresh();
            $orders->replaceItems($locked, [['product_id' => $this->bolt->id, 'quantity' => 4, 'unit_price' => 4]], $this->admin);
            $orders->recalculateTotals($locked, null, null, 0, 0);
            $locked->save();
        });

        $sent = $this->shipstation->orders[(string) $order->id];
        $this->assertSame(2, $sent['writes']);
        $this->assertCount(1, $sent['payload']['items']);
        $this->assertSame(4, $sent['payload']['items'][0]['quantity']);
        $this->assertCount(1, $this->shipstation->orders);
    }

    public function test_a_cancelled_order_is_cancelled_in_shipstation_once(): void
    {
        $order = $this->order();

        app(OrderService::class)->cancel($order->fresh(), $this->admin);
        dispatch(new PushOrder($this->account->id, $order->id));

        $sent = $this->shipstation->orders[(string) $order->id];
        $this->assertSame('cancelled', $sent['status']);
        $this->assertSame('cancelled', $sent['payload']['orderStatus']);
        $this->assertSame(2, $sent['writes'], 'pushed, then cancelled once');
        $this->assertSame('cancelled', $this->orderMapping($order)->meta('ss_status'));
    }

    public function test_a_deleted_order_is_cancelled_in_shipstation(): void
    {
        $order = $this->order();

        app(OrderService::class)->restockForDeletion($order->fresh(), $this->admin);
        $order->fresh()->delete();

        $this->assertSame('cancelled', $this->shipstation->orders[(string) $order->id]['status']);
    }

    public function test_cancellations_can_be_kept_out_of_shipstation(): void
    {
        $this->account->update(['settings' => array_merge($this->account->settings, ['push_cancellations' => false])]);
        $order = $this->order();

        app(OrderService::class)->cancel($order->fresh(), $this->admin);

        $this->assertSame('awaiting_shipment', $this->shipstation->orders[(string) $order->id]['status']);
    }

    public function test_a_cancelled_order_that_was_never_pushed_is_not_sent(): void
    {
        $order = $this->order(status: 'pending');

        app(OrderService::class)->cancel($order->fresh(), $this->admin);

        $this->assertSame([], $this->shipstation->orders);
    }

    public function test_pending_orders_wait_for_processing_under_the_default_trigger(): void
    {
        $order = $this->order(status: 'pending');
        $this->assertSame([], $this->shipstation->orders);

        app(OrderService::class)->transitionStatus($order->fresh(), OrderStatus::PROCESSING);

        $this->assertArrayHasKey((string) $order->id, $this->shipstation->orders);
    }

    public function test_orders_waiting_for_approval_are_pushed_only_once_approved(): void
    {
        $this->account->update(['settings' => array_merge($this->account->settings, ['push_trigger' => 'approved'])]);
        $order = $this->order(status: 'pending', data: ['approval_status' => 'pending']);

        dispatch(new PushOrder($this->account->id, $order->id, force: true));
        $this->assertSame([], $this->shipstation->orders, 'not even a forced push sends an unapproved order');
        $this->assertStringContainsString('waiting for approval', SyncLog::query()->latest('id')->value('message'));

        app(OrderService::class)->approve($order->fresh(), $this->admin);

        $this->assertArrayHasKey((string) $order->id, $this->shipstation->orders, 'approved pending orders go under the "approved" trigger');
    }

    public function test_the_manual_trigger_pushes_only_on_request(): void
    {
        $this->account->update(['settings' => array_merge($this->account->settings, ['push_trigger' => 'manual'])]);
        $order = $this->order();
        $this->assertSame([], $this->shipstation->orders);

        $this->actingAs($this->admin)
            ->post(route('plg.shipstation.actions.connections.push-order', $this->account), ['order_number' => $order->order_number])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertArrayHasKey((string) $order->id, $this->shipstation->orders);
    }

    public function test_only_mapped_warehouses_leaves_other_orders_to_core_shipping(): void
    {
        $this->account->update(['settings' => array_merge($this->account->settings, ['only_mapped_warehouses' => true])]);
        $third = $this->warehouse('Overflow');

        $elsewhere = $this->order(data: ['warehouse_id' => $third->id]);
        $main = $this->order([[$this->bolt, 1]]);

        $this->assertArrayNotHasKey((string) $elsewhere->id, $this->shipstation->orders);
        $this->assertArrayHasKey((string) $main->id, $this->shipstation->orders);
    }

    public function test_annex_orders_go_to_the_annex_store_and_ship_from_the_annex(): void
    {
        $order = $this->order([[$this->widget, 1]], data: ['warehouse_id' => $this->annex->id]);

        $advanced = $this->shipstation->orders[(string) $order->id]['payload']['advancedOptions'];
        $this->assertSame(12346, $advanced['storeId']);
        $this->assertSame(2002, $advanced['warehouseId']);
    }

    public function test_an_order_already_shipping_from_inventoros_is_not_sent(): void
    {
        $this->account->update(['settings' => array_merge($this->account->settings, ['push_trigger' => 'manual'])]);
        $order = $this->order();
        app(ShipmentService::class)->create($order->fresh(), ['carrier' => 'manual', 'carrier_name' => 'UPS', 'tracking_number' => '1Z999'], $this->admin);

        $this->assertSame(OrderPusher::SKIPPED, app(OrderPusher::class)->push($this->account, $order->id, null, force: true));
        $this->assertSame([], $this->shipstation->orders);
        $this->assertStringContainsString('already has a shipment in Inventoros', SyncLog::query()->latest('id')->value('message'));
    }

    public function test_an_order_shipped_from_inventoros_after_the_push_is_marked_shipped_in_shipstation(): void
    {
        $order = $this->order();
        $shipments = app(ShipmentService::class);

        $shipment = $shipments->create($order->fresh(), ['carrier' => 'manual', 'carrier_name' => 'UPS', 'tracking_number' => '1Z999AA10123456784'], $this->admin);
        $shipments->markShipped($shipment, $this->admin);

        $this->assertSame(OrderStatus::SHIPPED, $order->fresh()->status);
        $this->assertCount(1, $this->shipstation->markedShipped);
        $marked = $this->shipstation->markedShipped[0];
        $this->assertSame((int) $this->orderMapping($order)->meta('ss_order_id'), $marked['orderId']);
        $this->assertSame('ups', $marked['carrierCode']);
        $this->assertSame('1Z999AA10123456784', $marked['trackingNumber']);
        $this->assertFalse($marked['notifyCustomer']);

        $order->fresh()->touch();
        dispatch(new PushOrder($this->account->id, $order->id));
        $this->assertCount(1, $this->shipstation->markedShipped, 'once');
    }

    public function test_pushing_never_moves_stock(): void
    {
        $ledger = StockAdjustment::query()->count();
        $order = $this->order();
        $afterOrder = StockAdjustment::query()->count();
        $bolt = $this->bolt->fresh()->stock;

        dispatch(new PushOrder($this->account->id, $order->id, force: true));
        app(OrderService::class)->cancel($order->fresh(), $this->admin);
        $afterCancel = StockAdjustment::query()->count();
        dispatch(new PushOrder($this->account->id, $order->id, force: true));

        $this->assertSame($ledger + 2, $afterOrder, 'the order itself booked its two lines');
        $this->assertSame($afterCancel, StockAdjustment::query()->count(), 'pushing adds no ledger rows');
        $this->assertSame($bolt + 2, $this->bolt->fresh()->stock, 'only core cancel restocked');
    }

    public function test_changes_while_paused_wait_in_the_outbox(): void
    {
        $this->account->update(['paused_until' => now()->addMinutes(10)]);
        Connection::query()->whereKey($this->account->id)->update(['paused_until' => now()->addMinutes(10)]);

        $order = $this->order();

        $this->assertSame([], $this->shipstation->orders);
        $this->assertSame(1, OutboxEntry::query()->where('subject', 'o'.$order->id)->count());

        $this->account->refresh()->update(['paused_until' => null]);
        $this->artisan('shipstation:sync')->assertSuccessful();

        $this->assertArrayHasKey((string) $order->id, $this->shipstation->orders);
        $this->assertSame(0, OutboxEntry::query()->count());
    }
}
