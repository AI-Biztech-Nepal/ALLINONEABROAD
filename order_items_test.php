<?php
// Self-check for order_items.php. Run: php order_items_test.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/order_items.php';

$products = [7 => ['name' => 'Bag', 'price' => '6000.00', 'image' => 'bag.png', 'category' => 'luggage']];
$run = static function (array $cart) use ($products) {
    try {
        return priceOrderItems($cart, $products);
    } catch (RuntimeException $e) {
        return null;
    }
};

$faked = $run([['id' => 7, 'qty' => 2, 'price' => 1, 'name' => 'Free stuff']]);
$colour = $run([['id' => 7, 'qty' => 1, 'name' => 'Bag (Pink)']]);
$cases = [
    'browser price ignored' => $faked !== null && $faked[1] === 12000.0,
    'browser name ignored'  => $faked !== null && $faked[0][0]['name'] === 'Bag',
    'colour kept'           => $colour !== null && $colour[0][0]['name'] === 'Bag (Pink)',
    'unknown product'       => $run([['id' => 8, 'qty' => 1]]) === null,
    'zero quantity'         => $run([['id' => 7, 'qty' => 0]]) === null,
    'negative quantity'     => $run([['id' => 7, 'qty' => -1]]) === null,
    'half quantity'         => $run([['id' => 7, 'qty' => 1.5]]) === null,
    'not an item'           => $run(['x']) === null,
];
foreach ($cases as $name => $ok) {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . PHP_EOL;
}
exit(in_array(false, $cases, true) ? 1 : 0);
