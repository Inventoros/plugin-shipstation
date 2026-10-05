<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use App\Models\Shipping\Shipment;
use Inventoros\Plugins\ShipStation\Jobs\RunSync;
use Inventoros\Plugins\ShipStation\Kit\Models\Mapping;
use Inventoros\Plugins\ShipStation\Sync\Entities;
use Inventoros\Plugins\ShipStation\Sync\Stores;
use Inventoros\Plugins\ShipStation\Tests\Concerns\ShipStationWorld;
use Inventoros\Plugins\ShipStation\Tests\TestCase;

/**
 * ShipStation stores and ship-from warehouses, mapped to Inventoros
 * warehouses: read in, suggested only where certain, linked by a person,
 * then used by every push and every recorded shipment.
 */
final class StoreMappingTest extends TestCase
{
    use ShipStationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_the_stores_sync_reads_stores_and_warehouses_and_suggests_only_the_default(): void
    {
        dispatch(new RunSync($this->account->id, ['stores'], 'manual'));

        $this->assertSame(['12345', '12346', '12347'], Mapping::query()->where('entity', Entities::STORE)->orderBy('external_id')->pluck('external_id')->all());
        $this->assertSame(Mapping::PENDING, $this->mapping(Entities::STORE, '12345')->status, 'stores are never guessed');
        $this->assertFalse((bool) $this->mapping(Entities::STORE, '12347')->meta('active'));

        $main = $this->mapping(Entities::WAREHOUSE, '2001');
        $this->assertSame(Mapping::SUGGESTED, $main->status, 'the default ShipStation warehouse is suggested for the default Inventoros warehouse');
        $this->assertSame($this->main->id, $main->internal_id);
        $this->assertSame(Mapping::PENDING, $this->mapping(Entities::WAREHOUSE, '2002')->status);

        // A suggestion is not used until someone confirms it.
        $this->assertNull(app(Stores::class)->shipFromFor($this->account, $this->main->id));

        // Reading again keeps what was decided.
        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.mappings.confirm', $main))->assertRedirect();
        dispatch(new RunSync($this->account->id, ['stores'], 'manual'));
        $this->assertSame('2001', app(Stores::class)->shipFromFor($this->account, $this->main->id));
        $this->assertSame(5, Mapping::query()->whereIn('entity', [Entities::STORE, Entities::WAREHOUSE])->count());
    }

    public function test_stores_and_warehouses_are_linked_from_the_mappings_page(): void
    {
        dispatch(new RunSync($this->account->id, ['stores'], 'manual'));
        $actions = fn (Mapping $m, string $what) => route('plg.shipstation.actions.mappings.'.$what, $m);

        $this->actingAs($this->admin)->post($actions($this->mapping(Entities::STORE, '12345'), 'link'), ['warehouse_id' => 'default'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($actions($this->mapping(Entities::STORE, '12346'), 'link'), ['warehouse_id' => (string) $this->annex->id])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($actions($this->mapping(Entities::WAREHOUSE, '2002'), 'link'), ['warehouse_id' => (string) $this->annex->id])->assertSessionHasNoErrors();

        $order = $this->order([[$this->widget, 1]], data: ['warehouse_id' => $this->annex->id]);
        $advanced = $this->shipstation->orders[(string) $order->id]['payload']['advancedOptions'];
        $this->assertSame(12346, $advanced['storeId']);
        $this->assertSame(2002, $advanced['warehouseId']);

        $mainOrder = $this->order([[$this->bolt, 1]]);
        $advanced = $this->shipstation->orders[(string) $mainOrder->id]['payload']['advancedOptions'];
        $this->assertSame(12345, $advanced['storeId'], 'the default store');
        $this->assertArrayNotHasKey('warehouseId', $advanced, 'Main is not mapped yet: ShipStation uses its default ship-from');
    }

    public function test_one_inventoros_warehouse_maps_to_one_store_and_one_ship_from_warehouse(): void
    {
        dispatch(new RunSync($this->account->id, ['stores'], 'manual'));
        $link = fn (string $entity, string $id, string $warehouse) => $this->actingAs($this->admin)
            ->post(route('plg.shipstation.actions.mappings.link', $this->mapping($entity, $id)), ['warehouse_id' => $warehouse]);

        $link(Entities::STORE, '12345', (string) $this->annex->id)->assertSessionHasNoErrors();
        $link(Entities::STORE, '12346', (string) $this->annex->id)->assertSessionHasErrors('warehouse_id');
        $link(Entities::STORE, '12346', 'default')->assertSessionHasNoErrors();
        $link(Entities::STORE, '12347', 'default')->assertSessionHasErrors('warehouse_id');
        $link(Entities::WAREHOUSE, '2002', 'default')->assertSessionHasErrors('warehouse_id');
    }

    public function test_a_warehouse_of_another_organization_cannot_be_linked(): void
    {
        dispatch(new RunSync($this->account->id, ['stores'], 'manual'));
        $foreign = $this->warehouse('Elsewhere', $this->makeOrganization('Other'));

        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.mappings.link', $this->mapping(Entities::WAREHOUSE, '2002')), ['warehouse_id' => (string) $foreign->id])
            ->assertSessionHasErrors('warehouse_id');

        $this->assertSame(Mapping::PENDING, $this->mapping(Entities::WAREHOUSE, '2002')->status);
    }

    public function test_shipments_are_recorded_against_the_mapped_ship_from_warehouse(): void
    {
        $this->mapStores();
        $order = $this->order([[$this->bolt, 1]]);
        $this->shipstation->shipments = [$this->shipmentOf($order, null, ['warehouseId' => 2002])];

        $this->shipNotify()->assertOk();

        $this->assertSame($this->annex->id, Shipment::withoutGlobalScopes()->sole()->warehouse_id, 'ShipStation shipped it from the Annex');
    }

    public function test_a_mapping_can_be_cleared(): void
    {
        $this->mapStores();
        $mapping = $this->mapping(Entities::WAREHOUSE, '2001');

        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.mappings.reset', $mapping))->assertRedirect();

        $this->assertSame(Mapping::PENDING, $mapping->fresh()->status);
        $this->assertNull($mapping->fresh()->internal_id);
        $this->assertNull(app(Stores::class)->shipFromFor($this->account, $this->main->id));

        $order = $this->order([[$this->bolt, 1]]);
        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.mappings.reset', $this->orderMapping($order)))
            ->assertSessionHas('error');
    }
}
