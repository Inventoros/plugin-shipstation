<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\ShipStation\Jobs\PushOrder;
use Inventoros\Plugins\ShipStation\Jobs\PushOrders;
use Inventoros\Plugins\ShipStation\Kit\Connections\ConnectionHealth;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\TransientError;
use Inventoros\Plugins\ShipStation\Kit\Jobs\RetryDecision;
use Inventoros\Plugins\ShipStation\Kit\Jobs\RetryPolicy;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\DeadLetter;
use Inventoros\Plugins\ShipStation\Kit\Models\OutboxEntry;
use Inventoros\Plugins\ShipStation\Kit\Outbox\Outbox;
use Inventoros\Plugins\ShipStation\ShipStation\ClientFactory;
use Inventoros\Plugins\ShipStation\Tests\Concerns\ShipStationWorld;
use Inventoros\Plugins\ShipStation\Tests\Fakes\FakeShipStationClient;
use Inventoros\Plugins\ShipStation\Tests\TestCase;

/**
 * ShipStation's 40 requests per minute (X-Rate-Limit-* headers and 429),
 * 5xx retries with backoff then dead-letter, permanent failures, and the
 * circuit breaker, through the real HTTP client against faked responses.
 */
final class RetryAndRateLimitTest extends TestCase
{
    use ShipStationWorld;

    private const CREATE = 'ssapi.shipstation.com/orders/createorder';

    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld(['push_trigger' => 'manual']);
        $this->orderId = $this->order()->id;

        // The real client, against faked HTTP responses.
        $this->app->instance(ClientFactory::class, new ClientFactory);
        ClientFactory::resetLimits($this->account);
        app(Outbox::class)->put($this->account, PushOrders::KIND, PushOrders::subject($this->orderId));
        $this->account->update(['settings' => array_merge($this->account->settings, ['push_trigger' => 'processing'])]);
    }

    /**
     * A second ready order, queued in the outbox but not pushed yet.
     */
    private function quietOrder(): \App\Models\Order\Order
    {
        $settings = $this->account->settings;
        $this->account->update(['settings' => array_merge($settings, ['push_trigger' => 'manual'])]);
        $order = $this->order([[$this->bolt, 1]]);
        $this->account->update(['settings' => $settings]);
        app(Outbox::class)->put($this->account, PushOrders::KIND, PushOrders::subject($order->id));

        return $order;
    }

    private function push(int $attempt = 1, int $throttles = 0): void
    {
        $job = new PushOrders($this->account->id);
        $job->attempt = $attempt;
        $job->throttles = $throttles;
        $job->handle();
    }

    /**
     * @return array<string, string>
     */
    private static function limit(int $remaining, int $reset = 42): array
    {
        return ['X-Rate-Limit-Limit' => '40', 'X-Rate-Limit-Remaining' => (string) $remaining, 'X-Rate-Limit-Reset' => (string) $reset];
    }

    public function test_a_429_waits_for_the_window_to_reset_without_using_an_attempt(): void
    {
        Queue::fake();
        Http::fake([self::CREATE => Http::response(['message' => 'Too Many Requests'], 429, self::limit(0, 23))]);

        $this->push();

        Queue::assertPushed(PushOrders::class, fn (PushOrders $job) => $job->attempt === 1 && $job->throttles === 1
            && abs(now()->diffInSeconds($job->delay, false) - 23) <= 1);
        $this->assertSame(0, DeadLetter::query()->count());
        $this->assertSame(0, $this->account->fresh()->consecutive_failures, 'a rate limit is not a failure');
        $this->assertSame(1, OutboxEntry::query()->count(), 'the order waits in the outbox');
    }

    public function test_after_the_wait_the_push_goes_through(): void
    {
        Http::fake([self::CREATE => Http::sequence()
            ->push(['message' => 'Too Many Requests'], 429, self::limit(0, 5))
            ->push(FakeShipStationClient::fixture('create_order'), 200, self::limit(38))]);

        Queue::fake();
        $this->push();

        // Before the window resets nothing is sent.
        $this->push(throttles: 1);
        Http::assertSentCount(1);

        $this->travel(6)->seconds();
        $this->push(throttles: 2);

        Http::assertSentCount(2);
        $this->assertSame(0, OutboxEntry::query()->count());
        $this->assertSame('94113592', $this->orderMapping(\App\Models\Order\Order::query()->withoutGlobalScopes()->find($this->orderId))->meta('ss_order_id'));
    }

    public function test_a_spent_window_waits_before_sending_anything_more(): void
    {
        Queue::fake();
        // The last allowed request of the window, reported by ShipStation.
        Http::fake([self::CREATE => Http::response(FakeShipStationClient::fixture('create_order'), 200, self::limit(0, 31))]);
        $this->quietOrder();

        $this->push();

        Http::assertSentCount(1);
        Queue::assertPushed(PushOrders::class, fn (PushOrders $job) => $job->throttles === 1
            && abs(now()->diffInSeconds($job->delay, false) - 31) <= 1);
        $this->assertSame(1, OutboxEntry::query()->count(), 'the second order waits for the next window');
    }

    public function test_requests_are_paced_to_forty_a_minute(): void
    {
        Queue::fake();
        Http::fake();
        ClientFactory::budget($this->account)->observe(0, 40, 40 / 60);

        $this->push();

        Http::assertNothingSent();
        Queue::assertPushed(PushOrders::class, fn (PushOrders $job) => $job->throttles === 1
            && abs(now()->diffInSeconds($job->delay, false) - 2) <= 1);
    }

    public function test_a_5xx_is_retried_with_backoff(): void
    {
        Queue::fake();
        Http::fake([self::CREATE => Http::response('upstream error', 503)]);

        $this->push();

        Queue::assertPushed(PushOrders::class, fn (PushOrders $job) => $job->attempt === 2
            && abs(now()->diffInSeconds($job->delay, false) - 15) <= 1);
        $this->assertSame(1, $this->account->fresh()->consecutive_failures);
        $this->assertSame(0, DeadLetter::query()->count());
    }

    public function test_the_last_5xx_attempt_is_dead_lettered_and_announced(): void
    {
        Queue::fake();
        Http::fake([self::CREATE => Http::response('upstream error', 503)]);
        $failed = [];
        add_action('shipstation_sync_failed', function ($connection, $letter) use (&$failed) {
            $failed[] = $letter->id;
        });

        $this->push(attempt: 5);

        Queue::assertNotPushed(PushOrders::class);
        $letter = DeadLetter::query()->sole();
        $this->assertSame('push_orders', $letter->kind);
        $this->assertSame(5, $letter->attempts);
        $this->assertStringContainsString('HTTP 503', $letter->error);
        $this->assertSame([$letter->id], $failed);
        $this->assertSame(1, OutboxEntry::query()->count(), 'the work is kept');
    }

    public function test_a_validation_error_fails_only_that_order(): void
    {
        $second = $this->quietOrder();
        Http::fake([self::CREATE => Http::sequence()
            ->push(FakeShipStationClient::fixture('error_400'), 400, self::limit(39))
            ->push(FakeShipStationClient::fixture('create_order'), 200, self::limit(38))]);

        $this->push();

        $letter = DeadLetter::query()->sole();
        $this->assertSame('push_order', $letter->kind);
        $this->assertSame("order #{$this->orderId}", $letter->reference);
        $this->assertStringContainsString('maximum length of 2', $letter->error);
        $this->assertNotNull($this->orderMapping($second));
        $this->assertSame(0, OutboxEntry::query()->count());
        $this->assertSame(Connection::CONNECTED, $this->account->fresh()->status);
    }

    public function test_rejected_credentials_stop_the_connection_at_once(): void
    {
        Queue::fake();
        Http::fake([self::CREATE => Http::response(['Message' => 'Unauthorized'], 401)]);

        $this->push();

        Queue::assertNotPushed(PushOrders::class);
        $account = $this->account->fresh();
        $this->assertSame(Connection::ERROR, $account->status);
        $this->assertStringContainsString('refused the API key', $account->last_error);
        $this->assertStringNotContainsString(self::API_SECRET, $account->last_error);
        $this->assertSame(1, DeadLetter::query()->count());
        $this->assertSame(1, OutboxEntry::query()->count());
    }

    public function test_five_failures_in_a_row_open_the_circuit_and_resume_closes_it(): void
    {
        $health = app(ConnectionHealth::class);

        foreach (range(1, 5) as $i) {
            $health->recordFailure($this->account->refresh(), 'HTTP 503');
        }

        $account = $this->account->fresh();
        $this->assertTrue($account->isPaused());
        $this->assertSame('paused', $health->state($account));

        Http::fake();
        $this->push();
        Http::assertNothingSent();
        $this->assertSame(1, OutboxEntry::query()->count());

        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.connections.resume', $account))->assertRedirect();
        $this->assertTrue($this->account->fresh()->canSync());
    }

    public function test_a_failed_order_is_retried_from_the_failed_list(): void
    {
        Http::fake([self::CREATE => Http::sequence()
            ->push(FakeShipStationClient::fixture('error_400'), 400, self::limit(39))
            ->push(FakeShipStationClient::fixture('create_order'), 200, self::limit(38))]);
        $this->push();
        $letter = DeadLetter::query()->sole();

        $this->actingAs($this->admin)->post(route('plg.shipstation.actions.failed.retry', $letter))->assertRedirect();

        $this->assertNotNull($letter->fresh()->resolved_at);
        $this->assertSame('94113592', $this->orderMapping(\App\Models\Order\Order::query()->withoutGlobalScopes()->find($this->orderId))->meta('ss_order_id'));
        $this->assertSame(PushOrder::class, $letter->payload['job']);
        $this->assertSame(0, DeadLetter::query()->whereNull('resolved_at')->count());
    }

    public function test_the_retry_policy(): void
    {
        $policy = new RetryPolicy;

        $this->assertSame(RetryDecision::RETRY, $policy->decide(new TransientError('x'), 1, 0)->action);
        $this->assertSame([15, 60, 240, 900], [$policy->delayBefore(2), $policy->delayBefore(3), $policy->delayBefore(4), $policy->delayBefore(5)]);
        $this->assertSame(RetryDecision::DEAD_LETTER, $policy->decide(new TransientError('x'), 5, 0)->action);
        $this->assertSame(RetryDecision::DEAD_LETTER, $policy->decide(new PermanentError('x'), 1, 0)->action);

        $throttle = $policy->decide(new RateLimited('x', 12), 5, 3);
        $this->assertSame(RetryDecision::THROTTLE, $throttle->action, 'a rate limit on the last attempt still waits');
        $this->assertSame(12, $throttle->delay);
        $this->assertSame(RetryDecision::DEAD_LETTER, $policy->decide(new RateLimited('x', 1), 1, 30)->action);
    }
}
