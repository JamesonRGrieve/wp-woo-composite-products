<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts\Wp;

use WC_Product;
use WooCompositeProducts\Choice;
use WooCompositeProducts\Component;
use WooCompositeProducts\Composite;
use WooCompositeProducts\MetaKeys;
use WooCompositeProducts\Pricing;

/**
 * A composite on the shop: a "From" price (the cheapest build), purchasable and in stock while every required
 * slot has something to offer, and on its page a choice per slot (with a quantity where the slot allows a
 * range). The add to cart is refused, with a notice per slot, when the choices can't be bought.
 */
final class Storefront
{
    private const DOMAIN = 'wp-woo-composite-products';

    /** Guards the price filter while it reads component prices. */
    private static bool $pricing = false;

    public static function register(): void
    {
        add_filter('woocommerce_product_get_price', self::price(...), 20, 2);
        add_filter('woocommerce_is_purchasable', self::purchasable(...), 20, 2);
        add_filter('woocommerce_product_is_in_stock', self::inStock(...), 20, 2);
        add_filter('woocommerce_get_price_html', self::priceHtml(...), 20, 2);
        add_action('woocommerce_before_add_to_cart_button', self::form(...));
        add_filter('woocommerce_add_to_cart_validation', self::validate(...), 20, 6);
    }

    /** A per-item composite shows its lowest price; one in the cart keeps the price its choices set. */
    public static function price(mixed $price, mixed $product): mixed
    {
        if (!$product instanceof WC_Product) {
            return $price;
        }
        $composite = Cart::owns($product) ? null : Composites::get($product);
        if ($composite === null || $composite->pricing !== Pricing::PerItem || self::$pricing) {
            return $price;
        }
        $lowest = self::lowest($composite, $product);

        return $lowest === null ? $price : (string) $lowest;
    }

    public static function lowest(Composite $composite, WC_Product $product): ?float
    {
        return self::priced(static fn(): ?float => $composite->lowestPrice(Composites::unitPrices(Composites::products($composite)), Composites::own($product)));
    }

    /**
     * One composite's price with these choices; null when a chosen product has no price.
     *
     * @param array<string, Choice> $selection
     */
    public static function total(Composite $composite, WC_Product $product, array $selection): ?float
    {
        return self::priced(static fn(): ?float => $composite->price($selection, Composites::unitPrices(Composites::products($composite)), Composites::own($product)));
    }

    public static function purchasable(mixed $purchasable, mixed $product): mixed
    {
        if (!$product instanceof WC_Product) {
            return $purchasable;
        }
        $composite = Composites::get($product);
        if ($composite === null || $composite->pricing !== Pricing::PerItem) {
            return $purchasable;
        }

        return $product->exists() && $product->get_status() === 'publish' && self::lowest($composite, $product) !== null;
    }

    public static function inStock(mixed $inStock, mixed $product): mixed
    {
        $composite = $product instanceof WC_Product ? Composites::get($product) : null;
        if ($composite === null || $inStock !== true) {
            return $inStock;
        }

        return $composite->buildable(Composites::stock(Composites::products($composite)));
    }

    /** "From" before a per-item composite's price: what the buyer pays depends on the choices. */
    public static function priceHtml(mixed $html, mixed $product): mixed
    {
        $composite = $product instanceof WC_Product ? Composites::get($product) : null;
        if (!is_string($html) || $html === '' || $composite === null || $composite->pricing !== Pricing::PerItem) {
            return $html;
        }

        return sprintf(
            /* translators: %s: the composite's lowest price */
            esc_html__('From %s', self::DOMAIN),
            $html,
        );
    }

    /** On a composite's page, before its add-to-cart button: a choice per slot. */
    public static function form(): void
    {
        global $product;
        $composite = $product instanceof WC_Product ? Composites::get($product) : null;
        if ($composite === null) {
            return;
        }
        $products = Composites::products($composite);
        $prices = self::priced(static fn(): array => Composites::unitPrices($products));
        $stock = Composites::stock($products);
        $selection = $composite->defaults();
        echo '<div class="wcc-slots">';
        foreach ($composite->components as $component) {
            $id = 'wcc-' . $component->key;
            echo '<p class="form-row form-row-wide wcc-slot"><label for="' . esc_attr($id) . '">' . esc_html($component->title)
                . ($component->optional ? '' : ' <abbr class="required" title="' . esc_attr__('required', self::DOMAIN) . '">*</abbr>') . '</label>';
            echo '<select id="' . esc_attr($id) . '" name="' . esc_attr(MetaKeys::FIELD . '[' . $component->key . ']') . '"' . ($component->optional ? '' : ' required') . '>';
            echo '<option value="">' . esc_html($component->optional ? __('None', self::DOMAIN) : __('Choose…', self::DOMAIN)) . '</option>';
            foreach ($component->options as $option) {
                $choice = $products[$option] ?? null;
                if ($choice === null) {
                    continue;
                }
                $units = array_key_exists($option, $stock) ? $stock[$option] : 0;
                $out = $units !== null && $units < $component->min;
                printf(
                    '<option value="%d"%s%s>%s</option>',
                    $option,
                    selected(($selection[$component->key] ?? null)?->productId, $option, false),
                    disabled($out, true, false),
                    esc_html(self::optionLabel($composite, $component, $choice, $prices[$option] ?? null, $out)),
                );
            }
            echo '</select>';
            if ($component->max > $component->min) {
                printf(
                    ' <label class="screen-reader-text" for="%1$s-qty">%2$s</label><input type="number" id="%1$s-qty" class="input-text qty" name="%3$s" min="%4$d" max="%5$d" value="%4$d" inputmode="numeric">',
                    esc_attr($id),
                    /* translators: %s: slot title */
                    esc_html(sprintf(__('How many: %s', self::DOMAIN), $component->title)),
                    esc_attr(MetaKeys::FIELD_QTY . '[' . $component->key . ']'),
                    $component->min,
                    $component->max,
                );
            }
            echo '</p>';
        }
        echo '</div>';
    }

    /** The composite goes into the cart only when its choices are complete and in stock for that many. */
    public static function validate(mixed $valid, mixed $productId, mixed $quantity, mixed $variationId = 0, mixed $variation = [], mixed $data = []): mixed
    {
        $product = is_int($productId) || is_string($productId) ? wc_get_product((int) $productId) : null;
        $composite = $product instanceof WC_Product ? Composites::get($product) : null;
        if ($valid !== true || $composite === null) {
            return $valid;
        }
        // An order placed again brings its choices along; nobody sent a form then.
        $selection = is_array($data) && isset($data[MetaKeys::CART_SELECTION]) ? Cart::selection($data) : self::posted($composite);
        foreach ($composite->problems($selection) as [$code, $component]) {
            wc_add_notice(match ($code) {
                /* translators: %s: slot title */
                Composite::MISSING => sprintf(__('Choose a %s.', self::DOMAIN), $component->title),
                /* translators: 1: slot title, 2: lowest quantity, 3: highest quantity */
                Composite::QUANTITY => sprintf(__('Choose %2$d to %3$d of %1$s.', self::DOMAIN), $component->title, $component->min, $component->max),
                /* translators: %s: slot title */
                default => sprintf(__('That %s isn\'t one of the choices.', self::DOMAIN), $component->title),
            }, 'error');
            $valid = false;
        }
        if ($valid !== true) {
            return false;
        }
        $sets = is_numeric($quantity) ? max(1, (int) $quantity) : 1;
        $products = Composites::products($composite);
        foreach ($composite->chosen($selection) as [$component, $choice]) {
            $chosen = $products[$choice->productId] ?? null;
            if ($chosen === null || !$chosen->is_purchasable() || !$chosen->is_in_stock() || !$chosen->has_enough_stock($choice->quantity * $sets)) {
                wc_add_notice(sprintf(
                    /* translators: 1: slot title, 2: product name */
                    __('There isn\'t enough %2$s for %1$s.', self::DOMAIN),
                    $component->title,
                    $chosen === null ? '#' . $choice->productId : $chosen->get_name(),
                ), 'error');

                return false;
            }
        }

        return true;
    }

    /**
     * The choices the add-to-cart form sent (a slot's quantity is its minimum unless the form sent one).
     *
     * @return array<string, Choice>
     */
    public static function posted(Composite $composite): array
    {
        // WooCommerce's add-to-cart handler reads the same request; nonces aren't used on the product form.
        $ids = $_REQUEST[MetaKeys::FIELD] ?? [];
        $quantities = $_REQUEST[MetaKeys::FIELD_QTY] ?? [];
        $ids = is_array($ids) ? $ids : [];
        $quantities = is_array($quantities) ? $quantities : [];
        $selection = [];
        foreach ($composite->components as $component) {
            $id = $ids[$component->key] ?? null;
            if (!is_numeric($id) || (int) $id < 1) {
                continue;
            }
            $quantity = $quantities[$component->key] ?? null;
            $selection[$component->key] = new Choice((int) $id, is_numeric($quantity) ? (int) $quantity : $component->min);
        }

        return $selection;
    }

    private static function optionLabel(Composite $composite, Component $component, WC_Product $product, ?float $price, bool $out): string
    {
        $label = wp_strip_all_tags($product->get_name());
        if ($composite->pricing === Pricing::PerItem && $price !== null) {
            $label .= ' (+' . html_entity_decode(wp_strip_all_tags(wc_price($price * (float) $component->min * (100.0 - $component->discount) / 100.0))) . ')';
        }

        return $out ? $label . ' — ' . __('out of stock', self::DOMAIN) : $label;
    }

    /**
     * @template T
     * @param callable(): T $read
     * @return T
     */
    private static function priced(callable $read): mixed
    {
        self::$pricing = true;
        try {
            return $read();
        } finally {
            self::$pricing = false;
        }
    }
}
