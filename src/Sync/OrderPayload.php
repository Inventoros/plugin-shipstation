<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Sync;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Scopes\OrganizationScope;
use App\Services\Shipping\ShipmentService;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\ShipStation\Normalizer;
use Inventoros\Plugins\ShipStation\ShipStation\SyncPolicy;

/**
 * The POST /orders/createorder body for an Inventoros order.
 *
 *  - orderKey is the Inventoros order id (with the connection's optional
 *    prefix), so pushing the same order again updates it in ShipStation;
 *    orderNumber is the Inventoros order number.
 *  - Each line carries lineItemKey (the Inventoros order line id), SKU,
 *    name, quantity, unit price and, when Inventoros knows it, the unit
 *    weight in ounces. ShipStation sends lineItemKey back on its shipments,
 *    which is how a partial shipment finds its lines.
 *  - Ship-to is the address core would put on a label (the customer's
 *    shipping address, else billing, else the order's free-text address).
 *  - The store and ship-from warehouse come from the store mapping.
 *
 * Nothing secret goes to ShipStation; costs and margins stay in Inventoros.
 */
final class OrderPayload
{
    /** @var array<int, string> */
    public array $warnings = [];

    /**
     * @return array<string, mixed>
     */
    public function build(Connection $connection, Order $order, string $status = 'awaiting_shipment'): array
    {
        $this->warnings = [];
        $organizationId = (int) $order->organization_id;
        $policy = SyncPolicy::for($connection);
        $stores = app(Stores::class);
        $address = $this->address(app(ShipmentService::class)->defaultToAddress($order), (string) $order->order_number);

        $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get();
        $variants = ProductVariant::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organizationId)
            ->whereIn('id', $items->pluck('product_variant_id')->filter()->unique()->values())
            ->get()->keyBy('id');
        $products = Product::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organizationId)
            ->whereIn('id', $items->pluck('product_id')->filter()->unique()->values())
            ->get()->keyBy('id');

        $lines = [];
        $totalOunces = 0.0;
        $weighed = true;

        foreach ($items as $item) {
            $variant = $item->product_variant_id === null ? null : $variants->get($item->product_variant_id);
            $product = $item->product_id === null ? null : $products->get($item->product_id);
            $ounces = $this->unitOunces($variant, $product);

            $line = [
                'lineItemKey' => (string) $item->id,
                'sku' => $item->sku ?: ($variant?->sku ?? $product?->sku),
                'name' => $this->lineName($item, $variant),
                'quantity' => (int) $item->quantity,
                'unitPrice' => round((float) $item->unit_price, 2),
            ];

            if ($ounces !== null) {
                $line['weight'] = ['value' => round($ounces, 2), 'units' => 'ounces'];
                $totalOunces += $ounces * (int) $item->quantity;
            } else {
                $weighed = false;
            }

            $lines[] = $line;
        }

        $warehouseId = $order->warehouse_id === null ? null : (int) $order->warehouse_id;
        $advanced = array_filter([
            'storeId' => ($store = $stores->storeFor($connection, $order)) === null ? null : (int) $store,
            'warehouseId' => ($from = $stores->shipFromFor($connection, $warehouseId)) === null ? null : (int) $from,
            'source' => 'Inventoros',
            'customField1' => 'Inventoros '.$order->order_number,
        ], fn ($value) => $value !== null);

        $orderedAt = $order->order_date ?? $order->created_at ?? now();

        $payload = [
            'orderNumber' => (string) $order->order_number,
            'orderKey' => $policy->orderKey((int) $order->id),
            'orderDate' => Normalizer::format($orderedAt),
            'orderStatus' => $status,
            'customerUsername' => $order->customer_email ?: null,
            'customerEmail' => $order->customer_email ?: null,
            'billTo' => ['name' => $address['name']],
            'shipTo' => $address,
            'items' => $lines,
            'amountPaid' => round((float) $order->amount_paid, 2),
            'taxAmount' => round((float) $order->tax, 2),
            'shippingAmount' => round((float) $order->shipping, 2),
            'internalNotes' => $order->notes === null ? null : mb_substr((string) $order->notes, 0, 1000),
            'advancedOptions' => $advanced,
        ];

        if ($weighed && $totalOunces > 0) {
            $payload['weight'] = ['value' => round($totalOunces, 2), 'units' => 'ounces'];
        }

        return $payload;
    }

    /**
     * A hash of what was pushed, so an unchanged order is not sent again.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function hash(array $payload): string
    {
        return hash('sha256', (string) json_encode($payload));
    }

    /**
     * @param  array<string, string|null>  $address  core's label address
     * @return array<string, mixed>
     */
    private function address(array $address, string $orderNumber): array
    {
        $country = $this->country($address['country'] ?? null);

        $shipTo = [
            'name' => $address['name'] ?: $address['company'] ?: 'Order '.$orderNumber,
            'company' => $address['company'] ?? null,
            'street1' => $address['street1'] ?? null,
            'street2' => $address['street2'] ?? null,
            'city' => $address['city'] ?? null,
            'state' => $address['state'] ?? null,
            'postalCode' => $address['zip'] ?? null,
            'country' => $country,
            'phone' => $address['phone'] ?? null,
        ];

        if ($shipTo['street1'] === null || $shipTo['city'] === null || $shipTo['postalCode'] === null || $country === null) {
            $this->warnings[] = "Order {$orderNumber} has an incomplete ship-to address; complete it in ShipStation before buying a label.";
        }

        return $shipTo;
    }

    private function country(?string $country): ?string
    {
        $value = strtolower(trim((string) $country));

        if ($value === '') {
            return null;
        }

        if ($value !== 'uk' && preg_match('/^[a-z]{2}$/', $value) === 1) {
            return strtoupper($value);
        }

        return [
            'united states' => 'US', 'united states of america' => 'US', 'usa' => 'US',
            'canada' => 'CA', 'united kingdom' => 'GB', 'great britain' => 'GB', 'uk' => 'GB',
            'australia' => 'AU', 'new zealand' => 'NZ', 'ireland' => 'IE', 'mexico' => 'MX',
            'germany' => 'DE', 'france' => 'FR', 'spain' => 'ES', 'italy' => 'IT', 'netherlands' => 'NL',
        ][$value] ?? null;
    }

    private function lineName(OrderItem $item, ?ProductVariant $variant): string
    {
        $name = (string) ($item->product_name ?: 'Item '.$item->id);
        $title = $variant?->title;

        return $title !== null && $title !== '' && ! str_contains($name, (string) $title) ? "{$name} / {$title}" : $name;
    }

    /**
     * The weight of one unit in ounces: the variant's weight, else a
     * weight in the product's metadata (weight + weight_unit), else unknown.
     */
    private function unitOunces(?ProductVariant $variant, ?Product $product): ?float
    {
        if ($variant !== null && is_numeric($variant->weight) && (float) $variant->weight > 0) {
            return (float) Normalizer::ounces($variant->weight, $this->unit((string) ($variant->weight_unit ?? 'kg')));
        }

        $metadata = is_array($product?->metadata) ? $product->metadata : [];

        if (is_numeric($metadata['weight'] ?? null) && (float) $metadata['weight'] > 0) {
            return (float) Normalizer::ounces($metadata['weight'], $this->unit((string) ($metadata['weight_unit'] ?? 'kg')));
        }

        return null;
    }

    private function unit(string $unit): string
    {
        return match (strtolower($unit)) {
            'kg', 'kilograms' => 'kilograms',
            'g', 'grams' => 'grams',
            'lb', 'lbs', 'pounds' => 'pounds',
            default => 'ounces',
        };
    }
}
