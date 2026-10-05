<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Support;

use App\Models\Order\Order;
use App\Models\Shipping\Shipment;
use Illuminate\Support\Facades\Log;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\DeadLetter;
use Throwable;

/**
 * The plugin's outbound webhook events, sent through core's webhooks
 * (signed, retried, delivery-logged) when the running Inventoros supports
 * plugin events (register_webhook_event, Inventoros#251).
 *
 *   shipstation.shipment_imported  a ShipStation shipment became an
 *                                  Inventoros shipment
 *   shipstation.sync_failed        sync work gave up and is waiting in the
 *                                  failed list
 */
final class Events
{
    public const SHIPMENT_IMPORTED = 'shipstation.shipment_imported';

    public const SYNC_FAILED = 'shipstation.sync_failed';

    public static function supported(): bool
    {
        return function_exists('register_webhook_event') && function_exists('dispatch_webhook_event');
    }

    public static function register(): void
    {
        if (! self::supported()) {
            return;
        }

        register_webhook_event(self::SHIPMENT_IMPORTED, 'A ShipStation shipment was recorded as an Inventoros shipment', 'ShipStation');
        register_webhook_event(self::SYNC_FAILED, 'ShipStation sync work failed and needs attention', 'ShipStation');
    }

    /**
     * @param  array<string, mixed>  $source  the normalized ShipStation shipment
     */
    public static function shipmentImported(Connection $connection, Shipment $shipment, Order $order, array $source): void
    {
        self::send(self::SHIPMENT_IMPORTED, [
            'shipment_id' => $shipment->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'shipstation_shipment_id' => (string) $source['id'],
            'shipstation_order_id' => $source['order_id'],
            'carrier' => $shipment->carrier_name,
            'service' => $shipment->service,
            'tracking_number' => $shipment->tracking_number,
            'tracking_url' => $shipment->tracking_url,
            'cost' => $shipment->cost,
            'currency' => $shipment->currency,
            'shipped_at' => $shipment->shipped_at?->toIso8601String(),
            'connection_id' => $connection->id,
        ], (int) $connection->organization_id);
    }

    public static function syncFailed(Connection $connection, DeadLetter $letter): void
    {
        self::send(self::SYNC_FAILED, [
            'connection_id' => $connection->id,
            'connection' => $connection->name,
            'kind' => $letter->kind,
            'reference' => $letter->reference,
            'error' => $letter->error,
            'failed_item_id' => $letter->id,
        ], (int) $connection->organization_id);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function send(string $event, array $data, int $organizationId): void
    {
        if (! self::supported()) {
            return;
        }

        try {
            dispatch_webhook_event($event, $data, $organizationId);
        } catch (Throwable $error) {
            // Never let an outbound notification fail the sync itself.
            Log::warning('ShipStation plugin could not send a webhook event', ['event' => $event, 'error' => $error->getMessage()]);
        }
    }
}
