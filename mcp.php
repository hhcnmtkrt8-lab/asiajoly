<?php
/**
 * Asiajoly read-only MCP server (Model Context Protocol, Streamable HTTP).
 *
 * Published at https://asiajoly.com/mcp and advertised by
 * /.well-known/mcp/server-card.json (SEP-1649).
 *
 * The server is stateless and read-only: it exposes the catalogue, prices,
 * shipping terms and contact facts already published on the site. Every
 * response is a single JSON-RPC 2.0 object (the Streamable HTTP transport
 * allows application/json responses, no SSE stream is opened).
 */
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

const MCP_MAX_BODY = 1048576;
const MCP_PROTOCOLS = ['2025-06-18', '2025-03-26', '2024-11-05'];
const MCP_LATEST = '2025-06-18';

if (!function_exists('array_is_list')) {
    function array_is_list(array $value): bool
    {
        $index = 0;
        foreach ($value as $key => $_unused) {
            if ($key !== $index++) {
                return false;
            }
        }
        return true;
    }
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Mcp-Session-Id, MCP-Protocol-Version, Authorization');
header('Access-Control-Expose-Headers: Mcp-Session-Id');
header('X-Content-Type-Options: nosniff');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($method === 'GET' || $method === 'HEAD') {
    http_response_code(405);
    header('Allow: POST, OPTIONS');
    echo json_encode([
        'jsonrpc' => '2.0',
        'id' => null,
        'error' => [
            'code' => -32000,
            'message' => 'This MCP endpoint accepts POST JSON-RPC 2.0 requests (Streamable HTTP).',
        ],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    header('Allow: POST, OPTIONS');
    echo json_encode([
        'jsonrpc' => '2.0',
        'id' => null,
        'error' => ['code' => -32000, 'message' => 'Method not allowed.'],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input', false, null, 0, MCP_MAX_BODY + 1);
if ($raw === false) {
    http_response_code(400);
    echo json_encode(rpc_error(null, -32700, 'Parse error.'));
    exit;
}
if (strlen($raw) > MCP_MAX_BODY) {
    http_response_code(413);
    echo json_encode(rpc_error(null, -32600, 'Request body too large.'));
    exit;
}
if (trim($raw) === '') {
    http_response_code(400);
    echo json_encode(rpc_error(null, -32700, 'Parse error: empty body.'));
    exit;
}

$payload = json_decode($raw, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(rpc_error(null, -32700, 'Parse error: invalid JSON.'));
    exit;
}

$is_batch = array_is_list($payload);
$requests = $is_batch ? $payload : [$payload];
$responses = [];

foreach ($requests as $request) {
    try {
        $response = mcp_handle($request);
    } catch (Throwable $e) {
        $response = rpc_error(
            is_array($request) && array_key_exists('id', $request) ? $request['id'] : null,
            -32603,
            'Internal error.'
        );
    }
    if ($response !== null) {
        $responses[] = $response;
    }
}

if ($responses === []) {
    http_response_code(202);
    exit;
}

http_response_code(200);
echo json_encode(
    $is_batch ? $responses : $responses[0],
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
);

// ---------------------------------------------------------------------------
// JSON-RPC dispatch
// ---------------------------------------------------------------------------

function mcp_handle($request)
{
    if (!is_array($request) || ($request['jsonrpc'] ?? '') !== '2.0' || !isset($request['method'])) {
        return rpc_error(
            is_array($request) && array_key_exists('id', $request) ? $request['id'] : null,
            -32600,
            'Invalid Request.'
        );
    }

    $has_id = array_key_exists('id', $request);
    $id = $has_id ? $request['id'] : null;
    $method = (string) $request['method'];
    $params = isset($request['params']) && is_array($request['params']) ? $request['params'] : [];

    // Notifications never get a response.
    if (!$has_id) {
        return null;
    }

    switch ($method) {
        case 'initialize':
            return rpc_result($id, mcp_initialize($params));

        case 'ping':
            return rpc_result($id, new stdClass());

        case 'tools/list':
            return rpc_result($id, ['tools' => mcp_card()['tools'] ?? []]);

        case 'tools/call':
            return mcp_tools_call($id, $params);

        case 'resources/list':
            return rpc_result($id, ['resources' => mcp_card()['resources'] ?? []]);

        case 'resources/templates/list':
            return rpc_result($id, ['resourceTemplates' => []]);

        case 'resources/read':
            return mcp_resources_read($id, $params);

        case 'prompts/list':
            return rpc_result($id, ['prompts' => mcp_card()['prompts'] ?? []]);

        case 'prompts/get':
            return mcp_prompts_get($id, $params);

        case 'completion/complete':
            return rpc_result($id, ['completion' => ['values' => [], 'hasMore' => false]]);

        case 'logging/setLevel':
            return rpc_result($id, new stdClass());

        default:
            return rpc_error($id, -32601, 'Method not found: ' . $method);
    }
}

function mcp_initialize(array $params): array
{
    $requested = isset($params['protocolVersion']) ? (string) $params['protocolVersion'] : MCP_LATEST;
    $version = in_array($requested, MCP_PROTOCOLS, true) ? $requested : MCP_LATEST;
    $card = mcp_card();

    return [
        'protocolVersion' => $version,
        'capabilities' => $card['capabilities'] ?? ['tools' => ['listChanged' => false]],
        'serverInfo' => $card['serverInfo'] ?? [
            'name' => 'asiajoly-store',
            'title' => 'Asiajoly Store',
            'version' => '1.0.0',
        ],
        'instructions' => $card['instructions'] ?? '',
    ];
}

function mcp_tools_call($id, array $params)
{
    $name = isset($params['name']) ? (string) $params['name'] : '';
    $args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];

    try {
        switch ($name) {
            case 'list_products':
                $text = tool_list_products();
                break;
            case 'search_products':
                $query = isset($args['query']) ? (string) $args['query'] : '';
                $category = isset($args['category']) ? (string) $args['category'] : '';
                $text = tool_search_products($query, $category);
                break;
            case 'get_product':
                $product_id = isset($args['id']) ? (string) $args['id'] : '';
                $text = tool_get_product($product_id);
                break;
            case 'get_pricing':
                $text = tool_get_pricing();
                break;
            case 'get_shipping_returns':
                $text = tool_get_shipping_returns();
                break;
            case 'get_contact':
                $text = tool_get_contact();
                break;
            default:
                return rpc_error($id, -32602, 'Unknown tool: ' . $name);
        }
    } catch (Throwable $e) {
        return rpc_result($id, [
            'content' => [['type' => 'text', 'text' => 'The tool could not read the published data.']],
            'isError' => true,
        ]);
    }

    return rpc_result($id, [
        'content' => [['type' => 'text', 'text' => $text]],
        'isError' => false,
    ]);
}

function mcp_resources_read($id, array $params)
{
    $uri = isset($params['uri']) ? (string) $params['uri'] : '';
    $resource = mcp_read_resource($uri);
    if ($resource === null) {
        return rpc_error($id, -32002, 'Resource not found: ' . $uri);
    }

    return rpc_result($id, [
        'contents' => [[
            'uri' => $uri,
            'mimeType' => $resource['mimeType'],
            'text' => $resource['text'],
        ]],
    ]);
}

function mcp_prompts_get($id, array $params)
{
    $name = isset($params['name']) ? (string) $params['name'] : '';
    $args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];

    if ($name === 'choose_a_fountain') {
        $pets = trim((string) ($args['pets'] ?? ''));
        $home = trim((string) ($args['home'] ?? ''));
        $lines = [
            'Help the customer choose one Asiajoly Spring fountain. Compare only the fountains on https://asiajoly.com/shop.html?line=spring and quote current USD prices.',
            'Spring 01 Pro ($169): 2.8 L, app intake tracking, 72-hour battery backup. Best when the customer wants data or outage cover.',
            'Spring 01 ($129): 2.8 L, 316 stainless steel, 24 dB. Best all-round choice for two cats or a small dog.',
            'Spring 02 ($99): 2.0 L glazed ceramic. Best when the fountain will sit in a living room and looks matter.',
            'Spring Mini ($79): 1.2 L. Best for one cat and a small counter.',
            'Ask about counter space, the number of pets and whether the home loses power. Do not invent specifications or promise outcomes.',
        ];
        if ($pets !== '') {
            $lines[] = 'Pets: ' . $pets . '.';
        }
        if ($home !== '') {
            $lines[] = 'Home: ' . $home . '.';
        }
        return rpc_result($id, [
            'description' => 'Choose a Spring fountain for a home.',
            'messages' => [[
                'role' => 'user',
                'content' => ['type' => 'text', 'text' => implode("\n", $lines)],
            ]],
        ]);
    }

    return rpc_error($id, -32602, 'Unknown prompt: ' . $name);
}

// ---------------------------------------------------------------------------
// Card, catalogue and site facts
// ---------------------------------------------------------------------------

function mcp_card(): array
{
    static $card = null;
    if ($card === null) {
        $path = __DIR__ . '/.well-known/mcp/server-card.json';
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $card = is_array($decoded) ? $decoded : [];
    }
    return $card;
}

function products(): array
{
    static $products = null;
    if ($products !== null) {
        return $products;
    }

    $products = [
        'spring-01-pro' => [
            'name' => 'Spring 01 Pro', 'line' => 'Spring', 'category' => 'Fountains', 'price' => 169,
            'tagline' => "Know how much they drink, even when the power's out.",
            'description' => "Spring 01 with the quiet, dishwasher-safe build, plus an app that logs intake and pings you when water runs low. A 72-hour battery keeps the water moving through short outages, so a flicker doesn't interrupt the day's drinking.",
            'url' => 'https://asiajoly.com/p-spring-01-pro.html',
        ],
        'spring-01' => [
            'name' => 'Spring 01', 'line' => 'Spring', 'category' => 'Fountains', 'price' => 129,
            'tagline' => 'Moving water, quiet enough to forget.',
            'description' => 'A drinking fountain in 316 stainless steel that keeps water moving at 24 decibels. The whole thing comes apart into five dishwasher-safe pieces in thirty seconds, so cleaning is a non-event. 2.8 liters of capacity means less refilling for a two-cat home.',
            'url' => 'https://asiajoly.com/p-spring-01.html',
        ],
        'spring-02' => [
            'name' => 'Spring 02', 'line' => 'Spring', 'category' => 'Fountains', 'price' => 99,
            'tagline' => 'A glazed ceramic fountain that reads as furniture.',
            'description' => 'A water fountain with a glazed ceramic body in soft, earthy colors. The water contact is ceramic, the sound is a barely-there 24 decibels, and the five parts come apart in thirty seconds for the dishwasher. Two liters, sized for one cat or a small dog.',
            'url' => 'https://asiajoly.com/p-spring-02.html',
        ],
        'spring-mini' => [
            'name' => 'Spring Mini', 'line' => 'Spring', 'category' => 'Fountains', 'price' => 79,
            'tagline' => 'A full fountain in a small-apartment size.',
            'description' => 'The same moving-water design, scaled to 1.2 liters for a single cat or a tight counter. Still quiet at 24 decibels, still five parts and a thirty-second teardown, still dishwasher-safe. Small enough to live beside the kettle without asking for the whole counter.',
            'url' => 'https://asiajoly.com/p-spring-mini.html',
        ],
        'feast-01-pro' => [
            'name' => 'Feast 01 Pro', 'line' => 'Feast', 'category' => 'Feeders', 'price' => 229,
            'tagline' => 'See them, talk to them, feed them from anywhere.',
            'description' => 'A 6-liter feeder with a 1080p camera and two-way audio, so you can check on a mid-day meal and say a few words. Same stainless bowl insert and 8-to-12-gram portions as Feast 01, with battery backup for short outages. Bigger hopper for longer stretches away.',
            'url' => 'https://asiajoly.com/p-feast-01-pro.html',
        ],
        'feast-01' => [
            'name' => 'Feast 01', 'line' => 'Feast', 'category' => 'Feeders', 'price' => 149,
            'tagline' => "Scheduled meals that don't look like a gadget.",
            'description' => 'A 4-liter automatic feeder with a stainless steel bowl insert and a twist-lock lid that keeps the kibble sealed. Portions from 8 to 12 grams, Wi-Fi scheduling on 2.4 GHz, and a battery backup if the power dips. Calm enough to sit in a kitchen, not a lab.',
            'url' => 'https://asiajoly.com/p-feast-01.html',
        ],
        'feast-mini' => [
            'name' => 'Feast Mini', 'line' => 'Feast', 'category' => 'Feeders', 'price' => 89,
            'tagline' => 'Small feeder, same stainless bowl and schedule.',
            'description' => 'A 2.5-liter automatic feeder for one pet or a small kitchen. The stainless bowl insert lifts out, the lid twists shut, and portions run 8 to 12 grams on a 2.4 GHz schedule. Battery backup keeps meals on time if the power blinks.',
            'url' => 'https://asiajoly.com/p-feast-mini.html',
        ],
        'still-bowl' => [
            'name' => 'Still Bowl', 'line' => 'Still', 'category' => 'Bowls', 'price' => 45,
            'tagline' => 'A bowl that earns its place on the counter.',
            'description' => 'A 400-milliliter bowl in glazed stoneware or 316 stainless steel, with a non-slip silicone foot that keeps it where you set it. Sized for water or a meal, and shaped to look at home beside your own dishes rather than tucked away in a corner.',
            'url' => 'https://asiajoly.com/p-still-bowl.html',
        ],
        'still-mat' => [
            'name' => 'Still Mat', 'line' => 'Still', 'category' => 'Bowls', 'price' => 29,
            'tagline' => 'Catches the mess and keeps its looks.',
            'description' => 'A food-grade silicone mat with a raised lip that holds spills and scattered kibble in one place. Dishwasher-safe, so a rinse and a cycle brings it back clean. Lays flat under a bowl or feeder and disappears into the counter rather than shouting pet product.',
            'url' => 'https://asiajoly.com/p-still-mat.html',
        ],
        'play-snuffle' => [
            'name' => 'Play Snuffle', 'line' => 'Play', 'category' => 'Play', 'price' => 39,
            'tagline' => 'Turn dinner into a quiet hunt.',
            'description' => 'A snuffle mat that hides kibble in soft folds, so a meal takes ten quiet minutes of sniffing instead of ten seconds of gulping. Machine washable when it gets grubby, and built to survive normal play. Not indestructible, but honest about it.',
            'url' => 'https://asiajoly.com/p-play-snuffle.html',
        ],
        'play-ball' => [
            'name' => 'Play Ball', 'line' => 'Play', 'category' => 'Play', 'price' => 24,
            'tagline' => 'Treats, one bounce at a time.',
            'description' => "A TPE treat ball that releases a little food as it rolls, turning a snack into a game. Washable, treat-dispensing, and built to take normal play from an enthusiastic chewer for a season. Not indestructible, and we won't pretend otherwise.",
            'url' => 'https://asiajoly.com/p-play-ball.html',
        ],
        'filter-3' => [
            'name' => 'Filter 3-pack', 'line' => 'Care', 'category' => 'Care', 'price' => 19,
            'tagline' => 'Keep the water tasting like water.',
            'description' => "A three-pack of replacement filters for Spring fountains. Each one runs about thirty days, so the pack covers a season of clean, fresh-tasting water. Swap one in during a routine refill and you're done in under a minute.",
            'url' => 'https://asiajoly.com/p-filter-3.html',
        ],
        'pump' => [
            'name' => 'Replaceable Pump', 'line' => 'Care', 'category' => 'Care', 'price' => 18,
            'tagline' => 'A spare pump for the long run.',
            'description' => 'The replaceable pump that keeps a Spring fountain moving. Rated for about eighteen months, and designed to swap in without tools when the old one finally tires. A small, inexpensive part that keeps a good fountain out of the bin.',
            'url' => 'https://asiajoly.com/p-pump.html',
        ],
    ];

    return $products;
}

function find_product(string $product_id): ?array
{
    $items = products();
    if (isset($items[$product_id])) {
        return $items[$product_id] + ['id' => $product_id];
    }
    foreach ($items as $id => $product) {
        if (strcasecmp($id, $product_id) === 0 || strcasecmp($product['name'], $product_id) === 0) {
            return $product + ['id' => $id];
        }
    }
    return null;
}

function money(int $amount): string
{
    return '$' . number_format($amount);
}

function read_site_file(string $relative): string
{
    $path = __DIR__ . '/' . ltrim($relative, '/');
    return is_file($path) ? (string) file_get_contents($path) : '';
}

function mcp_read_resource(string $uri): ?array
{
    $map = [
        'https://asiajoly.com/llms.txt' => ['llms.txt', 'text/plain'],
        'https://asiajoly.com/index.md' => ['index.md', 'text/markdown'],
        'https://asiajoly.com/shop.md' => ['shop.md', 'text/markdown'],
        'https://asiajoly.com/.well-known/mcp/server-card.json' => ['.well-known/mcp/server-card.json', 'application/json'],
    ];
    if (!isset($map[$uri])) {
        return null;
    }
    $text = read_site_file($map[$uri][0]);
    if ($text === '') {
        return null;
    }
    return ['mimeType' => $map[$uri][1], 'text' => $text];
}

// ---------------------------------------------------------------------------
// Text helpers (mbstring is present on Hostinger, but keep the endpoint portable)
// ---------------------------------------------------------------------------

function text_lower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function text_pos(string $haystack, string $needle)
{
    return function_exists('mb_strpos') ? mb_strpos($haystack, $needle) : strpos($haystack, $needle);
}

function text_len(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

// ---------------------------------------------------------------------------
// Tools
// ---------------------------------------------------------------------------

function tool_line(int $index, string $id, array $product): string
{
    return sprintf(
        "%d. %s — %s\n   URL: %s\n   Summary: %s",
        $index,
        $product['name'],
        money((int) $product['price']),
        $product['url'],
        $product['tagline']
    );
}

function tool_list_products(): string
{
    $lines = ['Asiajoly catalogue (13 products, prices in USD):'];
    $index = 1;
    foreach (products() as $id => $product) {
        $lines[] = tool_line($index++, (string) $id, $product);
    }
    return implode("\n", $lines);
}

function tool_search_products(string $query, string $category): string
{
    $needle = text_lower(trim($query));
    $category = trim($category);
    $hits = [];

    foreach (products() as $id => $product) {
        if ($category !== '' && strcasecmp($product['category'], $category) !== 0) {
            continue;
        }
        $haystack = text_lower(implode(' ', [
            $id,
            $product['name'],
            $product['line'],
            $product['category'],
            $product['tagline'],
            $product['description'],
        ]));
        if ($needle === '' || text_pos($haystack, $needle) !== false) {
            $hits[] = $product + ['id' => $id];
        }
    }

    // If the whole phrase misses, fall back to any word in the query.
    if ($hits === [] && $needle !== '') {
        $words = preg_split('/\s+/', $needle) ?: [];
        foreach (products() as $id => $product) {
            if ($category !== '' && strcasecmp($product['category'], $category) !== 0) {
                continue;
            }
            $haystack = text_lower($product['name'] . ' ' . $product['line'] . ' ' . $product['category'] . ' ' . $product['tagline']);
            foreach ($words as $word) {
                if (text_len($word) >= 3 && text_pos($haystack, $word) !== false) {
                    $hits[] = $product + ['id' => $id];
                    break;
                }
            }
        }
    }

    if ($hits === []) {
        return sprintf(
            'No products matched %s%s. Browse the full catalogue at https://asiajoly.com/shop.html.',
            $query !== '' ? '"' . $query . '"' : 'that search',
            $category !== '' ? ' in ' . $category : ''
        );
    }

    $lines = [sprintf('Found %d product(s) matching %s%s:', count($hits), $query !== '' ? '"' . $query . '"' : 'the catalogue', $category !== '' ? ' in ' . $category : '')];
    foreach ($hits as $index => $product) {
        $lines[] = tool_line($index + 1, (string) $product['id'], $product);
    }
    return implode("\n", $lines);
}

function tool_get_product(string $product_id): string
{
    $product = find_product($product_id);
    if ($product === null) {
        return 'No product with id "' . $product_id . '". Valid ids: ' . implode(', ', array_keys(products())) . '.';
    }

    return sprintf(
        "%s\nPrice: %s USD\nLine: %s\nCategory: %s\nURL: %s\nSummary: %s\n\n%s",
        $product['name'],
        money((int) $product['price']),
        $product['line'],
        $product['category'],
        $product['url'],
        $product['tagline'],
        $product['description']
    );
}

function tool_get_pricing(): string
{
    $lines = ['Asiajoly price list (USD, preview build):'];
    $line = '';
    foreach (products() as $id => $product) {
        if ($product['line'] !== $line) {
            $line = $product['line'];
            $lines[] = '';
            $lines[] = $line . ' —';
        }
        $lines[] = sprintf('  %s: %s  %s', $product['name'], money((int) $product['price']), $product['url']);
    }
    $lines[] = '';
    $lines[] = 'Shipping is free over $120. Prices are design targets in a preview build; the price at checkout is the price you pay.';
    return implode("\n", $lines);
}

function tool_get_shipping_returns(): string
{
    return implode("\n", [
        'Shipping: free over $120 within the United States; a flat $8 below that.',
        'Dispatch: orders leave the warehouse within 1–2 business days; US delivery typically 3–7 business days.',
        'International: we ship to Canada, the UK and the EU. Local duties or VAT may apply and are shown before payment where possible.',
        'Returns and trial: 30-day trial. If your pet does not take to a product, contact support and we will arrange a return under the trial terms.',
        'Warranty: every product carries a warranty against manufacturing defects. The pump and filter are replaceable parts, so most problems are solved with a spare rather than a return.',
        'Full terms: https://asiajoly.com/shipping.html · https://asiajoly.com/returns.html · https://asiajoly.com/warranty.html',
    ]);
}

function tool_get_contact(): string
{
    return implode("\n", [
        'Support: hello@asiajoly.com',
        'Wholesale: trade@asiajoly.com',
        'Returns: returns@asiajoly.com',
        'Contact page: https://asiajoly.com/contact.html',
        'We reply from hello@asiajoly.com; allow a few days and check spam before following up.',
    ]);
}

// ---------------------------------------------------------------------------
// JSON-RPC helpers
// ---------------------------------------------------------------------------

function rpc_result($id, $result): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
}

function rpc_error($id, int $code, string $message): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
}
