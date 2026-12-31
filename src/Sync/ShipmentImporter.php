<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Sync;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Shipping\Shipment;
use App\Services\Shipping\ShipmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Mapping\MappingStore;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\Mapping;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncLog;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncRun;
use Inventoros\Plugins\ShipStation\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\ShipStation\ShipStation\Carriers;
use Inventoros\Plugins\ShipStation\ShipStation\Normalizer;
use Inventoros\Plugins\ShipStation\ShipStation\SyncPolicy;
use Inventoros\Plugins\ShipStation\Support\Core;
use Inventoros\Plugins\ShipStation\Support\Events;

/**
 * Turns one ShipStation shipment into an Inventoros shipment, exactly once.
 *
 * The shipment's orderKey leads to the Inventoros order this connection
 * pushed (shipments of orders that did not come from Inventoros are left
 * alone). Its lines come from lineItemKey (the Inventoros order line id
 * the push sent), else from the SKU, so a partial shipment records only
 * the units ShipStation shipped. Then, in one transaction:
 *
 *  1. a mapping row for the ShipStation shipmentId is inserted; its unique
 *     index is the claim, so a duplicate webhook, a poll overlapping a
 *     webhook, or two workers at once can never create a second shipment;
 *  2. core ShipmentService creates the shipment (carrier "manual" with the
 *     ShipStation carrier's name, service, tracking number, cost, weight)
 *     and marks it shipped on ShipStation's ship date, which moves the order
 *     to processing, shipped or delivered through core's own rules;
 *  3. the mapping is linked to the new shipment.
 *
 * Stock is never touched: it left inventory when the order was created, and
 * ShipmentService never changes it.
 */
final class ShipmentImporter
{
    public const CREATED = 'created';

    public const DUPLICATE = 'duplicate';

    public const SKIPPED = 'skipped';

    public function __construct(
        private readonly MappingStore $mappings,
        private readonly SyncRecorder $recorder,
        private readonly Stores $stores,
    ) {}

    /**
     * @param  array<string, mixed>  $shipment  a normalized ShipStation shipment
     *
     * @throws PermanentError when the shipment cannot be recorded (order cancelled, lines unknown)
     */
    public function import(Connection $connection, array $shipment, ?SyncRun $run = null): string
    {
        $id = (string) $shipment['id'];
        $existing = $this->mappings->find($connection, Entities::SHIPMENT, $id);

        if ($existing !== null && $existing->internal_id !== null) {
            if ($shipment['voided'] && ! $existing->meta('voided', false)) {
                $this->voidedAfterImport($connection, $existing, $run);
            }

            return self::DUPLICATE;
        }

        if ($existing !== null && $existing->status === Mapping::IGNORED) {
            return self::DUPLICATE;
        }

        if ($shipment['is_return_label']) {
            return $this->ignore($connection, $run, $shipment, 'a return label');
        }

        if ($shipment['voided']) {
            return $this->ignore($connection, $run, $shipment, 'voided in ShipStation');
        }

        $policy = SyncPolicy::for($connection);
        $orderMapping = $shipment['order_key'] === null ? null : $this->mappings->find($connection, Entities::ORDER, $shipment['order_key']);

        if ($orderMapping === null || ! $orderMapping->isMapped()) {
            // Another store's order, or one this connection never pushed.
            return self::SKIPPED;
        }

        $order = Core::orders((int) $connection->organization_id)->find((int) $orderMapping->internal_id);

        if ($order === null) {
            throw new PermanentError("ShipStation shipment {$id} belongs to an order that was deleted in Inventoros.");
        }

        if ($order->status === OrderStatus::CANCELLED) {
            throw new PermanentError("ShipStation shipped order {$order->order_number}, but it is cancelled in Inventoros. Review it in ShipStation; nothing was recorded.");
        }

        $lines = $this->lines($order, $shipment);
        $remaining = app(ShipmentService::class)->remainingQuantities($order);

        if (array_sum($remaining) === 0) {
            return $this->ignore($connection, $run, $shipment, "every unit of order {$order->order_number} is already in a shipment", Mapping::IGNORED);
        }

        // Never more than is left to ship (a line shipped by hand in
        // Inventoros as well): record what fits, say what did not.
        $clamped = [];
        foreach ($lines as $itemId => $quantity) {
            $fits = min($quantity, $remaining[$itemId] ?? 0);

            if ($fits > 0) {
                $clamped[] = ['order_item_id' => $itemId, 'quantity' => $fits];
            }

            if ($fits < $quantity) {
                $this->recorder->log($connection, $run, SyncLog::WARNING, "ShipStation shipment {$id} ships ".($quantity - $fits)." more unit(s) of line {$itemId} than order {$order->order_number} has left to ship; recorded {$fits}.", [
                    'entity' => Entities::SHIPMENT, 'external_id' => $id, 'internal_id' => $order->id, 'action' => 'import',
                ]);
            }
        }

        if ($lines !== [] && $clamped === []) {
            return $this->ignore($connection, $run, $shipment, "its lines of order {$order->order_number} are already in shipments", Mapping::IGNORED);
        }

        $actor = Core::actor($connection);
        $shippedAt = $this->shippedAt($shipment);

        try {
            $created = DB::transaction(function () use ($connection, $shipment, $id, $order, $orderMapping, $clamped, $actor, $shippedAt, $policy) {
                // The claim: a second import of this shipmentId fails here.
                $claim = Mapping::create([
                    'organization_id' => $connection->organization_id,
                    'connection_id' => $connection->id,
                    'entity' => Entities::SHIPMENT,
                    'external_id' => $id,
                    'external_parent_id' => $shipment['order_id'],
                    'external_label' => $shipment['tracking_number'] ?? $id,
                    'status' => Mapping::PENDING,
                ]);

                $carrier = Carriers::name($shipment['carrier_code']);

                $core = app(ShipmentService::class)->create($order, array_filter([
                    'carrier' => 'manual',
                    'carrier_name' => $carrier,
                    'service' => Carriers::service($shipment['service_code']),
                    'tracking_number' => $shipment['tracking_number'],
                    'cost' => $shipment['cost'],
                    'currency' => $order->currency,
                    'warehouse_id' => $this->stores->warehouseFor($connection, $shipment['warehouse_id']),
                    'weight_oz' => $shipment['weight_oz'],
                    'length_in' => $shipment['length_in'],
                    'width_in' => $shipment['width_in'],
                    'height_in' => $shipment['height_in'],
                    'notify_customer' => $policy->notifiesCustomer(),
                    'items' => $clamped,
                ], fn ($value) => $value !== null), $actor);

                $core = app(ShipmentService::class)->markShipped($core, $actor, $shippedAt);

                $this->mappings->link($claim, 'shipment', (int) $core->id, Mapping::MAPPED);
                $claim->forceFill(['meta' => [
                    'order_id' => $order->id,
                    'ss_order_id' => $shipment['order_id'],
                    'carrier_code' => $shipment['carrier_code'],
                    'service_code' => $shipment['service_code'],
                    'ship_date' => $shipment['ship_date'],
                    'units' => array_sum(array_column($clamped, 'quantity')) ?: null,
                ], 'synced_at' => now()])->save();

                $this->mappings->remember($connection, Entities::ORDER, (string) $orderMapping->external_id, ['meta' => [
                    'imported_shipments' => (int) $orderMapping->meta('imported_shipments', 0) + 1,
                    'ss_status' => $order->fresh()?->status === OrderStatus::PROCESSING ? 'awaiting_shipment' : 'shipped',
                ]]);

                return $core;
            });
        } catch (UniqueConstraintViolationException) {
            return self::DUPLICATE;
        } catch (AuthorizationException) {
            throw new PermanentError("The connection's user may not ship from this order's warehouse, so ShipStation shipment {$id} was not recorded. Save the connection settings as a user with access to every warehouse.");
        } catch (BusinessRuleException $error) {
            throw new PermanentError("ShipStation shipment {$id} could not be recorded on order {$order->order_number}: {$error->getMessage()}");
        }

        $this->recorder->log($connection, $run, SyncLog::INFO, "Recorded ShipStation shipment {$id} on order {$order->order_number}".($created->tracking_number ? " (tracking {$created->tracking_number})." : '.'), [
            'entity' => Entities::SHIPMENT, 'external_id' => $id, 'internal_id' => $created->id, 'action' => 'import',
        ]);

        Events::shipmentImported($connection, $created, $order, $shipment);

        return self::CREATED;
    }

    /**
     * Order line id => units, from lineItemKey (the line id the push sent),
     * else the SKU. No items (ShipStation left them out) means "everything
     * still to ship", which is what core does with an empty item list.
     *
     * @param  array<string, mixed>  $shipment
     * @return array<int, int>
     */
    private function lines(Order $order, array $shipment): array
    {
        $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get(['id', 'sku', 'quantity']);
        $byId = $items->keyBy('id');
        $lines = [];

        foreach ($shipment['items'] as $item) {
            if ($item['quantity'] <= 0) {
                continue;
            }

            $line = $item['line_item_key'] !== null && ctype_digit($item['line_item_key']) ? $byId->get((int) $item['line_item_key']) : null;

            if ($line === null && $item['sku'] !== null) {
                $matches = $items->filter(fn (OrderItem $candidate) => $candidate->sku !== null && strcasecmp((string) $candidate->sku, $item['sku']) === 0);
                $line = $matches->count() === 1 ? $matches->first() : null;
            }

            if ($line === null) {
                throw new PermanentError("ShipStation shipment {$shipment['id']} ships ".($item['sku'] ?? $item['name'] ?? 'an item').", which is not a line of order {$order->order_number}.");
            }

            $lines[(int) $line->id] = ($lines[(int) $line->id] ?? 0) + $item['quantity'];
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $shipment
     */
    private function shippedAt(array $shipment): Carbon
    {
        $created = $shipment['created_at'] instanceof \Carbon\CarbonInterface ? Carbon::instance($shipment['created_at']) : null;

        if ($shipment['ship_date'] === null) {
            return $created ?? now();
        }

        // ShipStation's ship date is a day; keep the label's time when it is
        // the same day, else noon on that day.
        $day = Carbon::parse($shipment['ship_date'], 'UTC');

        // ShipStation reports the calendar day in Pacific time. A label
        // created late in the evening is already on the next UTC day.
        return $created !== null && $created->copy()->setTimezone(Normalizer::TIMEZONE)->toDateString() === $day->toDateString()
            ? $created
            : $day->setTime(12, 0);
    }

    /**
     * @param  array<string, mixed>  $shipment
     */
    private function ignore(Connection $connection, ?SyncRun $run, array $shipment, string $why, ?string $remember = null): string
    {
        if ($remember !== null) {
            try {
                DB::transaction(fn () => Mapping::create([
                    'organization_id' => $connection->organization_id,
                    'connection_id' => $connection->id,
                    'entity' => Entities::SHIPMENT,
                    'external_id' => (string) $shipment['id'],
                    'external_parent_id' => $shipment['order_id'],
                    'external_label' => $shipment['tracking_number'] ?? (string) $shipment['id'],
                    'status' => $remember,
                    'meta' => ['reason' => $why],
                ]));
            } catch (UniqueConstraintViolationException) {
                return self::DUPLICATE;
            }
        }

        $this->recorder->log($connection, $run, SyncLog::INFO, "Skipped ShipStation shipment {$shipment['id']}: {$why}.", [
            'entity' => Entities::SHIPMENT, 'external_id' => (string) $shipment['id'], 'action' => 'skip',
        ]);

        return self::SKIPPED;
    }

    private function voidedAfterImport(Connection $connection, Mapping $mapping, ?SyncRun $run): void
    {
        $mapping->forceFill(['meta' => array_merge($mapping->meta ?? [], ['voided' => true])])->save();

        $shipment = Core::shipments((int) $connection->organization_id)->find((int) $mapping->internal_id);

        $this->recorder->log($connection, $run, SyncLog::WARNING, "ShipStation voided the label of shipment {$mapping->external_id} after it was recorded as shipped in Inventoros".($shipment instanceof Shipment ? " (shipment #{$shipment->id})" : '').'. Review the order: a shipped shipment is not changed automatically.', [
            'entity' => Entities::SHIPMENT, 'external_id' => $mapping->external_id, 'internal_id' => $mapping->internal_id, 'action' => 'void',
        ]);
    }
}
