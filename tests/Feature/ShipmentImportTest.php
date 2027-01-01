<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\ShipmentStatus;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Models\Shipping\Shipment;
use App\Models\Shipping\ShipmentItem;
use App\Services\OrderService;
use App\Services\Shipping\ShipmentService;
use Inventoros\Plugins\ShipStation\Jobs\RunSync;
use Inventoros\Plugins\ShipStation\Kit\Jobs\DeadLetterQueue;
use Inventoros\Plugins\ShipStation\Kit\Models\DeadLetter;
use Inventoros\Plugins\ShipStation\Kit\Models\Mapping;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncRun;
use Inventoros\Plugins\ShipStation\Kit\Models\WebhookInboxEntry;
use Inventoros\Plugins\ShipStation\Sync\Entities;
use Inventoros\Plugins\ShipStation\Sync\ShipmentImporter;
use Inventoros\Plugins\ShipStation\ShipStation\Normalizer;
use Inventoros\Plugins\ShipStation\Tests\Concerns\ShipStationWorld;
use Inventoros\Plugins\ShipStation\Tests\TestCase;

/**
 * ShipStation shipments (SHIP_NOTIFY webhooks and the polling fallback)
 * become core shipments through ShipmentService, exactly once, and move
 * the order through core's own status rules. Stock never moves.
 */
final class ShipmentImportTest extends TestCase
{
    use ShipStationWorld;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapStores();
        $this->order = $this->order();
    }

    public function test_a_late_pacific_label_keeps_its_timestamp_when_utc_has_rolled_over(): void
    {
        $this->shipstation->shipments = [$this->shipmentOf($this->order, overrides: [
            'createDate' => '2026-10-02T21:15:42.0000000', 'shipDate' => '2026-10-02',
        ])];
        $this->shipNotify()->assertOk();
        $shipment = Shipment::withoutGlobalScopes()->where('order_id', $this->order->id)->sole();

        $this->assertSame('2026-10-03 04:15:42', $shipment->shipped_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_a_ship_notify_webhook_records_the_shipment_and_ships_the_order(): void
    {
        $this->shipstation->shipments = [$this->shipmentOf($this->order)];

        $this->shipNotify()->assertOk()->assertJson(['message' => 'Received.']);

        $shipment = Shipment::withoutGlobalScopes()->where('order_id', $this->order->id)->sole();
        $this->assertSame('manual', $shipment->carrier);
        $this->assertSame('USPS', $shipment->carrier_name);
        $this->assertSame('USPS Priority Mail', $shipment->service);
        $this->assertSame('9400111899223197428490', $shipment->tracking_number);
        $this->assertStringContainsString('9400111899223197428490', (string) $shipment->tracking_url, 'core builds the USPS tracking link');
        $this->assertSame('7.95', $shipment->cost);
        $this->assertSame('24.00', $shipment->weight_oz);
        $this->assertSame('12.00', $shipment->length_in);
        $this->assertSame(ShipmentStatus::SHIPPED, $shipment->status);
        $this->assertSame($this->main->id, $shipment->warehouse_id, 'ShipStation warehouse 2001 is Main');
        $this->assertSame($this->admin->id, $shipment->created_by);
        $this->assertSame('2026-10-02 16:15:42', $shipment->shipped_at->utc()->format('Y-m-d H:i:s'), '09:15 Pacific');
        $this->assertSame(5, (int) ShipmentItem::query()->where('shipment_id', $shipment->id)->sum('quantity'));

        $this->assertSame(OrderStatus::SHIPPED, $this->order->fresh()->status);
        $this->assertSame(WebhookInboxEntry::PROCESSED, WebhookInboxEntry::query()->sole()->status);
        $this->assertSame($shipment->id, $this->mapping(Entities::SHIPMENT, '50001')->internal_id);
        $this->assertSame(1, (int) $this->orderMapping($this->order)->meta('imported_shipments'));

        // ShipStation is not told back about a shipment it made.
        $this->assertSame([], $this->shipstation->markedShipped);
        $this->assertSame(1, $this->shipstation->callsTo('resource'));
    }

    public function test_the_resource_url_is_fetched_with_the_shipment_items(): void
    {
        $this->shipstation->shipments = [$this->shipmentOf($this->order)];

        $this->shipNotify()->assertOk();

        $call = collect($this->shipstation->calls)->firstWhere(0, 'resource');
        $this->assertStringStartsWith('https://ssapi.shipstation.com/shipments?batchId=12345678', $call[1][0]);
    }

    public function test_a_duplicate_ship_notify_records_the_shipment_exactly_once(): void
    {
        $this->shipstation->shipments = [$this->shipmentOf($this->order)];

        $this->shipNotify()->assertOk()->assertJson(['message' => 'Received.']);
        $this->shipNotify()->assertOk()->assertJson(['message' => 'Already received.']);

        $this->assertSame(1, Shipment::withoutGlobalScopes()->count());
        $this->assertSame(1, WebhookInboxEntry::query()->count());
        $this->assertSame(1, $this->shipstation->callsTo('resource'), 'the duplicate is not even fetched');
    }

    public function test_a_second_notification_and_the_poll_for_the_same_shipment_change_nothing(): void
    {
        $this->shipstation->shipments = [$this->shipmentOf($this->order)];

        $this->shipNotify()->assertOk();
        // A different batch URL that returns the same shipment, then the poll.
        $this->shipNotify(['resource_url' => 'https://ssapi.shipstation.com/shipments?batchId=99999999', 'resource_type' => 'SHIP_NOTIFY'])->assertOk();
        dispatch(new RunSync($this->account->id, ['shipments'], 'incremental'));

        $this->assertSame(1, Shipment::withoutGlobalScopes()->count());
        $this->assertSame(1, Mapping::query()->where('entity', Entities::SHIPMENT)->count());
        $this->assertSame(OrderStatus::SHIPPED, $this->order->fresh()->status);
    }

    public function test_two_imports_racing_on_one_shipment_create_one(): void
    {
        $raw = Normalizer::shipment($this->shipmentOf($this->order));
        $importer = app(ShipmentImporter::class);

        // The second worker read "not imported yet" before the first wrote:
        // its claim hits the unique mapping index inside its transaction.
        Mapping::create([
            'organization_id' => $this->organization->id,
            'connection_id' => $this->account->id,
            'entity' => Entities::SHIPMENT,
            'external_id' => 'racing',
            'status' => Mapping::PENDING,
        ]);
        $raw['id'] = 'racing';

        $this->assertSame(ShipmentImporter::DUPLICATE, $importer->import($this->account, $raw));
        $this->assertSame(0, Shipment::withoutGlobalScopes()->count(), 'the losing transaction rolled back');
    }

    public function test_importing_a_shipment_never_moves_stock(): void
    {
        $ledger = StockAdjustment::query()->count();
        $stock = [$this->bolt->fresh()->stock, $this->widget->fresh()->stock];
        $bins = ProductLocationStock::query()->orderBy('id')->pluck('quantity', 'id')->all();
        $this->assertSame(8, $stock[0], 'stock left at order creation');

        $this->shipstation->shipments = [$this->shipmentOf($this->order)];
        $this->shipNotify()->assertOk();

        $this->assertSame($ledger, StockAdjustment::query()->count());
        $this->assertSame($stock, [$this->bolt->fresh()->stock, $this->widget->fresh()->stock]);
        $this->assertSame($bins, ProductLocationStock::query()->orderBy('id')->pluck('quantity', 'id')->all());
        $this->assertSame(8, (int) ProductLocationStock::query()->where('product_id', $this->bolt->id)->sum('quantity'), 'SUM(bins) still equals stock');
    }

    public function test_partial_shipments_record_their_own_lines_and_the_order_ships_with_the_last(): void
    {
        $first = $this->shipmentOf($this->order, [0 => 2, 1 => 1], ['shipmentId' => 50011, 'trackingNumber' => '1Z0001']);
        $second = $this->shipmentOf($this->order, [1 => 2], ['shipmentId' => 50012, 'trackingNumber' => '1Z0002', 'carrierCode' => 'ups', 'serviceCode' => 'ups_ground']);
        [$boltLine, $widgetLine] = $this->lineIds($this->order);

        $this->shipstation->shipments = [$first];
        $this->shipNotify(['resource_url' => 'https://ssapi.shipstation.com/shipments?batchId=1', 'resource_type' => 'SHIP_NOTIFY'])->assertOk();

        $this->assertSame(OrderStatus::PROCESSING, $this->order->fresh()->status, 'partly shipped');
        $this->assertSame([$boltLine => 0, $widgetLine => 2], app(ShipmentService::class)->remainingQuantities($this->order->fresh()));
        $this->assertSame('awaiting_shipment', $this->orderMapping($this->order)->meta('ss_status'));

        $this->shipstation->shipments = [$second];
        $this->shipNotify(['resource_url' => 'https://ssapi.shipstation.com/shipments?batchId=2', 'resource_type' => 'SHIP_NOTIFY'])->assertOk();

        $this->assertSame(OrderStatus::SHIPPED, $this->order->fresh()->status);
        $this->assertSame(2, Shipment::withoutGlobalScopes()->where('order_id', $this->order->id)->count());
        $ups = Shipment::withoutGlobalScopes()->where('tracking_number', '1Z0002')->sole();
        $this->assertSame('UPS', $ups->carrier_name);
        $this->assertSame([$widgetLine => 2], ShipmentItem::query()->where('shipment_id', $ups->id)->pluck('quantity', 'order_item_id')->map(fn ($q) => (int) $q)->all());
        $this->assertSame(2, (int) $this->orderMapping($this->order)->meta('imported_shipments'));
        $this->assertSame([], $this->shipstation->markedShipped);
    }

    public function test_lines_are_matched_by_sku_when_shipstation_drops_the_line_key(): void
    {
        $raw = $this->shipmentOf($this->order);
        foreach ($raw['shipmentItems'] as &$item) {
            $item['lineItemKey'] = null;
        }
        unset($item);
        $this->shipstation->shipments = [$raw];

        $this->shipNotify()->assertOk();

        $this->assertSame(OrderStatus::SHIPPED, $this->order->fresh()->status);
    }

    public function test_a_shipment_with_more_than_is_left_records_what_fits_and_warns(): void
    {
        $this->shipstation->shipments = [$this->shipmentOf($this->order, [0 => 5, 1 => 3])];

        $this->shipNotify()->assertOk();

        $shipment = Shipment::withoutGlobalScopes()->sole();
        $this->assertSame(5, (int) ShipmentItem::query()->where('shipment_id', $shipment->id)->sum('quantity'));
        $this->assertTrue(\Inventoros\Plugins\ShipStation\Kit\Models\SyncLog::query()->where('level', 'warning')->where('message', 'like', '%3 more unit(s)%')->exists());
    }

    public function test_voided_labels_and_return_labels_are_not_recorded(): void
    {
        $this->shipstation->shipments = [
            $this->shipmentOf($this->order, null, ['shipmentId' => 50021, 'voided' => true, 'voidDate' => '2026-10-02T10:00:00.0000000']),
            $this->shipmentOf($this->order, null, ['shipmentId' => 50022, 'isReturnLabel' => true]),
        ];

        $this->shipNotify()->assertOk();

        $this->assertSame(0, Shipment::withoutGlobalScopes()->count());
        $this->assertSame(OrderStatus::PROCESSING, $this->order->fresh()->status);
    }

    public function test_a_label_voided_after_it_was_recorded_is_flagged_for_review(): void
    {
        $this->shipstation->shipments = [$this->shipmentOf($this->order)];
        $this->shipNotify()->assertOk();

        $this->shipstation->shipments = [$this->shipmentOf($this->order, null, ['voided' => true])];
        dispatch(new RunSync($this->account->id, ['shipments'], 'manual'));

        $this->assertSame(ShipmentStatus::SHIPPED, Shipment::withoutGlobalScopes()->sole()->status, 'a shipped shipment is not changed automatically');
        $this->assertTrue((bool) $this->mapping(Entities::SHIPMENT, '50001')->meta('voided'));
        $this->assertTrue(\Inventoros\Plugins\ShipStation\Kit\Models\SyncLog::query()->where('action', 'void')->exists());
    }

    public function test_shipments_of_orders_that_did_not_come_from_inventoros_are_left_alone(): void
    {
        $this->shipstation->shipments = [$this->shipmentOf($this->order, null, ['orderKey' => 'ebay-778899', 'shipmentId' => 50031])];

        $this->shipNotify()->assertOk();

        $this->assertSame(0, Shipment::withoutGlobalScopes()->count());
        $this->assertNull($this->mapping(Entities::SHIPMENT, '50031'));
    }

    public function test_a_shipment_of_a_cancelled_order_fails_into_the_failed_list_once_and_can_be_retried(): void
    {
        app(OrderService::class)->cancel($this->order->fresh(), $this->admin);
        $this->shipstation->shipments = [$this->shipmentOf($this->order)];

        $this->shipNotify()->assertOk();
        dispatch(new RunSync($this->account->id, ['shipments'], 'incremental'));
        dispatch(new RunSync($this->account->id, ['shipments'], 'incremental'));

        $this->assertSame(0, Shipment::withoutGlobalScopes()->count());
        $letter = DeadLetter::query()->sole();
        $this->assertSame('import_shipments', $letter->kind);
        $this->assertStringContainsString('cancelled in Inventoros', $letter->error);
        $this->assertSame(SyncRun::FAILED, SyncRun::query()->where('type', 'webhook')->value('status'), 'its only shipment failed');

        // Retrying while the cause remains keeps it in the list.
        app(DeadLetterQueue::class)->retry($letter, $this->admin->id);
        $this->assertSame(1, DeadLetter::query()->whereNull('resolved_at')->count());
    }

    public function test_the_poll_imports_what_the_webhook_missed_and_advances_its_cursor(): void
    {
        $other = $this->order([[$this->bolt, 1]]);
        $this->shipstation->shipments = [
            $this->shipmentOf($this->order, null, ['shipDate' => '2026-10-02']),
            $this->shipmentOf($other, null, ['shipmentId' => 50041, 'shipDate' => '2026-10-03', 'createDate' => '2026-10-03T08:00:00.0000000']),
        ];

        $this->artisan('shipstation:sync')->assertSuccessful();

        $this->assertSame(2, Shipment::withoutGlobalScopes()->count());
        $this->assertSame(OrderStatus::SHIPPED, $other->fresh()->status);
        $call = collect($this->shipstation->calls)->firstWhere(0, 'shipments');
        $this->assertSame('2026-01-01', $call[1][0]['shipDateStart'], 'first poll starts at shipments_since');

        $this->shipstation->calls = [];
        $this->artisan('shipstation:sync')->assertSuccessful();
        $call = collect($this->shipstation->calls)->firstWhere(0, 'shipments');
        $this->assertSame('2026-10-02', $call[1][0]['shipDateStart'], 'then from the last ship date, less a day');
        $this->assertSame(2, Shipment::withoutGlobalScopes()->count());
    }

    public function test_shipment_import_can_be_turned_off(): void
    {
        $this->account->update(['settings' => array_merge($this->account->settings, ['import_shipments' => false])]);
        $this->shipstation->shipments = [$this->shipmentOf($this->order)];

        $this->shipNotify()->assertOk();
        dispatch(new RunSync($this->account->id, ['shipments'], 'manual'));

        $this->assertSame(0, Shipment::withoutGlobalScopes()->count());
        $this->assertSame(WebhookInboxEntry::IGNORED, WebhookInboxEntry::query()->sole()->status);
    }

    public function test_a_shipment_of_lines_already_shipped_in_inventoros_is_skipped(): void
    {
        $shipments = app(ShipmentService::class);
        $manual = $shipments->create($this->order->fresh(), ['carrier' => 'manual', 'carrier_name' => 'FedEx', 'tracking_number' => '7777'], $this->admin);
        $shipments->markShipped($manual, $this->admin);

        $this->shipstation->shipments = [$this->shipmentOf($this->order)];
        $this->shipNotify()->assertOk();

        $this->assertSame(1, Shipment::withoutGlobalScopes()->count());
        $this->assertSame(Mapping::IGNORED, $this->mapping(Entities::SHIPMENT, '50001')->status);
    }
}
