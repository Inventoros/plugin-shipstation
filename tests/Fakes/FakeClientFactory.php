<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Fakes;

use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\ShipStation\ClientFactory;
use Inventoros\Plugins\ShipStation\ShipStation\ShipStationClient;

/**
 * Hands every connection its own fake account (keyed by connection id), so
 * tenant tests can tell two accounts apart. The default fake serves any
 * connection without one of its own.
 */
final class FakeClientFactory extends ClientFactory
{
    /** @var array<int, FakeShipStationClient> */
    public array $accounts = [];

    /** @var array<int, int> connection ids served, in order */
    public array $served = [];

    public function __construct(public FakeShipStationClient $default) {}

    public function make(Connection $connection, int $timeout = 30): ShipStationClient
    {
        if (! $connection->hasCredential('api_key') || ! $connection->hasCredential('api_secret')) {
            throw new PermanentError('This connection has no API key.', authentication: true);
        }

        $this->served[] = $connection->id;

        return $this->accounts[$connection->id] ?? $this->default;
    }
}
