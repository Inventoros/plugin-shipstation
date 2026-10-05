<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\ShipStation;

use Illuminate\Support\Carbon;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Throwable;

/**
 * A connection's sync settings, with their defaults.
 *
 *   push_trigger           when an order goes to ShipStation:
 *                            processing  approved (or approval not required)
 *                                        and in processing (default)
 *                            approved    as soon as it is approved, pending
 *                                        or processing
 *                            manual      only when someone pushes it
 *   push_cancellations     a cancelled or deleted order is cancelled in
 *                          ShipStation (default on)
 *   push_shipped           an order shipped in Inventoros some other way
 *                          (manual shipment, EasyPost) is marked shipped in
 *                          ShipStation (default on)
 *   only_mapped_warehouses only orders from a warehouse mapped to a
 *                          ShipStation warehouse are pushed; the others stay
 *                          with core shipping (default off)
 *   import_shipments       ShipStation shipments become Inventoros shipments
 *                          (default on)
 *   notify_customer        imported shipments email the customer from
 *                          Inventoros too (default off: ShipStation
 *                          usually notifies them)
 *   shipments_since        the first ship date polling reads
 *   order_key_prefix       prepended to the Inventoros order id to form the
 *                          ShipStation orderKey (two Inventoros installs on
 *                          one ShipStation account need different ones)
 *   push_delay_seconds     changes to an order within this window are sent
 *                          as one push
 */
final class SyncPolicy
{
    public const TRIGGERS = ['processing', 'approved', 'manual'];

    public const DEFAULTS = [
        'push_trigger' => 'processing',
        'push_cancellations' => true,
        'push_shipped' => true,
        'only_mapped_warehouses' => false,
        'import_shipments' => true,
        'notify_customer' => false,
        'shipments_since' => null,
        'order_key_prefix' => '',
        'push_delay_seconds' => 30,
    ];

    /**
     * @param  array<string, mixed>  $settings
     */
    private function __construct(private readonly array $settings) {}

    public static function for(Connection $connection): self
    {
        return new self(self::sanitize($connection->settings ?? []));
    }

    /**
     * Keep only known keys with valid values, on top of $current (or the defaults).
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    public static function sanitize(array $input, array $current = []): array
    {
        $settings = array_merge(self::DEFAULTS, array_intersect_key($current, self::DEFAULTS));

        if (in_array($input['push_trigger'] ?? null, self::TRIGGERS, true)) {
            $settings['push_trigger'] = $input['push_trigger'];
        }

        foreach (['push_cancellations', 'push_shipped', 'only_mapped_warehouses', 'import_shipments', 'notify_customer'] as $flag) {
            if (array_key_exists($flag, $input)) {
                $settings[$flag] = filter_var($input[$flag], FILTER_VALIDATE_BOOLEAN);
            }
        }

        if (array_key_exists('shipments_since', $input)) {
            $settings['shipments_since'] = self::date($input['shipments_since']);
        }

        if (array_key_exists('order_key_prefix', $input)) {
            $prefix = trim((string) $input['order_key_prefix']);
            $settings['order_key_prefix'] = preg_match('/^[A-Za-z0-9_-]{0,20}$/', $prefix) === 1 ? $prefix : $settings['order_key_prefix'];
        }

        if (isset($input['push_delay_seconds']) && is_numeric($input['push_delay_seconds'])) {
            $settings['push_delay_seconds'] = max(0, min(3600, (int) $input['push_delay_seconds']));
        }

        return $settings;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->settings;
    }

    public function trigger(): string
    {
        return (string) $this->settings['push_trigger'];
    }

    public function pushesCancellations(): bool
    {
        return (bool) $this->settings['push_cancellations'];
    }

    public function pushesShipped(): bool
    {
        return (bool) $this->settings['push_shipped'];
    }

    public function onlyMappedWarehouses(): bool
    {
        return (bool) $this->settings['only_mapped_warehouses'];
    }

    public function importsShipments(): bool
    {
        return (bool) $this->settings['import_shipments'];
    }

    public function notifiesCustomer(): bool
    {
        return (bool) $this->settings['notify_customer'];
    }

    public function shipmentsSince(): ?string
    {
        return $this->settings['shipments_since'];
    }

    public function pushDelay(): int
    {
        return (int) $this->settings['push_delay_seconds'];
    }

    /**
     * The ShipStation orderKey of an Inventoros order.
     */
    public function orderKey(int $orderId): string
    {
        return $this->settings['order_key_prefix'].$orderId;
    }

    /**
     * The Inventoros order id an orderKey stands for, or null when the key
     * was not made by this connection.
     */
    public function orderIdFromKey(?string $orderKey): ?int
    {
        $prefix = (string) $this->settings['order_key_prefix'];

        if ($orderKey === null || ($prefix !== '' && ! str_starts_with($orderKey, $prefix))) {
            return null;
        }

        $id = substr($orderKey, strlen($prefix));

        return ctype_digit($id) ? (int) $id : null;
    }

    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }
}
