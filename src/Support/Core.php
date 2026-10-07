<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Support;

use App\Models\Order\Order;
use App\Models\Scopes\OrganizationScope;
use App\Models\Shipping\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;

/**
 * Queries on core records for one organization, explicitly.
 *
 * Core's OrganizationScope filters by the signed-in user, and the plugin's
 * jobs and webhooks run without one (or, in a request, possibly as a user
 * of another organization). Every core read here names the connection's
 * organization instead, so the scope's answer never matters.
 */
final class Core
{
    /** @return Builder<Order> */
    public static function orders(int $organizationId): Builder
    {
        return Order::withoutGlobalScope(OrganizationScope::class)->where('orders.organization_id', $organizationId);
    }

    /** @return Builder<Warehouse> */
    public static function warehouses(int $organizationId): Builder
    {
        return Warehouse::withoutGlobalScope(OrganizationScope::class)->where('warehouses.organization_id', $organizationId);
    }

    /** @return Builder<Shipment> */
    public static function shipments(int $organizationId): Builder
    {
        return Shipment::withoutGlobalScope(OrganizationScope::class)->where('shipments.organization_id', $organizationId);
    }

    /**
     * The user background work acts as (core shipments name who created
     * them): the person who connected the account, while they still belong
     * to the organization.
     *
     * They may work in the organization through a membership rather than
     * as their home organization; the user returned works in the
     * connection's organization either way.
     */
    public static function actor(Connection $connection): User
    {
        $user = Members::userIn($connection->acting_user_id === null ? null : (int) $connection->acting_user_id, (int) $connection->organization_id);

        if ($user === null) {
            throw new PermanentError('This connection has no user to act as. Open the connection settings and save them to act as yourself.');
        }

        return $user;
    }
}
