<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts;

/** What the buyer picked for one slot: a product (or variation) and how many per composite. */
final readonly class Choice
{
    public function __construct(
        public int $productId,
        public int $quantity = 1,
    ) {}
}
