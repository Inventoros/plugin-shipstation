<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Sync;

/**
 * The kinds of record the plugin maps (the kit mappings' `entity`).
 *
 *   order      ShipStation orderKey      -> Inventoros order
 *   shipment   ShipStation shipmentId    -> Inventoros shipment (exactly once)
 *   store      ShipStation storeId       -> Inventoros warehouse whose orders
 *                                           go to that store (one store is
 *                                           the default)
 *   warehouse  ShipStation warehouseId   -> Inventoros warehouse (ship-from)
 */
final class Entities
{
    public const ORDER = 'order';

    public const SHIPMENT = 'shipment';

    public const STORE = 'store';

    public const WAREHOUSE = 'warehouse';

    public const ALL = [self::ORDER, self::SHIPMENT, self::STORE, self::WAREHOUSE];
}
