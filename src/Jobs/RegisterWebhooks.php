<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Jobs;

use Inventoros\Plugins\ShipStation\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncLog;
use Inventoros\Plugins\ShipStation\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\ShipStation\ShipStation\ClientFactory;
use Inventoros\Plugins\ShipStation\ShipStationPlugin;
use Inventoros\Plugins\ShipStation\Sync\WebhookProcessor;

/**
 * Subscribes the account's SHIP_NOTIFY webhook to this connection's inbox
 * URL (POST /webhooks/subscribe). Runs after a connection test passes.
 *
 * Idempotent: subscriptions this connection made before are removed first,
 * so testing a connection twice never leaves two webhooks behind. The ids
 * are kept on the connection so disconnecting and uninstalling can remove
 * them again.
 *
 * ShipStation can only deliver to a public https address; on any other
 * APP_URL (local development) the job records why and stops, and the
 * scheduled poll keeps shipments flowing.
 */
class RegisterWebhooks extends IntegrationJob
{
    public function __construct(public int $connectionKey) {}

    public function connectionId(): int
    {
        return $this->connectionKey;
    }

    public function arguments(): array
    {
        return [$this->connectionKey];
    }

    public function reference(): ?string
    {
        return 'webhook subscriptions';
    }

    public static function callbackUrl(Connection $connection): string
    {
        return route(ShipStationPlugin::ROUTE.'webhooks.receive', [
            'connection' => $connection->id,
            'token' => (string) $connection->credential('webhook_token'),
        ]);
    }

    /**
     * The address shown in the UI: the token is a credential, so it is
     * masked.
     */
    public static function displayUrl(Connection $connection): string
    {
        return route(ShipStationPlugin::ROUTE.'webhooks.receive', ['connection' => $connection->id, 'token' => 'TOKEN']);
    }

    public static function isPublic(string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return str_starts_with($url, 'https://')
            && $host !== 'localhost'
            && ! str_ends_with($host, '.test')
            && ! str_ends_with($host, '.local')
            && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    protected function perform(Connection $connection): void
    {
        $recorder = app(SyncRecorder::class);

        if (! $connection->hasCredential('webhook_token')) {
            $recorder->log($connection, null, SyncLog::WARNING, 'Webhooks were not registered: the connection has no webhook token. Save the connection settings again.', ['action' => 'webhooks']);

            return;
        }

        $url = self::callbackUrl($connection);

        if (! self::isPublic($url)) {
            $recorder->log($connection, null, SyncLog::WARNING, 'Webhooks were not registered: ShipStation needs a public https address and this site is at '.self::displayUrl($connection).'. The scheduled sync still picks up shipments every 15 minutes.', ['action' => 'webhooks']);

            return;
        }

        $client = app(ClientFactory::class)->make($connection);
        $remote = $connection->remote ?? [];

        foreach ($remote['webhooks'] ?? [] as $webhook) {
            $client->unsubscribe((string) ($webhook['id'] ?? ''));
        }

        $subscribed = [];

        foreach (WebhookProcessor::EVENTS as $event) {
            $subscribed[] = ['id' => $client->subscribe($url, $event, 'Inventoros '.$connection->name), 'event' => $event];
        }

        $connection->forceFill(['remote' => array_merge($remote, [
            'webhooks' => $subscribed,
            'webhooks_registered_at' => now()->toIso8601String(),
        ])])->save();

        $recorder->log($connection, null, SyncLog::INFO, 'Subscribed the ShipStation SHIP_NOTIFY webhook.', ['action' => 'webhooks']);
    }
}
