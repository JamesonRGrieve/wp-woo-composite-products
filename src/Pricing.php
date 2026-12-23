<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts;

/** How a composite is priced. */
enum Pricing: string
{
    /** The composite product's own price, whatever is chosen. */
    case Fixed = 'fixed';
    /** The composite's own price (a base, often 0) plus each chosen component, less that slot's discount. */
    case PerItem = 'per_item';
}
