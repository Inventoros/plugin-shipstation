<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\ShipStation;

use Inventoros\Plugins\ShipStation\Kit\Connections\ConnectionTester;
use Inventoros\Plugins\ShipStation\Kit\Connections\TestResult;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\IntegrationException;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;

/**
 * Tests a connection with GET /stores: the cheapest authenticated call that
 * also says what the account sells through. Runs only inside the kit's
 * TestConnection job, never in a web request.
 */
final class ShipStationConnectionTester implements ConnectionTester
{
    public function __construct(private readonly ClientFactory $clients) {}

    public function test(Connection $connection): TestResult
    {
        try {
            $stores = $this->clients->make($connection, 20)->stores();
        } catch (IntegrationException $error) {
            return TestResult::failed($error->getMessage());
        }

        $active = array_values(array_filter($stores, fn (array $store) => $store['active']));

        // The test replaces the connection's remote details: keep the
        // webhook subscriptions, which disconnecting must remove again.
        $kept = array_intersect_key($connection->remote ?? [], array_flip(['webhooks', 'webhooks_registered_at']));

        return TestResult::passed(
            sprintf('ShipStation answered with %d store(s).', count($stores)),
            [
                'stores' => count($stores),
                'active_stores' => count($active),
                'store_names' => array_slice(array_map(fn (array $store) => $store['name'], $active), 0, 10),
            ] + $kept,
        );
    }
}
