<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\TransientError;
use Inventoros\Plugins\ShipStation\ShipStation\ClientFactory;
use Inventoros\Plugins\ShipStation\ShipStation\HttpShipStationClient;
use Inventoros\Plugins\ShipStation\ShipStation\Normalizer;
use Inventoros\Plugins\ShipStation\ShipStation\ResourceUrl;
use Inventoros\Plugins\ShipStation\Tests\Concerns\ShipStationWorld;
use Inventoros\Plugins\ShipStation\Tests\Fakes\FakeShipStationClient;
use Inventoros\Plugins\ShipStation\Tests\TestCase;

/**
 * The real HTTP client against recorded ShipStation responses (Http::fake):
 * authentication, request shapes, normalization, errors and the webhook
 * resource URL guard. Nothing leaves the test.
 */
final class HttpClientTest extends TestCase
{
    use ShipStationWorld;

    private HttpShipStationClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();

        $this->app->instance(ClientFactory::class, new ClientFactory);
        ClientFactory::resetLimits($this->account);
        $this->client = app(ClientFactory::class)->make($this->account);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private static function ok(mixed $body, array $headers = []): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response($body, 200, $headers + ['X-Rate-Limit-Limit' => '40', 'X-Rate-Limit-Remaining' => '39', 'X-Rate-Limit-Reset' => '58']);
    }

    public function test_requests_use_basic_auth_against_the_v1_api(): void
    {
        Http::fake(['ssapi.shipstation.com/stores*' => self::ok(FakeShipStationClient::fixture('stores'))]);

        $stores = $this->client->stores();

        Http::assertSent(fn (Request $request) => $request->url() === 'https://ssapi.shipstation.com/stores?showInactive=true'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode(self::API_KEY.':'.self::API_SECRET)));
        $this->assertSame(['id' => '12345', 'name' => 'Inventoros Orders', 'marketplace' => 'ShipStation', 'active' => true], $stores[0]);
        $this->assertFalse($stores[2]['active']);
    }

    public function test_warehouses_are_normalized(): void
    {
        Http::fake(['ssapi.shipstation.com/warehouses' => self::ok(FakeShipStationClient::fixture('warehouses'))]);

        $this->assertSame([
            ['id' => '2001', 'name' => 'Main warehouse', 'is_default' => true],
            ['id' => '2002', 'name' => 'Annex', 'is_default' => false],
        ], $this->client->warehouses());
    }

    public function test_createorder_posts_the_order_and_returns_its_id(): void
    {
        Http::fake(['ssapi.shipstation.com/orders/createorder' => self::ok(FakeShipStationClient::fixture('create_order'))]);

        $result = $this->client->createOrder(['orderKey' => '1', 'orderNumber' => 'ORD-0001']);

        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['orderKey'] === '1');
        $this->assertSame(['order_id' => '94113592', 'order_key' => '1', 'order_number' => 'ORD-0001', 'status' => 'awaiting_shipment'], $result);
    }

    public function test_shipments_are_read_with_their_items_and_normalized(): void
    {
        $page = FakeShipStationClient::fixture('shipments');
        $page['shipments'][0]['orderKey'] = '42';
        Http::fake(['ssapi.shipstation.com/shipments*' => self::ok($page)]);

        $result = $this->client->shipments(['shipDateStart' => '2026-10-01']);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'shipDateStart=2026-10-01')
            && str_contains($request->url(), 'includeShipmentItems=true')
            && str_contains($request->url(), 'sortBy=ShipDate'));
        $shipment = $result->items[0];
        $this->assertSame('50001', $shipment['id']);
        $this->assertSame('42', $shipment['order_key']);
        $this->assertSame('2026-10-02', $shipment['ship_date']);
        $this->assertSame('2026-10-02T16:15:42+00:00', $shipment['created_at']->toIso8601String(), 'Pacific daylight time');
        $this->assertSame('7.95', $shipment['cost']);
        $this->assertSame('stamps_com', $shipment['carrier_code']);
        $this->assertSame('24.00', $shipment['weight_oz']);
        $this->assertSame(2, $shipment['items'][0]['quantity']);
        $this->assertFalse($result->hasNextPage());
    }

    public function test_a_webhook_resource_url_is_fetched_only_from_shipstation_shipments(): void
    {
        Http::fake(['ssapi.shipstation.com/shipments*' => self::ok(FakeShipStationClient::fixture('shipments'))]);

        $this->client->resource('https://ssapi.shipstation.com/shipments?batchId=12345678&includeShipmentItems=False');

        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://ssapi.shipstation.com/shipments?batchId=12345678&includeShipmentItems=true'));

        foreach ([
            'https://evil.example.com/shipments?batchId=1',
            'http://ssapi.shipstation.com/shipments?batchId=1',
            'https://ssapi.shipstation.com.evil.example.com/shipments?batchId=1',
            'https://user:pass@ssapi.shipstation.com/shipments?batchId=1',
            'https://ssapi.shipstation.com:8443/shipments?batchId=1',
            'https://ssapi.shipstation.com/orders?orderId=1',
            'https://ssapi.shipstation.com/shipments',
            'https://ssapi.shipstation.com/shipments?foo=bar',
            'not a url',
        ] as $url) {
            $this->assertFalse(ResourceUrl::valid($url), $url);

            try {
                $this->client->resource($url);
                $this->fail("{$url} should be refused");
            } catch (PermanentError) {
                $this->addToAssertionCount(1);
            }
        }

        Http::assertSentCount(1);
    }

    public function test_a_resource_url_keeps_only_known_filters(): void
    {
        $this->assertSame(['batchId' => '42', 'storeId' => '7'], ResourceUrl::filters('https://ssapi.shipstation.com/shipments?batchId=42&storeId=7&pageSize=500&callback=x'));
        $this->assertSame(ResourceUrl::eventId('https://ssapi.shipstation.com/shipments?batchId=42&includeShipmentItems=False'), ResourceUrl::eventId('https://ssapi.shipstation.com/shipments?includeShipmentItems=true&batchId=42'));
    }

    public function test_webhook_subscriptions(): void
    {
        Http::fake([
            'ssapi.shipstation.com/webhooks/subscribe' => self::ok(FakeShipStationClient::fixture('subscribe')),
            'ssapi.shipstation.com/webhooks/76543' => Http::response('', 200),
            'ssapi.shipstation.com/webhooks/1' => Http::response(['Message' => 'Not found'], 404),
            'ssapi.shipstation.com/webhooks' => self::ok(FakeShipStationClient::fixture('webhooks')),
        ]);

        $this->assertSame('76543', $this->client->subscribe('https://inventory.example.com/webhooks/plugins/shipstation/1/x', 'SHIP_NOTIFY', 'Inventoros'));
        $this->assertSame([['id' => '76543', 'url' => 'https://inventory.example.com/webhooks/plugins/shipstation/1/TOKEN', 'event' => 'SHIP_NOTIFY', 'name' => 'Inventoros Main account']], $this->client->webhooks());
        $this->client->unsubscribe('76543');
        $this->client->unsubscribe('1');

        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['event'] === 'SHIP_NOTIFY' && $request['target_url'] === 'https://inventory.example.com/webhooks/plugins/shipstation/1/x');
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/webhooks/76543'));
    }

    public function test_errors_become_kit_exceptions_without_credentials(): void
    {
        Http::fake(['ssapi.shipstation.com/*' => Http::sequence()
            ->push(['Message' => 'Unauthorized'], 401)
            ->push(FakeShipStationClient::fixture('error_400'), 400)
            ->push('Service Unavailable', 503)
            ->push(['message' => 'Too Many Requests'], 429, ['X-Rate-Limit-Remaining' => '0', 'X-Rate-Limit-Reset' => '17'])]);

        foreach ([
            [PermanentError::class, 'refused the API key and secret', true],
            [PermanentError::class, 'shipTo.country: The field country must be a string with a maximum length of 2.', false],
            [TransientError::class, 'HTTP 503', false],
            [RateLimited::class, 'rate limit', false],
        ] as [$class, $text, $authentication]) {
            ClientFactory::resetLimits($this->account);

            try {
                $this->client->stores();
                $this->fail("expected {$class}");
            } catch (PermanentError|TransientError $error) {
                $this->assertInstanceOf($class, $error);
                $this->assertStringContainsString($text, $error->getMessage());
                $this->assertStringNotContainsString(self::API_SECRET, $error->getMessage());

                if ($error instanceof PermanentError) {
                    $this->assertSame($authentication, $error->authentication);
                }

                if ($error instanceof RateLimited) {
                    $this->assertSame(17, $error->retryAfter, 'X-Rate-Limit-Reset');
                }
            }
        }
    }

    public function test_pacific_times_and_units(): void
    {
        $this->assertSame('2026-01-15T18:00:00+00:00', Normalizer::time('2026-01-15T10:00:00.0000000')->toIso8601String(), 'PST is UTC-8');
        $this->assertSame('2026-07-15T17:00:00+00:00', Normalizer::time('2026-07-15T10:00:00')->toIso8601String(), 'PDT is UTC-7');
        $this->assertSame('2026-07-15T10:00:00+00:00', Normalizer::time('2026-07-15T10:00:00Z')->toIso8601String());
        $this->assertNull(Normalizer::time('nonsense'));
        $this->assertSame('2026-07-15T03:00:00.0000000', Normalizer::format(\Illuminate\Support\Carbon::parse('2026-07-15T10:00:00Z')));
        $this->assertSame('16.00', Normalizer::ounces(1, 'pounds'));
        $this->assertSame('3.53', Normalizer::ounces(100, 'grams'));
        $this->assertSame('3.94', Normalizer::inches(10, 'centimeters'));
        $this->assertNull(Normalizer::ounces(0, 'ounces'));
    }
}
