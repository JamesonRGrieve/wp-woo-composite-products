# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 Jameson Grieve
"""Composites from the choices on the page to the order and the stock, on a real WordPress and WooCommerce.

python3 -I tests/WordPress <site url>, with WP set to the wp command.
"""

import json
import re
import secrets
import sys

from shop import Shop, Visitor, at

SETUP = r"""
use WooCompositeProducts\Component;
use WooCompositeProducts\Composite;
use WooCompositeProducts\Pricing;
use WooCompositeProducts\Wp\Composites;
$make = static function (string $name, string $price, ?int $stock = null): int {
    $product = new WC_Product_Simple();
    $product->set_name($name);
    $product->set_regular_price($price);
    if ($stock !== null) {
        $product->set_manage_stock(true);
        $product->set_stock_quantity($stock);
    }
    return $product->save();
};
$steel = $make('Steel frame', '100', 20);
$wood = $make('Wood frame', '80');
$wheel = $make('Wheel', '20', 20);
$bell = $make('Bell', '10');
$bike = $make('Bike', '50');
Composites::set($bike, new Composite([
    new Component('frame', 'Frame', [$steel, $wood]),
    new Component('wheels', 'Wheels', [$wheel], min: 2, max: 3),
    new Component('bell', 'Bell', [$bell], optional: true, discount: 50.0),
], Pricing::PerItem));
$buyer = wc_create_new_customer('sam@example.com', 'sam', wp_generate_password());
echo wp_json_encode(['steel' => $steel, 'wood' => $wood, 'wheel' => $wheel, 'bell' => $bell, 'bike' => $bike,
    'buyer' => $buyer]);
"""
BUILT = [("Bike", 2, 38000), ("Steel frame", 2, 0), ("Wheel", 4, 0)]


def notices(page: str) -> list[str]:
    """Find what a page tells the visitor."""
    return re.findall(r"woocommerce-(?:error|notice).{0,300}|notice-banner.{0,300}", page, re.DOTALL) or [page[-600:]]


def build(shop: Shop, who: Visitor, quantity: int, **choices: str) -> str:
    """Send the product page's form."""
    bike = str(shop.id["bike"])
    fields = {"add-to-cart": bike, "quantity": str(quantity)}
    return who.post(f"/?p={bike}", fields | {f"wcc[{slot}]": choice for slot, choice in choices.items()})


def key(who: Visitor, name: str) -> str:
    """Find a cart line's key by its name."""
    items = at(who.store("cart")[1], "items")
    found = [str(at(item, "key")) for item in items if at(item, "name") == name] if isinstance(items, list) else []
    return found[0] if found else ""


def choose(shop: Shop) -> None:
    """Choose on the page, wrongly and rightly."""
    steel, wheel = str(shop.id["steel"]), str(shop.id["wheel"])
    page = shop.visitor().page(shop.id["bike"])
    shop.check("the page starts from the cheapest build", passed="From" in page and "170.00" in page)
    shop.check(
        "and offers a choice per slot", passed=all(f'name="wcc[{slot}]"' in page for slot in ("frame", "wheels"))
    )
    who = shop.visitor()
    answer = build(shop, who, 1, frame=steel)
    shop.check(
        "a slot can't be left out", passed="Choose a Wheels" in answer and who.lines() == [], found=notices(answer)
    )
    build(shop, who, 1, frame=str(shop.id["bell"]), wheels=wheel)
    shop.check("nor filled with something else", passed=who.lines() == [], found=who.lines())
    build(shop, who, 1, frame=steel, wheels=wheel, bell=str(shop.id["bell"]))
    chosen = [("Bike", 1, 19500), ("Steel frame", 1, 0), ("Wheel", 2, 0), ("Bell", 1, 0)]
    shop.check("a build costs what its choices make it", passed=who.lines() == chosen, found=who.lines())


def free(shop: Shop) -> None:
    """Try to get more of a component, which costs nothing, than the build includes."""
    who = shop.visitor()
    build(shop, who, 2, frame=str(shop.id["steel"]), wheels=str(shop.id["wheel"]))
    shop.check("a composite brings its components", passed=who.lines() == BUILT, found=who.lines())
    who.store("cart/update-item", {"key": key(who, "Wheel"), "quantity": 9})
    shop.check("more of a component can't be had for nothing", passed=who.lines() == BUILT, found=who.lines())
    items = at(who.store("cart")[1], "items")
    editable = [at(item, "quantity_limits", "editable") for item in items] if isinstance(items, list) else None
    shop.check("the block cart shows it as fixed", passed=editable == [True, False, False], found=editable)
    who.change(0, 1)
    one = [("Bike", 1, 19000), ("Steel frame", 1, 0), ("Wheel", 2, 0)]
    shop.check("components follow their composite", passed=who.lines() == one, found=who.lines())
    who.store("cart/remove-item", {"key": key(who, "Wheel")})
    shop.check("without a component the composite goes", passed=who.lines() == [], found=who.lines())


def bought(shop: Shop) -> int:
    """Order two: the price is the composite's and the stock is the components'."""
    who = shop.visitor()
    build(shop, who, 2, frame=str(shop.id["steel"]), wheels=str(shop.id["wheel"]))
    status, answer = who.pay()
    number = at(answer, "order_id")
    shop.check("the order goes through", passed=status == 200 and isinstance(number, int), found=answer)
    left = [shop.php(f"echo wc_get_product({shop.id[name]})->get_stock_quantity();") for name in ("steel", "wheel")]
    shop.check("its components leave the stock", passed=left == ["18", "16"], found=left)
    lines = shop.php(
        f"foreach (wc_get_order({number})->get_items() as $item) {{"
        "echo $item->get_name(), ' ', $item->get_quantity(), ' ', $item->get_total(), ' ',"
        "$item->get_meta('wcc_part_of'), ' ', $item->get_meta('wcc_slot'), '|'; }"
    )
    expected = "Bike 2 380  |Steel frame 2 0 Bike Frame|Wheel 4 0 Bike Wheels|"
    shop.check("each line says what it is part of", passed=lines == expected, found=lines)
    return number if isinstance(number, int) else 0


def short(shop: Shop) -> None:
    """Want more than the components allow."""
    steel, wheel = str(shop.id["steel"]), str(shop.id["wheel"])
    who = shop.visitor()
    answer = build(shop, who, 9, frame=steel, wheels=wheel)
    told = "enough Wheel for Wheels" in answer
    shop.check("nine can't be made of sixteen wheels", passed=told and who.lines() == [], found=notices(answer))
    build(shop, who, 8, frame=steel, wheels=wheel)
    who.change(0, 9)
    status, answer = who.pay()
    shop.check("nor ordered by raising the quantity", passed=status >= 400, found=answer)


def again(shop: Shop, number: int) -> None:
    """Place an old order again."""
    shop.php(
        f"$order = wc_get_order({number}); $order->set_customer_id({shop.id['buyer']});"
        "$order->set_status('completed'); $order->save();"
    )
    who = shop.visitor()
    password = secrets.token_urlsafe()
    shop.php(f"wp_set_password('{password}', {shop.id['buyer']});")
    login = who.ask("/?pagename=my-account")[1]
    token = re.search(r'name="woocommerce-login-nonce" value="([^"]+)"', login)
    fields = {"username": "sam", "password": password, "login": "Log in"}
    who.post("/?pagename=my-account", fields | {"woocommerce-login-nonce": token[1] if token else ""})
    who.nonce = ""
    address = f"wc_get_order({number})->get_view_order_url()"
    url: str = json.loads(shop.php(f"wp_set_current_user({shop.id['buyer']}); echo wp_json_encode({address});"))
    view = who.ask(url.removeprefix(shop.site))[1]
    link = re.search(r'href="([^"]*order_again=[^"]*)"', view)
    shop.check("the old order offers to be placed again", passed=link is not None, found=view[-900:])
    if link is not None:
        who.ask(link[1].replace("&#038;", "&").replace("&amp;", "&").removeprefix(shop.site))
    shop.check("it comes back as it was put together", passed=who.lines() == BUILT, found=who.lines())


def changed(shop: Shop) -> None:
    """Stop offering a choice while it is in a cart."""
    who = shop.visitor()
    build(shop, who, 1, frame=str(shop.id["steel"]), wheels=str(shop.id["wheel"]))
    slot = "new WooCompositeProducts\\Component"
    slots = f"[{slot}('frame', 'Frame', [{shop.id['wood']}]), {slot}('wheels', 'Wheels', [{shop.id['wheel']}], min: 2)]"
    composite = f"new WooCompositeProducts\\Composite({slots}, WooCompositeProducts\\Pricing::PerItem)"
    shop.php(f"WooCompositeProducts\\Wp\\Composites::set({shop.id['bike']}, {composite});")
    status, answer = who.pay()
    told = "choose again" in str(answer)
    shop.check("what is no longer offered can't be ordered", passed=status >= 400 and told, found=answer)


def main() -> int:
    """Run every check; 1 when one failed."""
    shop = Shop(sys.argv[1], SETUP)
    choose(shop)
    free(shop)
    number = bought(shop)
    short(shop)
    again(shop, number)
    changed(shop)
    return shop.finish("WooCompositeProducts", "wp-woo-composite-products")


if __name__ == "__main__":
    sys.exit(main())
