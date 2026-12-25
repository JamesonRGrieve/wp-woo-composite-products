<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts\Tests\Unit\Wp;

use WooCompositeProducts\Component;
use WooCompositeProducts\Composite;
use WooCompositeProducts\Pricing;
use WooCompositeProducts\Wp\Composites;

final class CartTest extends ShopTestCase
{
    private int $steel = 0;
    private int $wheel = 0;
    private int $bike = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->steel = self::product('Steel frame', '100', 20);
        $this->wheel = self::product('Wheel', '20', 20);
        $this->bike = self::product('Bike', '50');
        Composites::set($this->bike, new Composite([
            new Component('frame', 'Frame', [$this->steel]),
            new Component('wheels', 'Wheels', [$this->wheel], min: 2, max: 3),
        ], Pricing::PerItem));
    }

    private function build(int $quantity): bool
    {
        return self::add($this->bike, $quantity, ['wcc' => ['frame' => (string) $this->steel, 'wheels' => (string) $this->wheel]]);
    }

    public function testABuildCostsTheSameHoweverOftenItIsCounted(): void
    {
        self::assertTrue($this->build(2));
        $built = [['Bike', 2, 380.0], ['Steel frame', 2, 0.0], ['Wheel', 4, 0.0]];
        self::assertSame($built, self::lines());
        self::assertSame($built, self::lines(), 'counted again');
        self::assertSame(380.0, (float) self::placed()->get_total());
    }

    public function testAComponentIsNotFree(): void
    {
        $this->build(2);
        $keys = array_map(strval(...), array_keys(self::cart()->get_cart()));
        self::cart()->set_quantity($keys[2], 9);
        self::assertSame(['Wheel', 4, 0.0], self::lines()[2]);
        self::cart()->set_quantity($keys[0], 1);
        self::assertSame(['Wheel', 2, 0.0], self::lines()[2]);
        self::cart()->remove_cart_item($keys[2]);
        self::assertSame([], self::lines(), 'without its wheels there is no bike');
    }

    public function testWhatCannotBeBuilt(): void
    {
        self::assertFalse(self::add($this->bike, 1, ['wcc' => ['frame' => (string) $this->steel]]));
        self::assertStringContainsString('Choose a Wheels', self::said());
        self::assertFalse($this->build(11));
        self::assertStringContainsString('enough Wheel for Wheels', self::said());
    }

    public function testAnOrderPlacedAgain(): void
    {
        $this->build(1);
        $order = self::placed();
        $order->set_status('completed');
        $order->save();
        self::cart()->empty_cart();
        $item = current($order->get_items());
        self::assertInstanceOf(\WC_Order_Item_Product::class, $item);

        $data = apply_filters('woocommerce_order_again_cart_item_data', [], $item, $order);
        self::assertTrue(apply_filters('woocommerce_add_to_cart_validation', true, $this->bike, 1, 0, [], $data), self::said());
        self::assertIsArray($data);
        $cart = ['bike' => $data + ['key' => 'bike', 'product_id' => $this->bike, 'variation_id' => 0, 'variation' => [], 'quantity' => 1, 'data' => self::read($this->bike)]];
        do_action_ref_array('woocommerce_ordered_again', [$order->get_id(), $order->get_items(), &$cart]);
        self::assertCount(3, $cart, 'its frame and wheels came along');
    }
}
