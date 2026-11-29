<?php
// order_items.php - prices an order from the shop's own product list.

/**
 * Takes the cart the browser sent and the products as [id => row], and returns [items, total].
 * Only each item's id, quantity and colour label are taken from the browser, never a price.
 */
function priceOrderItems(array $cart, array $products): array
{
    $items = [];
    $total = 0.0;
    foreach ($cart as $line) {
        $id = is_array($line) ? filter_var($line['id'] ?? null, FILTER_VALIDATE_INT) : false;
        $qty = is_array($line) ? filter_var($line['qty'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]) : false;
        if ($id === false || $qty === false) {
            throw new RuntimeException('Your cart has an invalid item. Please remove it and add it again.');
        }
        if (!isset($products[$id])) {
            throw new RuntimeException('An item in your cart is no longer available. Please remove it and try again.');
        }
        $product = $products[$id];

        // the product page adds the chosen colour to the name, e.g. "Trolley Bag (Pink)"
        $name = is_string($line['name'] ?? null) ? $line['name'] : '';
        if (strpos($name, $product['name'] . ' (') !== 0 || strlen($name) > 200) {
            $name = $product['name'];
        }

        $price = (float)$product['price'];
        $items[] = ['id' => $id, 'name' => $name, 'price' => $price, 'img' => $product['image'], 'cat' => $product['category'], 'qty' => $qty];
        $total += $price * $qty;
    }
    return [$items, round($total, 2)];
}
