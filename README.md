# wp-woo-composite-products

Configurable composite products: the customer builds the product from component choices.

A companion to [wp-woo-idempotent-importer](https://github.com/JamesonRGrieve/wp-woo-idempotent-importer):
the importer mirrors stores from Shopify, BigCommerce, Squarespace, Wix, Magento, Lightspeed, Ecwid, Etsy and
Square into WooCommerce, and must enforce everything the source store enforced. Where WooCommerce can't hold
a concern natively, a companion plugin like this one holds it, one plugin per concern.

## What it does

- **Slots.** A simple product becomes a composite when it has slots. Each slot offers a list of products or
  variations, may be optional, takes a fixed quantity or a range (`qty=1-3`), can preselect a default, and can
  take a percentage off its products. A composite can't contain another composite.
- **Pricing.** *Per item*: the composite's own price (often 0, a base) plus each chosen product at its quantity,
  less its slot's discount; the shop shows "From" the cheapest build. *Fixed*: the composite's own price,
  whatever is chosen.
- **Stock.** The composite is in stock while every required slot has a product in stock at its minimum. Each
  chosen product goes into the cart as its own line at no charge, so WooCommerce checks and takes its stock.
  Choices out of stock are disabled on the product page, and an add to cart without enough stock is refused.
- **Cart.** Component lines follow the composite's quantity, can't be changed or removed on their own, and
  go with it when it is removed or restored. Two different builds are two lines.
- **Orders.** The composite line keeps its choices as JSON (`_wcc_selection`); each component line shows
  "Part of" and "Choice for", and both share a group key (`_wcc_group`).
- **Admin.** On the General tab of a simple product: the slots, one a line, and the pricing. A line is
  `key | Title | product IDs | settings`, for example `frame | Frame | 41, 42 | default=41` or
  `bell | Bell | 60 | optional qty=1-2 discount=10`. A line that can't be saved is refused with a notice.

## PHP API

```php
use WooCompositeProducts\Component;
use WooCompositeProducts\Composite;
use WooCompositeProducts\Pricing;
use WooCompositeProducts\Wp\Composites;

Composites::set($productId, new Composite([
    new Component('frame', 'Frame', [41, 42], default: 41),
    new Component('wheels', 'Wheels', [50, 51], min: 2),
    new Component('bell', 'Bell', [60], optional: true, discount: 10.0),
], Pricing::PerItem));   // saves only when it changed; returns whether it saved
Composites::get($product);          // ?Composite
Composites::apply($product, null);  // no longer a composite (not saved)
```

`Composite` is pure and testable on its own: `defaults()`, `problems($selection)`, `price()`, `lowestPrice()`,
`available()`, `buildable()`, `toJson()`/`fromJson()`.

## Status

Built: the model, admin, storefront, cart and order lines, with unit tests. An end-to-end run on WordPress and
WooCommerce is still to do.

## Development

```
composer install   # also wires the pre-commit hook
bash tools/ci.sh <result dir>   # the whole gate, in podman: format, types, tests, coverage, ratchets, audit
```

## License

AGPL-3.0-or-later.
