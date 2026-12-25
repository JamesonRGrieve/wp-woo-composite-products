<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts\Wp;

use WC_Product;
use WooCompositeProducts\Composite;
use WooCompositeProducts\MetaKeys;

/**
 * The plugin's PHP API: read and write a composite product's slots. A product with a Composite is a composite;
 * it stays a simple product in every other way. Writes are idempotent: applying the composite a product already
 * has changes nothing and saves nothing.
 *
 * ```php
 * use WooCompositeProducts\Component;
 * use WooCompositeProducts\Composite;
 * use WooCompositeProducts\Pricing;
 * use WooCompositeProducts\Wp\Composites;
 *
 * Composites::set($productId, new Composite([
 *     new Component('frame', 'Frame', [41, 42], default: 41),
 *     new Component('wheels', 'Wheels', [50, 51], min: 2),
 *     new Component('bell', 'Bell', [60], optional: true, discount: 10.0),
 * ], Pricing::PerItem));
 * Composites::set($productId, null); // no longer a composite
 * ```
 */
final class Composites
{
    public static function get(WC_Product $product): ?Composite
    {
        return Composite::fromJson($product->get_meta(MetaKeys::COMPOSITE, true, 'edit'));
    }

    /** Sets (or with null, removes) the composite on the product object without saving it; returns whether anything changed. */
    public static function apply(WC_Product $product, ?Composite $composite): bool
    {
        $current = self::get($product);
        if ($composite === null ? $current === null : $current !== null && $current->equals($composite)) {
            return false;
        }
        if ($composite === null) {
            $product->delete_meta_data(MetaKeys::COMPOSITE);
        } else {
            $product->update_meta_data(MetaKeys::COMPOSITE, $composite->toJson());
        }

        return true;
    }

    /**
     * Sets (or with null, removes) the composite on a product and saves it when it changed; returns whether it saved.
     *
     * @api
     */
    public static function set(int $productId, ?Composite $composite): bool
    {
        $product = wc_get_product($productId);
        if (!$product instanceof WC_Product || !self::apply($product, $composite)) {
            return false;
        }
        $product->save();

        return true;
    }

    /**
     * Every product the composite offers, by ID. Missing and trashed products, and composites (a composite can't
     * contain another), are left out.
     *
     * @return array<int, WC_Product>
     */
    public static function products(Composite $composite): array
    {
        $products = [];
        foreach ($composite->components as $component) {
            foreach ($component->options as $id) {
                $product = $products[$id] ?? wc_get_product($id);
                if ($product instanceof WC_Product && $product->get_status() !== 'trash' && self::get($product) === null) {
                    $products[$id] = $product;
                }
            }
        }

        return $products;
    }

    /**
     * Unit prices by product ID (null for one without a price, or that can't be bought).
     *
     * @param array<int, WC_Product> $products
     * @return array<int, float|null>
     */
    public static function unitPrices(array $products): array
    {
        return array_map(static function (WC_Product $product): ?float {
            $price = $product->get_price();

            return is_numeric($price) && $product->is_purchasable() ? (float) $price : null;
        }, $products);
    }

    /**
     * Units on hand by product ID: null when unlimited (not managing stock, or backorders allowed), 0 when out.
     *
     * @param array<int, WC_Product> $products
     * @return array<int, int|null>
     */
    public static function stock(array $products): array
    {
        return array_map(static function (WC_Product $product): ?int {
            if (!$product->is_in_stock() || !$product->is_purchasable()) {
                return 0;
            }

            return !$product->managing_stock() || $product->backorders_allowed() ? null : (int) $product->get_stock_quantity();
        }, $products);
    }

    /** The composite's own price (Fixed: its price; PerItem: a base added to the components), unfiltered. */
    public static function own(WC_Product $product): float
    {
        $price = $product->get_price('edit');

        return is_numeric($price) ? (float) $price : 0.0;
    }
}
