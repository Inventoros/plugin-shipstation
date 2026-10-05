<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Sync;

use App\Enums\OrderApprovalStatus;
use App\Enums\OrderStatus;
use App\Enums\ShipmentStatus;
use App\Models\Order\Order;
use App\Models\Shipping\Shipment;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Mapping\MappingStore;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\Mapping;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncLog;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncRun;
use Inventoros\Plugins\ShipStation\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\ShipStation\ShipStation\Carriers;
use Inventoros\Plugins\ShipStation\ShipStation\ClientFactory;
use Inventoros\Plugins\ShipStation\ShipStation\SyncPolicy;
use Inventoros\Plugins\ShipStation\Support\Core;

/**
 * Sends one Inventoros order's current state to ShipStation.
 *
 * Every push recomputes what ShipStation should hold from the order as it
 * is now, so running it twice, or for an order that did not change, does
 * nothing new:
 *
 *  - ready to ship (see readiness())  createorder, awaiting_shipment;
 *                                     skipped when the body is unchanged
 *  - cancelled or deleted             createorder with orderStatus
 *                                     cancelled, once, if it was pushed
 *  - shipped in Inventoros without    markasshipped with its carrier and
 *    a ShipStation shipment           tracking number, once
 *  - anything else                    nothing
 *
 * createorder is idempotent by orderKey (the Inventoros order id), so a
 * retry after a timeout updates the same ShipStation order instead of
 * creating a second one. The mapping records ShipStation's orderId, the
 * status it was given and a hash of the body.
 *
 * Stock is never touched: it left inventory when the order was created.
 */
final class OrderPusher
{
    public const PUSHED = 'pushed';

    public const UNCHANGED = 'unchanged';

    public const CANCELLED = 'cancelled';

    public const MARKED_SHIPPED = 'marked_shipped';

    public const SKIPPED = 'skipped';

    public function __construct(
        private readonly MappingStore $mappings,
        private readonly SyncRecorder $recorder,
    ) {}

    /**
     * @param  bool  $force  a person asked for this push: ignore the trigger setting
     */
    public function push(Connection $connection, int $orderId, ?SyncRun $run = null, bool $force = false): string
    {
        $policy = SyncPolicy::for($connection);
        $orderKey = $policy->orderKey($orderId);
        $order = Core::orders((int) $connection->organization_id)->withTrashed()->find($orderId);
        $mapping = $this->mappings->find($connection, Entities::ORDER, $orderKey);

        if ($order === null) {
            return $this->skip($connection, $run, $orderKey, $orderId, 'The order no longer exists in Inventoros.');
        }

        if ($order->trashed() || $order->status === OrderStatus::CANCELLED) {
            return $this->cancel($connection, $order, $mapping, $run);
        }

        if (in_array($order->status, [OrderStatus::SHIPPED, OrderStatus::DELIVERED], true)) {
            return $this->markShipped($connection, $order, $mapping, $run);
        }

        $reason = $this->readiness($connection, $order, $force);

        if ($reason !== null) {
            return $this->skip($connection, $run, $orderKey, $orderId, $reason, $force ? SyncLog::WARNING : SyncLog::INFO);
        }

        if ($mapping === null || $mapping->meta('ss_order_id') === null) {
            $outside = $this->shippedOutside($connection, $order);

            if ($outside !== null) {
                return $this->skip($connection, $run, $orderKey, $orderId, $outside, SyncLog::WARNING);
            }
        }

        if ($mapping !== null && in_array($mapping->meta('ss_status'), ['shipped'], true)) {
            return $this->skip($connection, $run, $orderKey, $orderId, 'ShipStation already shipped this order; it is no longer updated from Inventoros.');
        }

        $builder = new OrderPayload;
        $payload = $builder->build($connection, $order);
        $hash = OrderPayload::hash($payload);

        if (! $force && $mapping !== null && $mapping->meta('hash') === $hash && $mapping->meta('ss_status') === 'awaiting_shipment') {
            return self::UNCHANGED;
        }

        $result = app(ClientFactory::class)->make($connection)->createOrder($payload);
        $mapping = $this->remember($connection, $order, $orderKey, [
            'ss_order_id' => $result['order_id'],
            'ss_status' => $result['status'] ?? 'awaiting_shipment',
            'hash' => $hash,
            'pushed_at' => now()->toIso8601String(),
        ]);

        $this->recorder->log($connection, $run, SyncLog::INFO, "Pushed order {$order->order_number} to ShipStation (order {$result['order_id']}).", [
            'entity' => Entities::ORDER, 'external_id' => $orderKey, 'internal_id' => $order->id, 'action' => 'push',
        ]);

        foreach ($builder->warnings as $warning) {
            $this->recorder->log($connection, $run, SyncLog::WARNING, $warning, [
                'entity' => Entities::ORDER, 'external_id' => $orderKey, 'internal_id' => $order->id, 'action' => 'push',
            ]);
        }

        return self::PUSHED;
    }

    /**
     * Why an active order is not pushed yet, or null when it is ready.
     */
    public function readiness(Connection $connection, Order $order, bool $force = false): ?string
    {
        $policy = SyncPolicy::for($connection);

        if (! in_array($order->status, [OrderStatus::PENDING, OrderStatus::PROCESSING], true)) {
            return "Order {$order->order_number} is {$order->status->value}.";
        }

        if ($order->isPendingApproval() || $order->approval_status === OrderApprovalStatus::REJECTED) {
            return "Order {$order->order_number} is waiting for approval; it is pushed once it is approved.";
        }

        if (! $force && $policy->trigger() === 'manual') {
            return "Orders are pushed by hand on this connection (order {$order->order_number}).";
        }

        if (! $force && $policy->trigger() === 'processing' && $order->status !== OrderStatus::PROCESSING) {
            return "Order {$order->order_number} is pending; it is pushed when it moves to processing.";
        }

        if ($policy->onlyMappedWarehouses()
            && app(Stores::class)->shipFromFor($connection, $order->warehouse_id === null ? null : (int) $order->warehouse_id) === null) {
            return "Order {$order->order_number} ships from a warehouse that is not mapped to a ShipStation warehouse; core shipping handles it.";
        }

        if (! \App\Models\Order\OrderItem::query()->where('order_id', $order->id)->exists()) {
            return "Order {$order->order_number} has no lines.";
        }

        return null;
    }

    private function cancel(Connection $connection, Order $order, ?Mapping $mapping, ?SyncRun $run): string
    {
        $orderKey = SyncPolicy::for($connection)->orderKey((int) $order->id);

        if ($mapping === null || $mapping->meta('ss_order_id') === null || $mapping->meta('ss_status') === 'cancelled') {
            return self::SKIPPED;
        }

        if (! SyncPolicy::for($connection)->pushesCancellations()) {
            return $this->skip($connection, $run, $orderKey, (int) $order->id, "Order {$order->order_number} was cancelled; cancellations are not sent on this connection.");
        }

        if ($mapping->meta('ss_status') === 'shipped') {
            return $this->skip($connection, $run, $orderKey, (int) $order->id, "Order {$order->order_number} was cancelled in Inventoros after ShipStation shipped it; review it in ShipStation.", SyncLog::WARNING);
        }

        $payload = (new OrderPayload)->build($connection, $order, 'cancelled');
        $result = app(ClientFactory::class)->make($connection)->createOrder($payload);

        $this->remember($connection, $order, $orderKey, [
            'ss_order_id' => $result['order_id'],
            'ss_status' => 'cancelled',
            'hash' => OrderPayload::hash($payload),
            'pushed_at' => now()->toIso8601String(),
        ]);

        $this->recorder->log($connection, $run, SyncLog::INFO, "Cancelled order {$order->order_number} in ShipStation.", [
            'entity' => Entities::ORDER, 'external_id' => $orderKey, 'internal_id' => $order->id, 'action' => 'cancel',
        ]);

        return self::CANCELLED;
    }

    /**
     * An order shipped in Inventoros some other way (a manual shipment, an
     * EasyPost label): tell ShipStation, so nobody ships it twice.
     */
    private function markShipped(Connection $connection, Order $order, ?Mapping $mapping, ?SyncRun $run): string
    {
        $orderKey = SyncPolicy::for($connection)->orderKey((int) $order->id);

        if ($mapping === null || $mapping->meta('ss_order_id') === null
            || in_array($mapping->meta('ss_status'), ['shipped', 'cancelled'], true)
            || (int) $mapping->meta('imported_shipments', 0) > 0) {
            return self::SKIPPED;
        }

        if (! SyncPolicy::for($connection)->pushesShipped()) {
            return self::SKIPPED;
        }

        $shipment = Core::shipments((int) $order->organization_id)
            ->where('order_id', $order->id)
            ->whereIn('status', ShipmentStatus::leftValues())
            ->orderBy('shipped_at')
            ->orderBy('id')
            ->first();

        app(ClientFactory::class)->make($connection)->markAsShipped(array_filter([
            'orderId' => (int) $mapping->meta('ss_order_id'),
            'carrierCode' => Carriers::code($shipment?->carrier_name),
            'shipDate' => ($shipment?->shipped_at ?? $order->shipped_at ?? now())->toDateString(),
            'trackingNumber' => $shipment?->tracking_number,
            'notifyCustomer' => false,
            'notifySalesChannel' => false,
        ], fn ($value) => $value !== null));

        $this->remember($connection, $order, $orderKey, ['ss_status' => 'shipped', 'shipped_from' => 'inventoros']);

        $this->recorder->log($connection, $run, SyncLog::INFO, "Marked order {$order->order_number} shipped in ShipStation (it shipped from Inventoros).", [
            'entity' => Entities::ORDER, 'external_id' => $orderKey, 'internal_id' => $order->id, 'action' => 'mark_shipped',
        ]);

        return self::MARKED_SHIPPED;
    }

    /**
     * An order that already has a shipment in Inventoros that did not come
     * from ShipStation is being fulfilled there (core shipping, EasyPost):
     * pushing it would let ShipStation ship it a second time.
     */
    private function shippedOutside(Connection $connection, Order $order): ?string
    {
        $imported = Mapping::query()
            ->where('organization_id', $connection->organization_id)
            ->where('entity', Entities::SHIPMENT)
            ->where('internal_type', 'shipment')
            ->whereNotNull('internal_id')
            ->select('internal_id');

        $outside = Shipment::withoutGlobalScopes()
            ->where('organization_id', $order->organization_id)
            ->where('order_id', $order->id)
            ->where('status', '!=', ShipmentStatus::CANCELLED->value)
            ->whereNotIn('id', $imported)
            ->exists();

        return $outside
            ? "Order {$order->order_number} already has a shipment in Inventoros, so it is fulfilled there and was not sent to ShipStation."
            : null;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function remember(Connection $connection, Order $order, string $orderKey, array $meta): Mapping
    {
        $mapping = $this->mappings->remember($connection, Entities::ORDER, $orderKey, [
            'external_label' => (string) $order->order_number,
            'meta' => $meta,
        ]);

        if (! $mapping->isMapped()) {
            try {
                $this->mappings->link($mapping, 'order', (int) $order->id, Mapping::MAPPED);
            } catch (\Inventoros\Plugins\ShipStation\Kit\Mapping\MappingConflict) {
                throw new PermanentError("Order {$order->order_number} is already linked to another ShipStation order key.");
            }
        }

        return $this->mappings->touch($mapping, null);
    }

    private function skip(Connection $connection, ?SyncRun $run, string $orderKey, int $orderId, string $reason, string $level = SyncLog::INFO): string
    {
        if ($run !== null || $level !== SyncLog::INFO) {
            $this->recorder->log($connection, $run, $level, $reason, [
                'entity' => Entities::ORDER, 'external_id' => $orderKey, 'internal_id' => $orderId, 'action' => 'skip',
            ]);
        }

        return self::SKIPPED;
    }
}
