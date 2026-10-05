<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Inventoros\Plugins\ShipStation\Kit\Connections\ConnectionHealth;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\Mapping;
use Inventoros\Plugins\ShipStation\Sync\Entities;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * shipstation_sync_status: the health of the organization's ShipStation
 * connections (state, last sync, queue depth, error rate, failed work,
 * orders pushed and shipments recorded). Read only. Core lists and runs it
 * only for users holding shipstation.view (or shipstation.manage) whose
 * token allows it.
 */
#[IsReadOnly]
class SyncStatusTool extends Tool
{
    protected string $name = 'shipstation_sync_status';

    protected string $description = 'Health of the ShipStation connections: state, last sync, queue depth, error rate over 24 hours, failed work waiting for a retry, orders pushed and shipments recorded.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'connection_id' => $schema->integer()->description('Only this connection (optional).'),
        ];
    }

    public function handle(Request $request): Response
    {
        $user = Auth::guard('sanctum')->user() ?? request()?->user();

        if (! $user instanceof User || $user->organization_id === null) {
            return Response::error('Sign in with an Inventoros token.');
        }

        $health = app(ConnectionHealth::class);
        $only = $request->get('connection_id');

        $connections = Connection::query()
            ->forOrganization((int) $user->organization_id)
            ->when($only !== null, fn ($q) => $q->whereKey((int) $only))
            ->orderBy('name')
            ->get();

        if ($only !== null && $connections->isEmpty()) {
            return Response::error('Connection not found in this organization.');
        }

        return Response::json([
            'connections' => $connections->map(fn (Connection $connection) => [
                'id' => $connection->id,
                'name' => $connection->name,
                'status' => $connection->status,
                'orders_pushed' => $this->count($connection, Entities::ORDER),
                'shipments_imported' => $this->count($connection, Entities::SHIPMENT),
            ] + $health->summary($connection))->values()->all(),
        ]);
    }

    private function count(Connection $connection, string $entity): int
    {
        return Mapping::query()
            ->where('connection_id', $connection->id)
            ->where('entity', $entity)
            ->where('status', Mapping::MAPPED)
            ->count();
    }
}
