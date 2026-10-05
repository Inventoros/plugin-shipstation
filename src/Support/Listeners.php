<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Support;

use App\Enums\OrderStatus;
use App\Models\Order\Order;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Inventoros\Plugins\ShipStation\Jobs\PushOrders;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\Mapping;
use Inventoros\Plugins\ShipStation\Kit\Outbox\Outbox;
use Inventoros\Plugins\ShipStation\ShipStation\SyncPolicy;
use Inventoros\Plugins\ShipStation\Sync\Entities;
use Throwable;

/**
 * Core order hooks (order_created, order_updated, order_deleted; they fire
 * after commit from every surface: web, REST, GraphQL, MCP, imports). They
 * run inside Inventoros requests, so they only record that an order needs
 * pushing and queue a delayed push: no call to ShipStation ever happens
 * here, and a failure here is logged, never thrown into the core request.
 *
 * Whether the order is actually sent (ready to ship, cancelled, shipped
 * elsewhere, unchanged) is decided by OrderPusher when the push runs, from
 * the order as it is then.
 */
final class Listeners
{
    /** @var array<int, Collection<int, Connection>> connected accounts per organization, per request */
    private static array $connections = [];

    public static function orderChanged(mixed $order): void
    {
        if (! $order instanceof Order) {
            return;
        }

        self::guard(function () use ($order) {
            foreach (self::connected((int) $order->organization_id) as $connection) {
                if (! self::relevant($connection, $order)) {
                    continue;
                }

                $policy = SyncPolicy::for($connection);

                app(Outbox::class)->put($connection, PushOrders::KIND, PushOrders::subject((int) $order->id), [], $policy->pushDelay());
                PushOrders::dispatch($connection->id)->delay(now()->addSeconds($policy->pushDelay()));
            }
        });
    }

    /**
     * Forget the per-request connection cache (tests, long-running workers).
     */
    public static function flush(): void
    {
        self::$connections = [];
    }

    /**
     * Worth a push: an order this connection already sent (any change may
     * matter: lines, address, cancellation, shipped elsewhere), or an open
     * order that may now be ready to ship.
     */
    private static function relevant(Connection $connection, Order $order): bool
    {
        $open = ! $order->trashed() && in_array($order->status, [OrderStatus::PENDING, OrderStatus::PROCESSING], true);

        if ($open && SyncPolicy::for($connection)->trigger() !== 'manual') {
            return true;
        }

        return Mapping::query()
            ->where('connection_id', $connection->id)
            ->where('entity', Entities::ORDER)
            ->where('internal_type', 'order')
            ->where('internal_id', $order->id)
            ->exists();
    }

    /**
     * @return Collection<int, Connection>
     */
    private static function connected(int $organizationId): Collection
    {
        if (app()->runningInConsole() || ! isset(self::$connections[$organizationId])) {
            // Workers and commands live long: always read fresh there.
            self::$connections[$organizationId] = Connection::query()
                ->forOrganization($organizationId)
                ->where('status', Connection::CONNECTED)
                ->get();
        }

        return self::$connections[$organizationId];
    }

    private static function guard(callable $work): void
    {
        try {
            $work();
        } catch (Throwable $error) {
            Log::warning('ShipStation plugin could not queue an order push', ['error' => $error->getMessage()]);
        }
    }
}
