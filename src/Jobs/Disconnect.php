<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Jobs;

use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\DeadLetter;
use Inventoros\Plugins\ShipStation\ShipStation\ClientFactory;
use Throwable;

/**
 * Removes a connection: unsubscribes its ShipStation webhooks
 * (DELETE /webhooks/{id}), then deletes the connection with its mappings,
 * history and queued work. Orders, shipments and stock in Inventoros are
 * core records and stay.
 *
 * The page marks the connection disconnected at once (so nothing else
 * syncs) and queues this job, so the request never waits on ShipStation.
 * When ShipStation is unreachable the unsubscribe is retried with the
 * kit's backoff; if it still fails, or the credentials no longer work,
 * the connection is deleted anyway and the webhook, which then answers
 * 404, can be removed in ShipStation's settings.
 */
class Disconnect extends IntegrationJob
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
        return 'disconnect';
    }

    protected function requiresSyncableConnection(): bool
    {
        return false;
    }

    protected function perform(Connection $connection): void
    {
        try {
            self::unsubscribe($connection);
        } catch (PermanentError) {
            // Credentials revoked or webhook gone: nothing more to remove.
        }

        self::removeConnection($connection);
    }

    /**
     * Delete by query: the kit updates the job's connection instance after
     * perform(), and a save() on a deleted model would insert it again.
     */
    private static function removeConnection(Connection $connection): void
    {
        Connection::query()->whereKey($connection->id)->delete();
    }

    /**
     * Remove every webhook this connection subscribed. Used here and by
     * hooks/uninstall.php.
     */
    public static function unsubscribe(Connection $connection, int $timeout = 30): int
    {
        $webhooks = ($connection->remote ?? [])['webhooks'] ?? [];

        if ($webhooks === [] || ! $connection->hasCredential('api_key')) {
            return 0;
        }

        $client = app(ClientFactory::class)->make($connection, $timeout);
        $removed = 0;

        foreach ($webhooks as $webhook) {
            $id = (string) ($webhook['id'] ?? '');

            if ($id !== '') {
                $client->unsubscribe($id);
                $removed++;
            }
        }

        $remote = $connection->remote ?? [];
        unset($remote['webhooks'], $remote['webhooks_registered_at']);
        $connection->forceFill(['remote' => $remote])->save();

        return $removed;
    }

    protected function deadLettered(Connection $connection, DeadLetter $letter, Throwable $error): void
    {
        // Out of retries: the user asked to disconnect, so the connection
        // goes regardless.
        self::removeConnection($connection);
    }
}
