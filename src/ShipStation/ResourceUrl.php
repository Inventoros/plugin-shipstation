<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\ShipStation;

/**
 * The resource_url of a ShipStation webhook.
 *
 * ShipStation webhooks are not signed: the body is only
 * {"resource_url": "...", "resource_type": "SHIP_NOTIFY"}. The plugin never
 * trusts it. It fetches the URL from ShipStation with the connection's own
 * credentials, so a forged delivery can at most make it read real data from
 * the account it is connected to. That is only safe when the URL can point
 * nowhere else: this class accepts exactly https://ssapi.shipstation.com,
 * the /shipments endpoint, and a short list of filter parameters, and
 * rebuilds the URL from those parts (so credentials are never sent to
 * another host, and nothing but shipments is ever requested).
 */
final class ResourceUrl
{
    /** Query parameters ShipStation puts in SHIP_NOTIFY resource URLs, plus the date filters. */
    private const ALLOWED = ['batchId', 'importBatch', 'shipmentId', 'orderId', 'orderNumber', 'storeId', 'shipDateStart', 'shipDateEnd', 'createDateStart', 'createDateEnd'];

    /**
     * The filters to request, or null when the URL is not a ShipStation
     * shipments URL.
     *
     * @return array<string, string>|null
     */
    public static function filters(string $url): ?array
    {
        if ($url === '' || strlen($url) > 2000) {
            return null;
        }

        $parts = parse_url(trim($url));

        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== ShipStationClient::HOST
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || rtrim(strtolower((string) ($parts['path'] ?? '')), '/') !== '/shipments') {
            return null;
        }

        parse_str((string) ($parts['query'] ?? ''), $query);
        $filters = [];

        foreach (self::ALLOWED as $key) {
            $value = $query[$key] ?? null;

            if (is_string($value) && $value !== '' && strlen($value) <= 100 && preg_match('/^[A-Za-z0-9 :._-]+$/', $value) === 1) {
                $filters[$key] = $value;
            }
        }

        // An unfiltered URL would page through every shipment the account has.
        return $filters === [] ? null : $filters;
    }

    public static function valid(string $url): bool
    {
        return self::filters($url) !== null;
    }

    /**
     * A stable id for the delivery, used to drop duplicates in the inbox.
     */
    public static function eventId(string $url): string
    {
        $filters = self::filters($url) ?? [];
        ksort($filters);

        return 'SHIP_NOTIFY:'.hash('sha256', http_build_query($filters));
    }

    public static function reference(string $url): ?string
    {
        $filters = self::filters($url) ?? [];

        return $filters['batchId'] ?? $filters['importBatch'] ?? $filters['shipmentId'] ?? null;
    }
}
