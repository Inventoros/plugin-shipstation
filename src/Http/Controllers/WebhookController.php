<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inventoros\Plugins\ShipStation\Jobs\ProcessWebhook;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Webhooks\WebhookInbox;
use Inventoros\Plugins\ShipStation\ShipStation\ResourceUrl;
use Inventoros\Plugins\ShipStation\Sync\WebhookProcessor;

/**
 * POST /webhooks/plugins/shipstation/{connection}/{token}
 *
 * Outside the web group (no session, no CSRF). ShipStation does not sign
 * its webhooks, so authenticity rests on two things:
 *
 *  - the URL carries a random 40-character token per connection, compared
 *    in constant time; a wrong or missing token is refused (401) and
 *    nothing is stored;
 *  - the body is never trusted. It only names a resource_url, which must be
 *    a ShipStation shipments URL; the job fetches it from ShipStation with
 *    the connection's credentials and records what ShipStation returns.
 *
 * In order: the connection exists and is not disconnected (404), the token
 * matches (401), the body is a SHIP_NOTIFY with a ShipStation resource URL
 * (other event types are acknowledged and dropped; a foreign URL is a 400),
 * the delivery goes into the inbox once per resource URL (a duplicate is
 * acknowledged and dropped), and a job is queued. ShipStation gets 200 at
 * once; the request never waits on ShipStation.
 */
final class WebhookController extends Controller
{
    public function __invoke(Request $request, int $connection, string $token): JsonResponse
    {
        $record = Connection::query()->find($connection);

        if ($record === null || $record->status === Connection::DISCONNECTED || ! $record->hasCredential('webhook_token')) {
            return response()->json(['message' => 'Unknown connection.'], 404);
        }

        if (! hash_equals((string) $record->credential('webhook_token'), $token)) {
            return response()->json(['message' => 'Invalid token.'], 401);
        }

        $body = $request->getContent();
        $data = json_decode($body, true);

        if (! is_array($data) || strlen($body) > 16384) {
            return response()->json(['message' => 'Missing or invalid body.'], 400);
        }

        $type = strtoupper((string) ($data['resource_type'] ?? ''));
        $url = (string) ($data['resource_url'] ?? '');

        if (! in_array($type, WebhookProcessor::EVENTS, true)) {
            return response()->json(['message' => 'Event not handled.'], 200);
        }

        if (! ResourceUrl::valid($url)) {
            return response()->json(['message' => 'The resource URL is not a ShipStation shipments URL.'], 400);
        }

        [$entry, $duplicate] = app(WebhookInbox::class)->accept(
            $record,
            $type,
            ResourceUrl::eventId($url),
            (string) json_encode(['resource_url' => $url, 'resource_type' => $type]),
            ResourceUrl::reference($url),
            now(),
        );

        if ($duplicate) {
            return response()->json(['message' => 'Already received.'], 200);
        }

        ProcessWebhook::dispatch($record->id, $entry->id);

        return response()->json(['message' => 'Received.'], 200);
    }
}
