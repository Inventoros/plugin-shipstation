<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order\Order;
use App\Models\Shipping\Shipment;
use App\Models\User;
use Inventoros\Plugins\ShipStation\Jobs\RunSync;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncLog;
use Inventoros\Plugins\ShipStation\Support\Core;
use Inventoros\Plugins\ShipStation\Tests\Concerns\ShipStationWorld;
use Inventoros\Plugins\ShipStation\Tests\TestCase;

/**
 * A connection's acting user may work in the organization through a
 * membership (Multi-Company, 3PL operator staff) rather than as their home
 * organization: background work acts as them, working in the connection's
 * organization. Someone who is not a member at all still cannot be used.
 */
final class OrganizationMembershipTest extends TestCase
{
    use ShipStationWorld;

    private const MEMBERSHIPS = 'App\\Services\\Organizations\\OrganizationMembershipService';

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(self::MEMBERSHIPS)) {
            $this->markTestSkipped('This core has no organization memberships.');
        }

        $this->setUpWorld();
        $this->mapStores();
        $this->order = $this->order();
    }

    private function outsider(): User
    {
        return $this->makeUser($this->makeOrganization('Elsewhere'), 'admin');
    }

    public function test_a_member_from_another_organization_records_polled_shipments(): void
    {
        $member = $this->outsider();
        app(self::MEMBERSHIPS)->add($this->organization->fresh(), $member, 'admin');
        $this->account->forceFill(['acting_user_id' => $member->id])->save();

        $actor = Core::actor($this->account->fresh());
        $this->assertSame($member->id, $actor->id);
        $this->assertSame($this->organization->id, (int) $actor->organization_id, 'working in the connection\'s organization');

        $this->shipstation->shipments = [$this->shipmentOf($this->order)];
        dispatch(new RunSync($this->account->id, ['shipments'], 'manual'));

        $shipment = Shipment::withoutGlobalScopes()->where('order_id', $this->order->id)->sole();
        $this->assertSame($member->id, (int) $shipment->created_by);
        $this->assertSame($this->organization->id, (int) $shipment->organization_id);
        $this->assertSame(OrderStatus::SHIPPED, $this->order->fresh()->status);
    }

    public function test_a_user_of_another_organization_without_a_membership_is_still_refused(): void
    {
        $this->account->forceFill(['acting_user_id' => $this->outsider()->id])->save();

        $this->shipstation->shipments = [$this->shipmentOf($this->order)];
        dispatch(new RunSync($this->account->id, ['shipments'], 'manual'));

        $this->assertSame(0, Shipment::withoutGlobalScopes()->count());
        $this->assertNotSame(OrderStatus::SHIPPED, $this->order->fresh()->status);
        $this->assertTrue(SyncLog::query()->where('message', 'like', '%no user to act as%')->exists());

        $this->expectException(PermanentError::class);
        Core::actor($this->account->fresh());
    }
}
