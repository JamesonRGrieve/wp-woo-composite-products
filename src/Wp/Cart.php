<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts\Wp;

use WC_Cart;
use WC_Product;
use WeakMap;
use WooCompositeProducts\Choice;
use WooCompositeProducts\Composite;
use WooCompositeProducts\MetaKeys;

/**
 * A composite in the cart is its own line plus one line per chosen component. The composite line carries the
 * price its choices make; component lines cost nothing, can't be changed or removed on their own, follow the
 * composite's quantity, and go with it. Because they are real lines of real products, WooCommerce takes their
 * stock at checkout.
 */
final class Cart
{
    private const DOMAIN = 'wp-woo-composite-products';

    /** @var WeakMap<WC_Product, true>|null composite lines this class priced */
    private static ?WeakMap $priced = null;

    public static function register(): void
    {
        add_filter('woocommerce_add_cart_item_data', self::itemData(...), 10, 2);
        add_action('woocommerce_add_to_cart', self::addComponents(...), 10, 6);
        add_action('woocommerce_before_calculate_totals', self::prices(...), 20);
        add_action('woocommerce_after_cart_item_quantity_update', self::syncQuantity(...), 10, 2);
        add_action('woocommerce_remove_cart_item', self::removeComponents(...), 10, 2);
        add_action('woocommerce_cart_item_restored', self::restoreComponents(...), 10, 2);
        add_action('woocommerce_cart_loaded_from_session', self::dropOrphans(...));
        add_filter('woocommerce_cart_item_quantity', self::fixedQuantity(...), 10, 3);
        add_filter('woocommerce_cart_item_remove_link', self::noRemoveLink(...), 10, 2);
        add_filter('woocommerce_get_item_data', self::describe(...), 10, 2);
    }

    /** Whether this product object is a composite line priced here (so its catalog price filter leaves it). */
    public static function owns(WC_Product $product): bool
    {
        return self::$priced !== null && isset(self::$priced[$product]);
    }

    /**
     * A composite's cart item remembers its choices (so two different builds are two lines).
     *
     * @return array<array-key, mixed>|mixed
     */
    public static function itemData(mixed $data, mixed $productId): mixed
    {
        $product = is_int($productId) || is_string($productId) ? wc_get_product((int) $productId) : null;
        $composite = $product instanceof WC_Product ? Composites::get($product) : null;
        if (!is_array($data) || $composite === null || isset($data[MetaKeys::CART_PARENT])) {
            return $data;
        }
        $data[MetaKeys::CART_SELECTION] ??= Composite::selectionToArray(self::valid($composite, Storefront::posted($composite)));

        return $data;
    }

    /** After a composite line is added, add (or top up) a line for each chosen component. */
    public static function addComponents(mixed $key, mixed $productId, mixed $quantity, mixed $variationId, mixed $variation, mixed $data): void
    {
        $cart = self::cart();
        if (!is_string($key) || !is_array($data) || isset($data[MetaKeys::CART_PARENT]) || $cart === null) {
            return;
        }
        $line = $cart->get_cart_item($key);
        $product = $line['data'] ?? null;
        $composite = $product instanceof WC_Product ? Composites::get($product) : null;
        if ($composite === null) {
            return;
        }
        $sets = self::int($line['quantity'] ?? 1);
        $children = self::children($line);
        if ($children !== []) {
            self::syncQuantity($key, $sets);

            return;
        }
        foreach ($composite->chosen(self::selection($line)) as [$component, $choice]) {
            $child = $cart->add_to_cart($choice->productId, $choice->quantity * $sets, 0, [], [MetaKeys::CART_PARENT => $key, MetaKeys::CART_SLOT => $component->key]);
            if (is_string($child)) {
                $children[] = $child;
            }
        }
        $contents = $cart->get_cart_contents();
        if (is_array($contents[$key] ?? null)) {
            $contents[$key][MetaKeys::CART_CHILDREN] = $children;
            $cart->set_cart_contents($contents);
        }
    }

    /** Component lines cost nothing; a composite line costs what its choices make it. */
    public static function prices(mixed $cart): void
    {
        if (!$cart instanceof WC_Cart) {
            return;
        }
        self::$priced ??= new WeakMap();
        foreach ($cart->get_cart() as $line) {
            $product = is_array($line) ? ($line['data'] ?? null) : null;
            if (!is_array($line) || !$product instanceof WC_Product) {
                continue;
            }
            if (isset($line[MetaKeys::CART_PARENT])) {
                $product->set_price('0');
                continue;
            }
            $composite = Composites::get($product);
            $price = $composite === null ? null : Storefront::total($composite, $product, self::selection($line));
            if ($price !== null) {
                self::$priced[$product] = true;
                $product->set_price((string) $price);
            }
        }
    }

    /** A composite line's quantity carries to its components. */
    public static function syncQuantity(mixed $key, mixed $quantity): void
    {
        $cart = self::cart();
        if (!is_string($key) || !is_numeric($quantity) || $cart === null) {
            return;
        }
        $line = $cart->get_cart_item($key);
        $selection = self::selection($line);
        foreach (self::children($line) as $childKey) {
            $child = $cart->get_cart_item($childKey);
            $slot = $child[MetaKeys::CART_SLOT] ?? null;
            if (is_string($slot) && isset($selection[$slot])) {
                $cart->set_quantity($childKey, $selection[$slot]->quantity * (int) $quantity, false);
            }
        }
    }

    public static function removeComponents(mixed $key, mixed $cart): void
    {
        if (!is_string($key) || !$cart instanceof WC_Cart) {
            return;
        }
        foreach (self::children($cart->get_cart_item($key)) as $childKey) {
            if (isset($cart->cart_contents[$childKey])) {
                $cart->remove_cart_item($childKey);
            }
        }
    }

    public static function restoreComponents(mixed $key, mixed $cart): void
    {
        if (!is_string($key) || !$cart instanceof WC_Cart) {
            return;
        }
        foreach (self::children($cart->get_cart_item($key)) as $childKey) {
            if (isset($cart->removed_cart_contents[$childKey])) {
                $cart->restore_cart_item($childKey);
            }
        }
    }

    /** A component line whose composite line is gone (an old session) is dropped. */
    public static function dropOrphans(mixed $cart): void
    {
        if (!$cart instanceof WC_Cart) {
            return;
        }
        foreach ($cart->cart_contents as $key => $line) {
            $parent = is_array($line) ? ($line[MetaKeys::CART_PARENT] ?? null) : null;
            if (is_string($parent) && !isset($cart->cart_contents[$parent])) {
                unset($cart->cart_contents[$key]);
            }
        }
    }

    public static function fixedQuantity(mixed $html, mixed $key, mixed $line): mixed
    {
        return is_array($line) && isset($line[MetaKeys::CART_PARENT]) && is_numeric($line['quantity'] ?? null)
            ? (string) (int) $line['quantity']
            : $html;
    }

    public static function noRemoveLink(mixed $link, mixed $key): mixed
    {
        $cart = self::cart();

        return is_string($key) && $cart !== null && isset($cart->get_cart_item($key)[MetaKeys::CART_PARENT]) ? '' : $link;
    }

    /**
     * Under a component line: the composite and slot it fills.
     *
     * @return array<array-key, mixed>|mixed
     */
    public static function describe(mixed $data, mixed $line): mixed
    {
        $cart = self::cart();
        $parent = is_array($line) ? ($line[MetaKeys::CART_PARENT] ?? null) : null;
        $slot = is_array($line) ? ($line[MetaKeys::CART_SLOT] ?? null) : null;
        if (!is_array($data) || !is_string($parent) || $cart === null) {
            return $data;
        }
        $product = $cart->get_cart_item($parent)['data'] ?? null;
        $composite = $product instanceof WC_Product ? Composites::get($product) : null;
        if ($product instanceof WC_Product && $composite !== null) {
            foreach ($composite->components as $component) {
                if ($component->key === $slot) {
                    $data[] = ['key' => __('Part of', self::DOMAIN), 'value' => $product->get_name() . ' — ' . $component->title];
                }
            }
        }

        return $data;
    }

    public static function cart(): ?WC_Cart
    {
        /** @var WC_Cart|null $cart */
        $cart = WC()->cart;

        return $cart;
    }

    /**
     * @param array<array-key, mixed> $line
     * @return array<string, Choice>
     */
    public static function selection(array $line): array
    {
        return Composite::selectionFromArray($line[MetaKeys::CART_SELECTION] ?? []);
    }

    /**
     * @param array<array-key, mixed> $line
     * @return list<string>
     */
    public static function children(array $line): array
    {
        $children = $line[MetaKeys::CART_CHILDREN] ?? [];

        return is_array($children) ? array_values(array_filter($children, is_string(...))) : [];
    }

    /**
     * @param array<string, Choice> $selection
     * @return array<string, Choice>
     */
    private static function valid(Composite $composite, array $selection): array
    {
        $valid = [];
        foreach ($composite->chosen($selection) as [$component, $choice]) {
            $valid[$component->key] = $choice;
        }

        return $valid;
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
