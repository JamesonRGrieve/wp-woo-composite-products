<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts;

/** Where the plugin keeps its data: product meta, form fields, cart item data and order item meta. */
final class MetaKeys
{
    /** Product meta: the Composite as JSON. A product with it is a composite. */
    public const COMPOSITE = '_wcc_composite';
    /** Add-to-cart form fields: the product chosen per slot (wcc[key]) and its quantity (wcc_qty[key]). */
    public const FIELD = 'wcc';
    public const FIELD_QTY = 'wcc_qty';
    /** Cart item data of a composite: its selection (slot key → [product ID, quantity]). */
    public const CART_SELECTION = 'wcc_selection';
    /** Cart item data of a composite: its component lines' cart keys. */
    public const CART_CHILDREN = 'wcc_children';
    /** Cart item data of a component line: its composite line's cart key, and its slot key. */
    public const CART_PARENT = 'wcc_parent';
    public const CART_SLOT = 'wcc_slot';
    /** Order item meta of a composite line: its selection as JSON. */
    public const ORDER_SELECTION = '_wcc_selection';
    /** Order item meta of a composite line and its components: the cart key that ties them together. */
    public const ORDER_GROUP = '_wcc_group';
    /** Order item meta of a component line, shown to the buyer: the composite's name and the slot's title. */
    public const ORDER_PART_OF = 'wcc_part_of';
    public const ORDER_SLOT = 'wcc_slot';
}
