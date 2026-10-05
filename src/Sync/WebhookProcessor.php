<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Sync;

use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncRun;
use Inventoros\Plugins\ShipStation\Kit\Models\WebhookInboxEntry;
use Inventoros\Plugins\ShipStation\ShipStation\ClientFactory;
use Inventoros\Plugins\ShipStation\ShipStation\ResourceUrl;
use Inventoros\Plugins\ShipStation\ShipStation\SyncPolicy;

/**
 * Applies one stored ShipStation webhook delivery.
 *
 * A SHIP_NOTIFY body only says where to look ({"resource_url": ...,
 * "resource_type": "SHIP_NOTIFY"}). The shipments are fetched from
 * ShipStation with the connection's own credentials, which is also what
 * makes an unsigned webhook safe to act on: nothing in the body is trusted
 * except a ShipStation shipments URL (ResourceUrl), and what is recorded is
 * what ShipStation itself returns.
 */
final class WebhookProcessor
{
    public const SHIP_NOTIFY = 'SHIP_NOTIFY';

    /** Event types the plugin subscribes to. */
    public const EVENTS = [self::SHIP_NOTIFY];

    private const MAX_PAGES = 20;

    public function __construct(private readonly ShipmentFeed $feed) {}

    /**
     * @return string|null why the delivery was ignored, or null when applied
     */
    public function process(Connection $connection, WebhookInboxEntry $entry, SyncRun $run): ?string
    {
        if ($entry->topic !== self::SHIP_NOTIFY) {
            return "{$entry->topic} deliveries are not used.";
        }

        if (! SyncPolicy::for($connection)->importsShipments()) {
            return 'Shipment import is turned off for this connection.';
        }

        $url = (string) ($entry->data()['resource_url'] ?? '');

        if (! ResourceUrl::valid($url)) {
            return 'The delivery does not point at ShipStation shipments.';
        }

        $client = app(ClientFactory::class)->make($connection);
        $page = 1;

        for ($pages = 0; $pages < self::MAX_PAGES; $pages++) {
            $result = $client->resource($url, $page);
            $this->feed->apply($connection, $result, $run);

            if (($page = $result->nextPage()) === null) {
                break;
            }
        }

        return null;
    }
}
