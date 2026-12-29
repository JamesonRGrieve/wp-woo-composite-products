<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts\Wp;

use WC_Cart;
use WC_Order_Item_Product;
use WC_Product;
use WC_Product_Variation;
use WeakMap;
use WooCompositeProducts\Choice;
use WooCompositeProducts\Composite;
use WooCompositeProducts\MetaKeys;
use WooCompositeProducts\Read;

/**
 * A composite in the cart is its own line plus one line per chosen component. The composite line carries the
 * price its choices make; component lines cost nothing, can't be changed or removed on their own, follow the
 * composite's quantity, and go with it. Because they are real lines of real products, WooCommerce takes their
 * stock at checkout.
 */
final class Cart
{
    private const DOMAIN = 'wp-woo-composite-products';
    /** The composite of a component line from an order that is placed again, until rebuild() makes the line anew. */
    private const PAST = 'past-order';

    /** Whether a composite is being removed, and its components with it. */
    private static bool $removing = false;

    /** @var WeakMap<WC_Product, string>|null composite lines this class priced, with the composite's own price */
    private static ?WeakMap $priced = null;

    public static function register(): void
    {
        add_filter('woocommerce_add_cart_item_data', self::itemData(...), 10, 2);
        add_action('woocommerce_add_to_cart', self::addComponents(...), 10, 6);
        add_action('woocommerce_before_calculate_totals', self::prices(...), 20);
        add_action('woocommerce_after_cart_item_quantity_update', self::syncQuantity(...), 10, 2);
        add_action('woocommerce_remove_cart_item', self::removeComponents(...), 10, 2);
        add_action('woocommerce_cart_item_removed', self::removeComposite(...), 10, 2);
        add_action('woocommerce_check_cart_items', self::check(...), 10, 0);
        add_filter('woocommerce_order_again_cart_item_data', self::again(...), 10, 2);
        add_action('woocommerce_ordered_again', self::rebuild(...), 10, 3);
        add_action('woocommerce_cart_item_restored', self::restoreComponents(...), 10, 2);
        add_action('woocommerce_cart_loaded_from_session', self::dropOrphans(...));
        add_filter('woocommerce_cart_item_quantity', self::fixedQuantity(...), 10, 3);
        add_filter('woocommerce_store_api_product_quantity_editable', self::editable(...), 10, 3);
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
        if (!isset($data[MetaKeys::CART_SELECTION])) {
            $data[MetaKeys::CART_SELECTION] = Composite::selectionToArray(self::valid($composite, Storefront::posted($composite)));
        }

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
        $product = self::product($line);
        $composite = $product === null ? null : Composites::get($product);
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
        $added = Read::array($contents[$key] ?? null);
        if ($added !== []) {
            $added[MetaKeys::CART_CHILDREN] = $children;
            $contents[$key] = $added;
            $cart->set_cart_contents($contents);
        }
    }

    /** Component lines cost nothing; a composite line costs what its choices make it. */
    public static function prices(mixed $cart): void
    {
        if (!$cart instanceof WC_Cart) {
            return;
        }
        self::settle($cart);
        $priced = self::$priced ?? self::none();
        self::$priced = $priced;
        foreach ($cart->get_cart() as $line) {
            $product = self::product($line);
            if (!is_array($line) || $product === null) {
                continue;
            }
            if (isset($line[MetaKeys::CART_PARENT])) {
                $product->set_price('0');
                continue;
            }
            $composite = Composites::get($product);
            if ($composite === null) {
                continue;
            }
            // WooCommerce counts a cart several times: each time from the composite's own price, not from the last result.
            $known = $priced[$product] ?? null;
            $own = $known === null ? (string) $product->get_price('edit') : $known;
            $product->set_price($own);
            $price = Storefront::total($composite, $product, self::selection($line));
            if ($price !== null) {
                $priced[$product] = $own;
                $product->set_price((string) $price);
            }
        }
    }

    /**
     * Before every total: a component line, which costs nothing, holds exactly what its composite's choices say. A line that is
     * no part of its composite goes. The block cart and the Store API can set any quantity on any line.
     */
    private static function settle(WC_Cart $cart): void
    {
        $lines = $cart->cart_contents;
        $seen = [];
        foreach ($lines as $key => $line) {
            if (!is_array($line) || !isset($line[MetaKeys::CART_PARENT])) {
                continue;
            }
            $parent = self::text($line, MetaKeys::CART_PARENT);
            $slot = self::text($line, MetaKeys::CART_SLOT);
            $composite = $parent === null ? [] : $cart->get_cart_item($parent);
            $choice = $slot === null ? null : (self::choices($composite)[$slot] ?? null);
            $sets = self::int($composite['quantity'] ?? 0);
            if ($parent === null || $slot === null || $choice === null || $choice->productId !== self::productId($line) || $sets === 0 || isset($seen[$parent][$slot])) {
                unset($cart->cart_contents[$key]);
                continue;
            }
            $seen[$parent][$slot] = true;
            $line['quantity'] = $choice->quantity * $sets;
            $cart->cart_contents[$key] = $line;
        }
    }

    /**
     * In the cart and at both checkouts: a composite that lacks a component, or whose choices the shop no longer offers,
     * can't be ordered.
     */
    public static function check(): void
    {
        $lines = Read::rows(self::cart()?->get_cart());
        $parts = [];
        foreach ($lines as $line) {
            $parent = self::text($line, MetaKeys::CART_PARENT);
            $slot = self::text($line, MetaKeys::CART_SLOT);
            if ($parent !== null && $slot !== null) {
                $parts[$parent][$slot] = true;
            }
        }
        foreach ($lines as $key => $line) {
            $product = self::product($line);
            $composite = $product === null ? null : Composites::get($product);
            if ($product === null || $composite === null || isset($line[MetaKeys::CART_PARENT])) {
                continue;
            }
            if ($composite->problems(self::selection($line)) !== [] || array_diff_key(self::choices($line), $parts[(string) $key] ?? []) !== []) {
                wc_add_notice(esc_html(sprintf(
                    /* translators: %s: composite product name */
                    __('%s can\'t be ordered as it was put together. Please remove it and choose again.', self::DOMAIN),
                    $product->get_name(),
                )), 'error');
            }
        }
    }

    /**
     * An order placed again: its composite lines remember their choices, and its component lines are made anew from them.
     *
     * @return array<array-key, mixed>|mixed
     */
    public static function again(mixed $data, mixed $item): mixed
    {
        if (!is_array($data) || !$item instanceof WC_Order_Item_Product || $item->get_meta(MetaKeys::ORDER_GROUP) === '') {
            return $data;
        }
        $stored = $item->get_meta(MetaKeys::ORDER_SELECTION);
        if (!is_string($stored) || $stored === '') {
            $data[MetaKeys::CART_PARENT] = self::PAST;

            return $data;
        }
        $product = $item->get_product();
        $composite = $product instanceof WC_Product ? Composites::get($product) : null;
        if ($composite !== null) {
            $data[MetaKeys::CART_SELECTION] = Composite::selectionToArray(self::valid($composite, Composite::selectionFromArray(json_decode($stored, true))));
        }

        return $data;
    }

    /** @param mixed $cart the new cart's lines, which WooCommerce hands over to be changed */
    public static function rebuild(mixed $orderId, mixed $items, mixed &$cart): void
    {
        $session = self::cart();
        if (!is_array($cart) || $session === null) {
            return;
        }
        $lines = array_filter($cart, static fn(mixed $line): bool => !is_array($line) || ($line[MetaKeys::CART_PARENT] ?? null) !== self::PAST);
        foreach ($lines as $key => $line) {
            if (!is_array($line) || isset($line[MetaKeys::CART_PARENT]) || self::children($line) !== []) {
                continue;
            }
            $children = [];
            foreach (self::choices($line) as $slot => $choice) {
                $product = wc_get_product($choice->productId);
                if (!$product instanceof WC_Product || !$product->is_purchasable()) {
                    continue;
                }
                $variation = $product instanceof WC_Product_Variation ? $product->get_variation_attributes() : [];
                [$productId, $variationId] = $product instanceof WC_Product_Variation ? [$product->get_parent_id(), $choice->productId] : [$choice->productId, 0];
                $data = [MetaKeys::CART_PARENT => (string) $key, MetaKeys::CART_SLOT => $slot];
                $child = $session->generate_cart_id($productId, $variationId, $variation, $data);
                $lines[$child] = [
                    ...$data,
                    'key' => $child,
                    'product_id' => $productId,
                    'variation_id' => $variationId,
                    'variation' => $variation,
                    'quantity' => $choice->quantity * self::int($line['quantity'] ?? 1),
                    'data' => $product,
                    'data_hash' => wc_get_cart_item_data_hash($product),
                ];
                $children[] = $child;
            }
            if ($children !== []) {
                $lines[$key] = [...$line, MetaKeys::CART_CHILDREN => $children];
            }
        }
        $cart = $lines;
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
            $slot = self::text($child, MetaKeys::CART_SLOT);
            if ($slot !== null && isset($selection[$slot])) {
                $cart->set_quantity($childKey, $selection[$slot]->quantity * (int) $quantity, false);
            }
        }
    }

    public static function removeComponents(mixed $key, mixed $cart): void
    {
        if (!is_string($key) || !$cart instanceof WC_Cart) {
            return;
        }
        $removing = self::$removing;
        self::$removing = true;
        foreach (self::children($cart->get_cart_item($key)) as $childKey) {
            if (isset($cart->cart_contents[$childKey])) {
                $cart->remove_cart_item($childKey);
            }
        }
        self::$removing = $removing;
    }

    /** Removing a component on its own, which the block cart offers, removes its whole composite. */
    public static function removeComposite(mixed $key, mixed $cart): void
    {
        if (self::$removing || !is_string($key) || !$cart instanceof WC_Cart) {
            return;
        }
        $parent = self::text($cart->removed_cart_contents[$key] ?? null, MetaKeys::CART_PARENT);
        if ($parent !== null && isset($cart->cart_contents[$parent])) {
            $cart->remove_cart_item($parent);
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
        foreach (Read::rows($cart->cart_contents) as $key => $line) {
            $parent = self::text($line, MetaKeys::CART_PARENT);
            if ($parent !== null && !isset($cart->cart_contents[$parent])) {
                unset($cart->cart_contents[$key]);
            }
        }
    }

    public static function fixedQuantity(mixed $html, mixed $key, mixed $line): mixed
    {
        $units = is_array($line) && isset($line[MetaKeys::CART_PARENT]) ? Read::scalar($line['quantity'] ?? null) : null;

        return is_numeric($units) ? (string) (int) $units : $html;
    }

    /** The same in the block cart. */
    public static function editable(mixed $editable, mixed $product, mixed $line = null): mixed
    {
        return is_array($line) && isset($line[MetaKeys::CART_PARENT]) ? false : $editable;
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
        $parent = self::text($line, MetaKeys::CART_PARENT);
        $slot = self::text($line, MetaKeys::CART_SLOT);
        if (!is_array($data) || $parent === null || $cart === null) {
            return $data;
        }
        $product = self::product($cart->get_cart_item($parent));
        $composite = $product === null ? null : Composites::get($product);
        if ($product !== null && $composite !== null) {
            foreach ($composite->components as $component) {
                if ($component->key === $slot) {
                    $data[] = ['key' => __('Part of', self::DOMAIN), 'value' => $product->get_name() . ' — ' . $component->title];
                }
            }
        }

        return $data;
    }

    /** @return WeakMap<WC_Product, string> */
    private static function none(): WeakMap
    {
        /** @var WeakMap<WC_Product, string> $none */
        $none = new WeakMap();

        return $none;
    }

    /** A cart line's product. */
    public static function product(mixed $line): ?WC_Product
    {
        $product = static fn(mixed $value): ?WC_Product => $value instanceof WC_Product ? $value : null;

        return $product(Read::array($line)['data'] ?? null);
    }

    /** What a cart line says under a key, when that is text. */
    private static function text(mixed $line, string $key): ?string
    {
        return Read::string(Read::array($line)[$key] ?? null);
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
        return array_values(Read::strings($line[MetaKeys::CART_CHILDREN] ?? null));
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

    /**
     * What a cart line's composite holds with its choices, as the shop offers it now; nothing when it isn't a composite.
     *
     * @param array<array-key, mixed> $line
     * @return array<string, Choice> by slot
     */
    private static function choices(array $line): array
    {
        $product = self::product($line);
        $composite = $product === null ? null : Composites::get($product);

        return $composite === null ? [] : self::valid($composite, self::selection($line));
    }

    /** @param array<array-key, mixed> $line */
    private static function productId(array $line): int
    {
        return self::int($line['variation_id'] ?? 0) ?: self::int($line['product_id'] ?? 0);
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
