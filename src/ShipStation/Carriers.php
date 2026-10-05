<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\ShipStation;

use Illuminate\Support\Str;

/**
 * Readable names for ShipStation carrier and service codes.
 *
 * Inventoros shipments imported from ShipStation use core's manual carrier
 * (the label was bought in ShipStation) with the carrier's name in
 * carrier_name, so core builds the public tracking link for the carriers it
 * knows (USPS, UPS, FedEx, DHL, Canada Post, Purolator).
 */
final class Carriers
{
    private const NAMES = [
        'stamps_com' => 'USPS',
        'usps' => 'USPS',
        'endicia' => 'USPS',
        'ups' => 'UPS',
        'ups_walleted' => 'UPS',
        'fedex' => 'FedEx',
        'fedex_walleted' => 'FedEx',
        'dhl_express' => 'DHL Express',
        'dhl_express_worldwide' => 'DHL Express',
        'dhl_ecommerce' => 'DHL eCommerce',
        'dhl_global_mail' => 'DHL eCommerce',
        'canada_post' => 'Canada Post',
        'purolator_ca' => 'Purolator',
        'ontrac' => 'OnTrac',
        'lasership' => 'LaserShip',
        'globegistics' => 'Globegistics',
        'asendia' => 'Asendia',
        'royal_mail' => 'Royal Mail',
        'australia_post' => 'Australia Post',
        'amazon_buy_shipping' => 'Amazon Buy Shipping',
        'other' => null,
    ];

    /** The carrierCode ShipStation expects for a shipment marked shipped elsewhere. */
    private const CODES = [
        'usps' => 'usps',
        'ups' => 'ups',
        'fedex' => 'fedex',
        'dhl' => 'dhl_express',
        'dhl express' => 'dhl_express',
        'canada post' => 'canada_post',
        'purolator' => 'purolator_ca',
    ];

    public static function name(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        $code = strtolower($code);

        return array_key_exists($code, self::NAMES)
            ? self::NAMES[$code]
            : Str::of($code)->replace('_', ' ')->title()->toString();
    }

    /**
     * "usps_priority_mail" -> "USPS Priority Mail".
     */
    public static function service(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        $words = array_map(static function (string $word): string {
            return in_array($word, ['usps', 'ups', 'dhl', 'fedex', 'us', 'ca', 'intl'], true)
                ? ($word === 'fedex' ? 'FedEx' : strtoupper($word))
                : ucfirst($word);
        }, explode('_', strtolower($code)));

        return implode(' ', $words);
    }

    /**
     * The ShipStation carrierCode for an Inventoros carrier name ("other"
     * when ShipStation has no code for it).
     */
    public static function code(?string $carrierName): string
    {
        $name = strtolower(trim((string) $carrierName));

        foreach (self::CODES as $prefix => $code) {
            if ($name === $prefix || str_starts_with($name, $prefix.' ')) {
                return $code;
            }
        }

        return 'other';
    }
}
