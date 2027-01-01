<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use Inventoros\Plugins\ShipStation\ShipStation\Normalizer;
use PHPUnit\Framework\TestCase;

final class ShipmentUnitsTest extends TestCase
{
    public function test_metric_dimensions_use_inches_in_the_shipment_record(): void
    {
        foreach (['cm', 'Centimeter', ' centimetres ', 'centimeters'] as $unit) {
            $dimensions = ['units' => $unit, 'length' => 25.4, 'width' => 5.08, 'height' => 2.54];
            $shipment = Normalizer::shipment(['dimensions' => $dimensions]);
            $this->assertSame(['10.00', '2.00', '1.00'], [$shipment['length_in'], $shipment['width_in'], $shipment['height_in']]);
        }
    }
}
