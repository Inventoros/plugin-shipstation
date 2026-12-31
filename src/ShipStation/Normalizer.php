<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\ShipStation;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Turns ShipStation API v1 records into the plugin's own shapes (see
 * ShipStationClient), so nothing else reads ShipStation field names.
 *
 * ShipStation reports timestamps in US Pacific time without an offset
 * ("2026-10-02T09:15:42.1270000") and ship dates as plain dates; both are
 * converted here. Weights become ounces and dimensions inches, the units
 * Inventoros shipments use.
 */
final class Normalizer
{
    public const TIMEZONE = 'America/Los_Angeles';

    /**
     * @param  array<string, mixed>  $store
     * @return array{id: string, name: string, marketplace: string|null, active: bool}
     */
    public static function store(array $store): array
    {
        return [
            'id' => (string) ($store['storeId'] ?? ''),
            'name' => (string) ($store['storeName'] ?? ''),
            'marketplace' => self::text($store['marketplaceName'] ?? null),
            'active' => (bool) ($store['active'] ?? true),
        ];
    }

    /**
     * @param  array<string, mixed>  $warehouse
     * @return array{id: string, name: string, is_default: bool}
     */
    public static function warehouse(array $warehouse): array
    {
        return [
            'id' => (string) ($warehouse['warehouseId'] ?? ''),
            'name' => (string) ($warehouse['warehouseName'] ?? ''),
            'is_default' => (bool) ($warehouse['isDefault'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $shipment
     * @return array<string, mixed>
     */
    public static function shipment(array $shipment): array
    {
        $weight = is_array($shipment['weight'] ?? null) ? $shipment['weight'] : [];
        $dimensions = is_array($shipment['dimensions'] ?? null) ? $shipment['dimensions'] : [];
        $advanced = is_array($shipment['advancedOptions'] ?? null) ? $shipment['advancedOptions'] : [];
        $items = [];

        foreach (is_array($shipment['shipmentItems'] ?? null) ? $shipment['shipmentItems'] : [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $items[] = [
                'line_item_key' => self::text($item['lineItemKey'] ?? null),
                'sku' => self::text($item['sku'] ?? null),
                'name' => self::text($item['name'] ?? null),
                'quantity' => max(0, (int) ($item['quantity'] ?? 0)),
            ];
        }

        return [
            'id' => (string) ($shipment['shipmentId'] ?? ''),
            'order_id' => self::id($shipment['orderId'] ?? null),
            'order_key' => self::text($shipment['orderKey'] ?? null),
            'order_number' => self::text($shipment['orderNumber'] ?? null),
            'created_at' => self::time($shipment['createDate'] ?? null),
            'ship_date' => self::date($shipment['shipDate'] ?? null),
            'tracking_number' => self::text($shipment['trackingNumber'] ?? null),
            'carrier_code' => self::text($shipment['carrierCode'] ?? null),
            'service_code' => self::text($shipment['serviceCode'] ?? null),
            'cost' => self::money($shipment['shipmentCost'] ?? null, $shipment['insuranceCost'] ?? null),
            'warehouse_id' => self::id($shipment['warehouseId'] ?? null),
            'store_id' => self::id($advanced['storeId'] ?? null),
            'voided' => (bool) ($shipment['voided'] ?? false),
            'is_return_label' => (bool) ($shipment['isReturnLabel'] ?? false),
            'weight_oz' => self::ounces($weight['value'] ?? null, $weight['units'] ?? null),
            'length_in' => self::inches($dimensions['length'] ?? null, $dimensions['units'] ?? null),
            'width_in' => self::inches($dimensions['width'] ?? null, $dimensions['units'] ?? null),
            'height_in' => self::inches($dimensions['height'] ?? null, $dimensions['units'] ?? null),
            'items' => $items,
        ];
    }

    /**
     * A ShipStation timestamp (Pacific time, up to seven fractional digits)
     * as UTC.
     */
    public static function time(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        // PHP reads at most six fractional digits.
        $value = (string) preg_replace('/(\.\d{6})\d+/', '$1', trim($value));

        try {
            $hasZone = preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $value) === 1;

            return ($hasZone ? Carbon::parse($value) : Carbon::parse($value, self::TIMEZONE))->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A ShipStation date or timestamp as Y-m-d (the day as ShipStation shows it).
     */
    public static function date(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return preg_match('/^(\d{4}-\d{2}-\d{2})/', trim($value), $match) === 1 ? $match[1] : null;
    }

    /**
     * A time for ShipStation: Pacific, without an offset.
     */
    public static function format(CarbonInterface $time): string
    {
        return $time->copy()->setTimezone(self::TIMEZONE)->format('Y-m-d\TH:i:s.0000000');
    }

    public static function ounces(mixed $value, mixed $units): ?string
    {
        if (! is_numeric($value) || (float) $value <= 0) {
            return null;
        }

        $ounces = match (strtolower(trim((string) $units))) {
            'pounds', 'pound', 'lb', 'lbs' => (float) $value * 16,
            'grams', 'gram', 'g' => (float) $value / 28.349523125,
            'kilograms', 'kilogram', 'kg' => (float) $value * 35.27396195,
            default => (float) $value,
        };

        return number_format($ounces, 2, '.', '');
    }

    public static function inches(mixed $value, mixed $units): ?string
    {
        if (! is_numeric($value) || (float) $value <= 0) {
            return null;
        }

        $inches = match (strtolower(trim((string) $units))) {
            'cm', 'centimeter', 'centimeters', 'centimetre', 'centimetres' => (float) $value / 2.54,
            default => (float) $value,
        };

        return number_format($inches, 2, '.', '');
    }

    private static function money(mixed $cost, mixed $insurance): ?string
    {
        if (! is_numeric($cost) && ! is_numeric($insurance)) {
            return null;
        }

        return number_format((float) ($cost ?? 0) + (float) ($insurance ?? 0), 2, '.', '');
    }

    private static function id(mixed $value): ?string
    {
        return is_int($value) || (is_string($value) && $value !== '') ? (string) $value : null;
    }

    private static function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
