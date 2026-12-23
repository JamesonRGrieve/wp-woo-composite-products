<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts\Wp;

use WC_Order_Item_Product;
use WC_Product;
use WooCompositeProducts\Composite;
use WooCompositeProducts\MetaKeys;

/**
 * A composite's order lines: the composite line keeps its choices (as JSON), and each component line keeps its
 * own product, quantity and stock, marked with the composite and slot it filled. Both carry the same group key,
 * so the lines can be put back together.
 */
final class Orders
{
    private const DOMAIN = 'wp-woo-composite-products';

    public static function register(): void
    {
        add_action('woocommerce_checkout_create_order_line_item', self::markLine(...), 10, 3);
        add_filter('woocommerce_order_item_display_meta_key', self::label(...), 10, 2);
    }

    public static function markLine(mixed $item, mixed $key, mixed $line): void
    {
        if (!$item instanceof WC_Order_Item_Product || !is_string($key) || !is_array($line)) {
            return;
        }
        $parent = $line[MetaKeys::CART_PARENT] ?? null;
        if (is_string($parent)) {
            $item->add_meta_data(MetaKeys::ORDER_GROUP, $parent, true);
            $cart = Cart::cart();
            $product = $cart === null ? null : ($cart->get_cart_item($parent)['data'] ?? null);
            $composite = $product instanceof WC_Product ? Composites::get($product) : null;
            if ($product instanceof WC_Product) {
                $item->add_meta_data(MetaKeys::ORDER_PART_OF, $product->get_name(), true);
            }
            foreach ($composite === null ? [] : $composite->components as $component) {
                if ($component->key === ($line[MetaKeys::CART_SLOT] ?? null)) {
                    $item->add_meta_data(MetaKeys::ORDER_SLOT, $component->title, true);
                }
            }

            return;
        }
        $product = $line['data'] ?? null;
        $composite = $product instanceof WC_Product ? Composites::get($product) : null;
        if ($composite === null) {
            return;
        }
        $item->add_meta_data(MetaKeys::ORDER_GROUP, $key, true);
        $item->add_meta_data(MetaKeys::ORDER_SELECTION, (string) wp_json_encode(Composite::selectionToArray(Cart::selection($line))), true);
    }

    public static function label(mixed $key, mixed $meta): mixed
    {
        return match ($key) {
            MetaKeys::ORDER_PART_OF => __('Part of', self::DOMAIN),
            MetaKeys::ORDER_SLOT => __('Choice for', self::DOMAIN),
            default => $key,
        };
    }
}
