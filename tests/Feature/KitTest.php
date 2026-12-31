<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use Inventoros\Plugins\ShipStation\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\ShipStation\Kit\Jobs\DeadLetterQueue;
use Inventoros\Plugins\ShipStation\Kit\Mapping\MappingConflict;
use Inventoros\Plugins\ShipStation\Kit\Mapping\MappingStore;
use Inventoros\Plugins\ShipStation\Kit\Models\DeadLetter;
use Inventoros\Plugins\ShipStation\Kit\Models\WebhookInboxEntry;
use Inventoros\Plugins\ShipStation\Kit\Outbox\Outbox;
use Inventoros\Plugins\ShipStation\Kit\Support\CostBudget;
use Inventoros\Plugins\ShipStation\Kit\Support\RetryAfter;
use Inventoros\Plugins\ShipStation\Kit\Sync\CursorStore;
use Inventoros\Plugins\ShipStation\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\ShipStation\Kit\Webhooks\WebhookInbox;
use Inventoros\Plugins\ShipStation\ShipStation\Account;
use Inventoros\Plugins\ShipStation\ShipStation\Carriers;
use Inventoros\Plugins\ShipStation\ShipStation\SyncPolicy;
use Inventoros\Plugins\ShipStation\Tests\Concerns\ShipStationWorld;
use Inventoros\Plugins\ShipStation\Tests\TestCase;
use InvalidArgumentException;

/**
 * The integration kit inside this plugin (its own copy, own tables), and
 * the small ShipStation helpers.
 */
final class KitTest extends TestCase
{
    use ShipStationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_an_inbox_entry_can_be_claimed_exactly_once(): void
    {
        $inbox = app(WebhookInbox::class);
        [$entry] = $inbox->accept($this->account, 'SHIP_NOTIFY', 'evt-1', '{"resource_url":"x"}');
        $copy = WebhookInboxEntry::query()->find($entry->id);

        $this->assertTrue($inbox->claim($entry));
        $this->assertFalse($inbox->claim($copy), 'a second worker gets nothing');

        $inbox->processed($entry);
        $this->assertFalse($inbox->claim($entry->refresh()), 'a processed entry is never claimed again');
        $this->assertSame(1, $entry->attempts);
    }

    public function test_an_abandoned_claim_can_be_taken_over(): void
    {
        $inbox = app(WebhookInbox::class);
        [$entry] = $inbox->accept($this->account, 'SHIP_NOTIFY', 'evt-2', '{"resource_url":"y"}');
        $inbox->claim($entry);
        WebhookInboxEntry::query()->whereKey($entry->id)->update(['updated_at' => now()->subMinutes(20)]);

        $this->assertTrue($inbox->claim($entry->refresh()));
    }

    public function test_the_same_event_id_is_a_duplicate_even_with_another_body(): void
    {
        $inbox = app(WebhookInbox::class);
        [, $first] = $inbox->accept($this->account, 'SHIP_NOTIFY', 'evt-3', '{"a":1}');
        [, $second] = $inbox->accept($this->account, 'SHIP_NOTIFY', 'evt-3', '{"a":2}');

        $this->assertFalse($first);
        $this->assertTrue($second);
    }

    public function test_mappings_are_unique_both_ways(): void
    {
        $store = app(MappingStore::class);
        $a = $store->remember($this->account, 'warehouse', '1');
        $b = $store->remember($this->account, 'warehouse', '2');

        $store->link($a, 'warehouse', $this->main->id);

        $this->expectException(MappingConflict::class);
        $store->link($b, 'warehouse', $this->main->id);
    }

    public function test_the_outbox_coalesces_and_keeps_rows_changed_after_they_were_read(): void
    {
        $outbox = app(Outbox::class);
        $outbox->put($this->account, 'order', 'o1');
        $outbox->put($this->account, 'order', 'o1');
        $read = $outbox->due($this->account, 'order')->sole();
        $this->assertSame(1, $read->coalesced);

        $outbox->put($this->account, 'order', 'o1');

        $this->assertFalse($outbox->done($read), 'changed again while being pushed');
        $this->assertSame(1, $outbox->pending($this->account));
    }

    public function test_cursors_never_move_backwards(): void
    {
        $cursors = app(CursorStore::class);
        $cursors->advance($this->account, 'shipments', 'a', now());
        $cursors->advance($this->account, 'shipments', 'b', now()->subDay());

        $this->assertSame('b', $cursors->get($this->account, 'shipments')->cursor);
        $this->assertTrue($cursors->position($this->account, 'shipments')->gt(now()->subHour()));
    }

    public function test_the_cost_budget_paces_requests(): void
    {
        $budget = CostBudget::for(99, 40, 40 / 60);
        $budget->reset();

        foreach (range(1, 40) as $i) {
            $budget->reserve(1);
        }

        try {
            $budget->reserve(1);
            $this->fail('expected a rate limit');
        } catch (RateLimited $limited) {
            $this->assertSame(2, $limited->retryAfter, '1 request at 40 per minute');
        }
    }

    public function test_retry_after_headers(): void
    {
        $this->assertSame(2, RetryAfter::seconds('2.0'));
        $this->assertSame(5, RetryAfter::seconds(null, 5));
        $this->assertSame(5, RetryAfter::seconds('tomorrow', 5));
        $this->assertSame(5, RetryAfter::seconds('-3', 5));
        $this->assertSame(5, RetryAfter::seconds('1e10', 5));
        $this->assertEqualsWithDelta(30, RetryAfter::seconds(now()->addSeconds(30)->toRfc7231String()), 2);
    }

    public function test_history_never_holds_credentials(): void
    {
        $basic = base64_encode(self::API_KEY.':'.self::API_SECRET);
        $log = app(SyncRecorder::class)->log($this->account, null, 'error', 'Failed with key '.self::API_KEY.', Authorization: Basic '.$basic.' at /webhooks/plugins/shipstation/1/'.self::TOKEN, [
            'context' => ['header' => self::API_SECRET],
        ]);

        $this->assertStringNotContainsString(self::API_KEY, $log->message);
        $this->assertStringNotContainsString($basic, $log->message);
        $this->assertStringNotContainsString(self::TOKEN, $log->message);
        $this->assertStringNotContainsString(self::API_SECRET, json_encode($log->context));
    }

    public function test_a_dead_letter_only_rebuilds_this_plugins_jobs_for_its_own_connection(): void
    {
        $queue = app(DeadLetterQueue::class);
        $base = ['organization_id' => $this->organization->id, 'connection_id' => $this->account->id, 'kind' => 'x', 'error' => 'e', 'failed_at' => now()];

        foreach ([
            ['job' => \Illuminate\Foundation\Bus\PendingDispatch::class, 'args' => []],
            ['job' => \Inventoros\Plugins\ShipStation\Jobs\PushOrder::class, 'args' => [$this->account->id + 1000, 1]],
            ['job' => \Inventoros\Plugins\ShipStation\Jobs\PushOrder::class, 'args' => 'nope'],
        ] as $payload) {
            try {
                $queue->rebuild(DeadLetter::create($base + ['payload' => $payload]));
                $this->fail('expected a refusal');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_order_keys_round_trip_through_the_prefix(): void
    {
        $plain = SyncPolicy::for($this->account);
        $this->assertSame('42', $plain->orderKey(42));
        $this->assertSame(42, $plain->orderIdFromKey('42'));
        $this->assertNull($plain->orderIdFromKey('ebay-42'));

        $this->account->update(['settings' => SyncPolicy::sanitize(['order_key_prefix' => 'inv-'])]);
        $prefixed = SyncPolicy::for($this->account->fresh());
        $this->assertSame('inv-42', $prefixed->orderKey(42));
        $this->assertSame(42, $prefixed->orderIdFromKey('inv-42'));
        $this->assertNull($prefixed->orderIdFromKey('42'));
    }

    public function test_settings_are_sanitized(): void
    {
        $settings = SyncPolicy::sanitize(['push_trigger' => 'whenever', 'order_key_prefix' => 'bad prefix', 'push_delay_seconds' => 99999, 'import_shipments' => 'false', 'shipments_since' => 'garbage', 'unknown' => 1]);

        $this->assertSame('processing', $settings['push_trigger']);
        $this->assertSame('', $settings['order_key_prefix']);
        $this->assertSame(3600, $settings['push_delay_seconds']);
        $this->assertFalse($settings['import_shipments']);
        $this->assertNull($settings['shipments_since']);
        $this->assertArrayNotHasKey('unknown', $settings);
    }

    public function test_carrier_names_and_codes(): void
    {
        $this->assertSame('USPS', Carriers::name('stamps_com'));
        $this->assertSame('FedEx', Carriers::name('fedex'));
        $this->assertSame('Some Regional Courier', Carriers::name('some_regional_courier'));
        $this->assertSame('UPS Ground', Carriers::service('ups_ground'));
        $this->assertSame('FedEx 2 Day', Carriers::service('fedex_2_day'));
        $this->assertSame('ups', Carriers::code('UPS'));
        $this->assertSame('canada_post', Carriers::code('Canada Post'));
        $this->assertSame('other', Carriers::code('Bike courier'));
        $this->assertSame(Account::fingerprint(self::API_KEY), Account::fingerprint(' '.self::API_KEY.' '));
        $this->assertStringNotContainsString(self::API_KEY, Account::fingerprint(self::API_KEY));
    }
}
