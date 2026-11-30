<?php
/*
 * sync_product.php - receives products from the Auto Stock Manager and writes them to the shop's `products` table.
 *
 * Upload next to products.php / api.php. Needs SYNC_KEY set in config.local.php:  putenv('SYNC_KEY=<long random text>');
 * POST only, JSON body, header "Authorization: Bearer <SYNC_KEY>". Nothing else can reach the database through it.
 *
 *   {"action":"upsert","app_id":"<item id>","name":"..","category":"luggage|kitchen|appliances","price":123,
 *    "original_price":null,"stock":5,"description":"a, b, c","badge":null,"colors":"Red|Blue","country_of_origin":null,
 *    "piece_type":"set|single|null","photos":[{"id":"..","data":"<base64 jpg/png/webp>"}]}
 *   {"action":"delete","app_id":"<item id>"}
 */
require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply(int $code, array $body): void
{
    http_response_code($code);
    echo json_encode($body);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    reply(405, ['success' => false, 'message' => 'POST only']);
}

// Connected first: config.local.php (where SYNC_KEY lives) may only be read once the connection is made.
$conn = connectDb();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);  // so a duplicate name raises an exception on every PHP version
$conn->set_charset('utf8mb4');

$key = (string)getenv('SYNC_KEY');
if ($key === '' || strlen($key) < 32) {
    reply(503, ['success' => false, 'message' => 'SYNC_KEY is not set in config.local.php']);
}
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if (!hash_equals('Bearer ' . $key, (string)$auth)) {
    reply(401, ['success' => false, 'message' => 'Unauthorized']);
}

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) {
    reply(400, ['success' => false, 'message' => 'Body must be JSON']);
}

$appId = (string)($in['app_id'] ?? '');
if (!preg_match('/^[0-9a-fA-F-]{36}$/', $appId)) {
    reply(400, ['success' => false, 'message' => 'app_id must be a 36-character id']);
}

const PHOTO_DIR = 'images/products/';
$prefix = 'aio_' . substr(sha1($appId), 0, 10) . '_';

function removePhotos(string $prefix, array $keep = []): void
{
    foreach (glob(__DIR__ . '/' . PHOTO_DIR . $prefix . '*') ?: [] as $f) {
        if (!in_array(basename($f), $keep, true)) {
            @unlink($f);
        }
    }
}

$stmt = $conn->prepare('SELECT id FROM products WHERE app_id = ? LIMIT 1');
$stmt->bind_param('s', $appId);
$stmt->execute();
$existing = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (($in['action'] ?? '') === 'delete') {
    if ($existing) {
        $stmt = $conn->prepare('DELETE FROM products WHERE app_id = ?');
        $stmt->bind_param('s', $appId);
        $stmt->execute();
        $stmt->close();
        removePhotos($prefix);
    }
    reply(200, ['success' => true, 'deleted' => (bool)$existing]);
}

if (($in['action'] ?? '') !== 'upsert') {
    reply(400, ['success' => false, 'message' => 'action must be upsert or delete']);
}

// ── validate ────────────────────────────────────────────────────────────────────────────────────────────────────────
$name = trim((string)($in['name'] ?? ''));
$category = strtolower(trim((string)($in['category'] ?? '')));
$price = $in['price'] ?? null;
$stock = $in['stock'] ?? null;
if ($name === '' || mb_strlen($name) > 150) {
    reply(422, ['success' => false, 'message' => 'name is required (max 150 characters)']);
}
if (!in_array($category, ['luggage', 'kitchen', 'appliances'], true)) {
    reply(422, ['success' => false, 'message' => 'category must be luggage, kitchen or appliances']);
}
if (!is_numeric($price) || $price < 0 || $price > 99999999) {
    reply(422, ['success' => false, 'message' => 'price must be a number']);
}
if (!is_numeric($stock) || $stock < 0 || $stock > 1000000) {
    reply(422, ['success' => false, 'message' => 'stock must be a whole number']);
}
$price = round((float)$price, 2);
$stock = (int)$stock;
$orig = (isset($in['original_price']) && is_numeric($in['original_price']) && $in['original_price'] > 0) ? round((float)$in['original_price'], 2) : null;
$text = function ($k, $max) use ($in) {
    $v = trim((string)($in[$k] ?? ''));
    return $v === '' ? null : mb_substr($v, 0, $max);
};
$description = $text('description', 255);
$badge = $text('badge', 50);
$colors = $text('colors', 255);
$country = $text('country_of_origin', 100);
$piece = in_array(($in['piece_type'] ?? ''), ['set', 'single'], true) ? $in['piece_type'] : null;

// ── photos: written as files under images/products/, first one is the cover ────────────────────────────────────────────
$photos = is_array($in['photos'] ?? null) ? array_slice($in['photos'], 0, 8) : [];
if (!$photos) {
    reply(422, ['success' => false, 'message' => 'At least one photo is required']);
}
$allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
$saved = [];
foreach ($photos as $i => $p) {
    $bin = base64_decode((string)($p['data'] ?? ''), true);
    if ($bin === false || strlen($bin) > 6 * 1024 * 1024) {
        reply(422, ['success' => false, 'message' => 'Photo ' . ($i + 1) . ' is not valid or is over 6 MB']);
    }
    $info = @getimagesizefromstring($bin);
    if (!$info || !isset($allowed[$info[2]])) {
        reply(422, ['success' => false, 'message' => 'Photo ' . ($i + 1) . ' must be a JPG, PNG or WEBP image']);
    }
    $file = $prefix . ($i + 1) . '.' . $allowed[$info[2]];
    if (file_put_contents(__DIR__ . '/' . PHOTO_DIR . $file, $bin) === false) {
        reply(500, ['success' => false, 'message' => 'Could not save photo ' . ($i + 1)]);
    }
    $saved[] = $file;
}
removePhotos($prefix, $saved);  // drops photos that were removed in the app
$image = PHOTO_DIR . $saved[0];
$images = count($saved) > 1 ? implode('|', array_map(function ($f) { return PHOTO_DIR . $f; }, array_slice($saved, 1))) : null;

// ── write ───────────────────────────────────────────────────────────────────────────────────────────────────────────
try {
    if (!$existing) {  // a product that was on the site before the app: adopt it by name the first time, keeping its row (and its id)
        $stmt = $conn->prepare('SELECT id FROM products WHERE name = ? AND app_id IS NULL LIMIT 1');
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
    if ($existing) {
        // COALESCE: a field the app does not send (colours, badge, original price...) keeps what the site already has.
        $stmt = $conn->prepare('UPDATE products SET name=?, category=?, price=?, original_price=COALESCE(?, original_price), stock=?, image=?, images=?, colors=COALESCE(?, colors), country_of_origin=COALESCE(?, country_of_origin), piece_type=COALESCE(?, piece_type), description=COALESCE(?, description), badge=COALESCE(?, badge), app_id=? WHERE id=?');
        $existingId = (int)$existing['id'];
        $stmt->bind_param('ssddissssssssi', $name, $category, $price, $orig, $stock, $image, $images, $colors, $country, $piece, $description, $badge, $appId, $existingId);
    } else {
        $stmt = $conn->prepare('INSERT INTO products (name, category, price, original_price, stock, image, images, colors, country_of_origin, piece_type, description, badge, app_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->bind_param('ssddissssssss', $name, $category, $price, $orig, $stock, $image, $images, $colors, $country, $piece, $description, $badge, $appId);
    }
    $stmt->execute();
    $stmt->close();
} catch (mysqli_sql_exception $e) {
    if ((int)$e->getCode() === 1062) {  // `name` is unique in this table
        reply(409, ['success' => false, 'message' => 'Another product already uses the name "' . $name . '"']);
    }
    error_log('sync_product: ' . $e->getMessage());
    reply(500, ['success' => false, 'message' => 'Database error']);
}
reply(200, ['success' => true, 'created' => !$existing, 'photos' => count($saved)]);
