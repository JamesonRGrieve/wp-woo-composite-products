<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * For Psalm alone, over php-stubs/woocommerce-stubs: WooCommerce documents these with one type, but returns what is
 * stored or what a filter answers, which other plugins give as text or as a number.
 */

class WC_Product extends WC_Abstract_Legacy_Product
{
    /**
     * @param string $context
     *
     * @return string|int|float
     */
    public function get_price($context = 'view') {}
}
