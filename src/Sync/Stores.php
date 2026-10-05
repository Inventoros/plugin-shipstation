<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Sync;

use App\Models\Order\Order;
use Inventoros\Plugins\ShipStation\Kit\Mapping\MappingStore;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\Mapping;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncRun;
use Inventoros\Plugins\ShipStation\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\ShipStation\ShipStation\ClientFactory;

/**
 * ShipStation stores and ship-from warehouses, and which Inventoros
 * warehouse each one stands for.
 *
 *  - A ShipStation warehouse (ship-from location) maps to one Inventoros
 *    warehouse: orders from that warehouse are pushed with its
 *    warehouseId, and shipments ShipStation sends from it are recorded
 *    against it.
 *  - A ShipStation store maps to one Inventoros warehouse (orders from that
 *    warehouse are filed under that store), or is the default store for
 *    every other order. Without any store mapping ShipStation files pushed
 *    orders under its own manual-orders store.
 *
 * Stores and warehouses are read into the mapping list as "not mapped"; a
 * person links them. The default ShipStation warehouse is suggested for
 * the Inventoros default warehouse, and nothing is ever guessed beyond that.
 */
final class Stores
{
    /** A store mapped as the default for orders from unmapped warehouses. */
    public const DEFAULT = 'default';

    public function __construct(private readonly MappingStore $mappings) {}

    public function sync(Connection $connection, SyncRun $run): void
    {
        $client = app(ClientFactory::class)->make($connection);
        $recorder = app(SyncRecorder::class);

        foreach ($client->stores() as $store) {
            $recorder->count($run, 'processed');
            $existing = $this->mappings->find($connection, Entities::STORE, $store['id']);

            $this->mappings->remember($connection, Entities::STORE, $store['id'], [
                'external_label' => $store['name'],
                'meta' => ['marketplace' => $store['marketplace'], 'active' => $store['active']],
            ]);

            $recorder->count($run, $existing === null ? 'created' : 'updated');
        }

        foreach ($client->warehouses() as $warehouse) {
            $recorder->count($run, 'processed');
            $existing = $this->mappings->find($connection, Entities::WAREHOUSE, $warehouse['id']);

            $mapping = $this->mappings->remember($connection, Entities::WAREHOUSE, $warehouse['id'], [
                'external_label' => $warehouse['name'],
                'meta' => ['is_default' => $warehouse['is_default']],
            ]);

            $recorder->count($run, $existing === null ? 'created' : 'updated');

            if ($existing === null && $warehouse['is_default']) {
                $this->suggestDefault($connection, $mapping);
            }
        }

        $recorder->log($connection, $run, 'info', 'Read the ShipStation stores and ship-from warehouses.', ['action' => 'stores']);
    }

    /**
     * Link a store or a ship-from warehouse to an Inventoros warehouse, or
     * make a store the default one.
     *
     * @throws \Inventoros\Plugins\ShipStation\Kit\Mapping\MappingConflict
     */
    public function map(Mapping $mapping, ?int $warehouseId): Mapping
    {
        if ($warehouseId === null) {
            return $this->mappings->link($mapping, self::DEFAULT, 0, Mapping::MAPPED);
        }

        return $this->mappings->link($mapping, 'warehouse', $warehouseId, Mapping::MAPPED);
    }

    /**
     * The ShipStation storeId for an order: the store mapped to its
     * warehouse, else the default store, else none.
     */
    public function storeFor(Connection $connection, Order $order): ?string
    {
        if ($order->warehouse_id !== null) {
            $store = $this->mappings->forInternal($connection, Entities::STORE, 'warehouse', (int) $order->warehouse_id);

            if ($store !== null) {
                return $store->external_id;
            }
        }

        return $this->mappings->forInternal($connection, Entities::STORE, self::DEFAULT, 0)?->external_id;
    }

    /**
     * The ShipStation warehouseId (ship-from) for an order's warehouse.
     */
    public function shipFromFor(Connection $connection, ?int $warehouseId): ?string
    {
        if ($warehouseId === null) {
            return null;
        }

        return $this->mappings->forInternal($connection, Entities::WAREHOUSE, 'warehouse', $warehouseId)?->external_id;
    }

    /**
     * The Inventoros warehouse a ShipStation ship-from warehouse stands for.
     */
    public function warehouseFor(Connection $connection, ?string $shipStationWarehouseId): ?int
    {
        if ($shipStationWarehouseId === null) {
            return null;
        }

        $mapping = $this->mappings->find($connection, Entities::WAREHOUSE, $shipStationWarehouseId);

        return $mapping !== null && $mapping->isMapped() && $mapping->internal_type === 'warehouse' ? (int) $mapping->internal_id : null;
    }

    private function suggestDefault(Connection $connection, Mapping $mapping): void
    {
        $default = \Inventoros\Plugins\ShipStation\Support\Core::warehouses((int) $connection->organization_id)
            ->where('is_default', true)
            ->value('id');

        if ($default === null || $this->mappings->forInternal($connection, Entities::WAREHOUSE, 'warehouse', (int) $default) !== null) {
            return;
        }

        try {
            $this->mappings->link($mapping, 'warehouse', (int) $default, Mapping::SUGGESTED);
        } catch (\Inventoros\Plugins\ShipStation\Kit\Mapping\MappingConflict) {
            // Already suggested for another ShipStation warehouse.
        }
    }
}
