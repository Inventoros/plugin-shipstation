<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\ShipStation;

use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Kit;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Support\CostBudget;

/**
 * Builds the client for a connection. Resolved from the container, so the
 * tests swap in a factory that returns a fake client.
 *
 * The base URL is fixed: ShipStation API v1 lives at one host, so no
 * user-entered address is ever requested (no SSRF surface).
 */
class ClientFactory
{
    public function make(Connection $connection, int $timeout = 30): ShipStationClient
    {
        $key = $connection->credential('api_key');
        $secret = $connection->credential('api_secret');

        if ($key === null || $secret === null) {
            throw new PermanentError('This connection has no API key. Add the ShipStation API key and secret in the connection settings.', authentication: true);
        }

        return new HttpShipStationClient(
            $key,
            $secret,
            self::budget($connection),
            $timeout,
            HttpShipStationClient::BASE_URL,
            self::windowKey($connection),
        );
    }

    /**
     * The connection's share of ShipStation's 40 requests per minute.
     */
    public static function budget(Connection $connection): CostBudget
    {
        return CostBudget::for($connection->id, HttpShipStationClient::LIMIT, HttpShipStationClient::RATE);
    }

    /**
     * Where a spent rate-limit window is remembered until it resets.
     */
    public static function windowKey(Connection $connection): string
    {
        return Kit::key('window', $connection->id);
    }

    /**
     * Forget the connection's rate-limit state (tests, a new API key).
     */
    public static function resetLimits(Connection $connection): void
    {
        self::budget($connection)->reset();
        \Illuminate\Support\Facades\Cache::forget(self::windowKey($connection));
    }
}
