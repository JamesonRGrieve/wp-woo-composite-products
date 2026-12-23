<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts\Wp;

use InvalidArgumentException;
use WC_Admin_Meta_Boxes;
use WC_Product;
use WooCompositeProducts\ComponentLines;
use WooCompositeProducts\Composite;
use WooCompositeProducts\Pricing;

/**
 * The composite's slots in the product editor, on the General tab (one per line, see ComponentLines), and its
 * pricing. Clearing the slots makes it an ordinary product again. WooCommerce checks the editor's nonce and the
 * user's capability before the save hook runs. An entry that can't be saved is refused with a notice and the
 * old slots are kept.
 */
final class AdminFields
{
    private const DOMAIN = 'wp-woo-composite-products';
    private const SLOTS = '_wcc_slots_text';
    private const PRICING = '_wcc_pricing';

    public static function register(): void
    {
        add_action('woocommerce_product_options_general_product_data', self::fields(...));
        add_action('woocommerce_admin_process_product_object', self::save(...));
    }

    public static function fields(): void
    {
        global $product_object;
        if (!$product_object instanceof WC_Product || $product_object->get_type() !== 'simple') {
            return;
        }
        $composite = Composites::get($product_object);
        // WooCommerce prints a field's help beside a half-width textarea, where a long one runs into the box edge:
        // put it on its own line under the field.
        echo '<style>.wcc-settings .form-field .description{display:block;clear:both;padding:.4em 0 0;margin:0}</style>';
        echo '<div class="options_group wcc-settings">';
        woocommerce_wp_textarea_input([
            'id' => self::SLOTS,
            'label' => __('Composite slots', self::DOMAIN),
            'description' => __('One slot per line: key | Title | product IDs | settings. Settings: "optional", "qty=2" or "qty=1-3", "default=<product ID>", "discount=<percent>". For example: "frame | Frame | 41, 42 | default=41". Leave empty for an ordinary product. A composite takes its stock from the chosen products; it can\'t contain another composite.', self::DOMAIN),
            'desc_tip' => false,
            'rows' => 5,
            'value' => $composite === null ? '' : ComponentLines::format($composite->components),
        ]);
        woocommerce_wp_select([
            'id' => self::PRICING,
            'label' => __('Composite price', self::DOMAIN),
            'options' => [
                Pricing::PerItem->value => __('This product\'s price plus the chosen products', self::DOMAIN),
                Pricing::Fixed->value => __('This product\'s price', self::DOMAIN),
            ],
            'value' => ($composite === null ? Pricing::PerItem : $composite->pricing)->value,
        ]);
        echo '</div>';
    }

    public static function save(mixed $product): void
    {
        if (!$product instanceof WC_Product || $product->get_type() !== 'simple') {
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the editor's nonce.
        $text = is_string($_POST[self::SLOTS] ?? null) ? sanitize_textarea_field(wp_unslash($_POST[self::SLOTS])) : '';
        $pricing = Pricing::tryFrom(is_string($_POST[self::PRICING] ?? null) ? sanitize_key($_POST[self::PRICING]) : '') ?? Pricing::PerItem;
        // phpcs:enable
        try {
            $components = ComponentLines::parse($text);
            Composites::apply($product, $components === [] ? null : new Composite($components, $pricing));
        } catch (InvalidArgumentException $e) {
            WC_Admin_Meta_Boxes::add_error(sprintf(
                /* translators: %s: what is wrong with the slots */
                __('The composite wasn\'t saved: %s', self::DOMAIN),
                $e->getMessage(),
            ));
        }
    }
}
