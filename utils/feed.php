<?php
/**
 * iPick Bridge - 읽기 전용 계좌 피드
 *
 * data/auto_secret.php 의 token 으로 인증된 요청에 잔고·미체결 요약만 JSON 으로 내려 준다.
 * 피클 미니앱 백엔드가 이 주소를 HTTPS 로 가져가 화면에 그린다(크레딧 없이 자동 갱신).
 *
 * 안전 원칙
 *   - 주문 생성·취소 호출은 넣지 않는다. 계좌 조회(잔고·미체결)만 한다.
 *   - 토큰·패스프레이즈·거래소 키·텔레그램 ID 는 응답과 로그에 남기지 않는다.
 *   - 조회 오류를 0건처럼 보이게 하지 않는다(success:false + error).
 */

if (!defined('IPICK_BRIDGE')) {
    define('IPICK_BRIDGE', true);
}

require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/upbit.php';
require_once __DIR__ . '/bridge_core.php';

if (!bridge_request_is_https()) {
    http_response_code(403);
    exit('HTTPS required');
}
header('Strict-Transport-Security: max-age=31536000');

$feedRoot = dirname(__DIR__);

if (!function_exists('feed_secret_path')) {
    function feed_secret_path($root)
    {
        // 웹루트 밖에 두고 싶으면 IPICK_AUTO_SECRET 환경변수에 파일 경로를 지정한다.
        $env = getenv('IPICK_AUTO_SECRET');
        if (is_string($env) && $env !== '' && is_file($env)) {
            return $env;
        }
        return rtrim($root, '/\\') . '/data/auto_secret.php';
    }
}

if (!function_exists('feed_load_secret')) {
    /** data/auto_secret.php 를 읽는다. 파일이 없거나 배열이 아니면 null. */
    function feed_load_secret($root)
    {
        $path = feed_secret_path($root);
        if (!is_file($path)) {
            return null;
        }
        $secret = include $path;
        return is_array($secret) ? $secret : null;
    }
}

if (!function_exists('feed_respond')) {
    function feed_respond($status, $payload)
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

if (!function_exists('feed_iso')) {
    function feed_iso()
    {
        $dt = new DateTime('now', new DateTimeZone('Asia/Seoul'));
        return $dt->format('c');
    }
}

// --- 1. 토큰 확인 -------------------------------------------------------
$secret = feed_load_secret($feedRoot);
$expected = is_array($secret) ? trim((string) ($secret['token'] ?? '')) : '';
if ($expected === '') {
    feed_respond(503, [
        'success' => false,
        'error' => 'feed_token_missing',
        'message' => 'data/auto_secret.php 가 없거나 token 이 비어 있습니다. 설치 페이지(index.php)에서 설정을 저장하면 자동으로 만들어지고, 이미 설치된 서버는 data/auto_secret.php 를 직접 만들어 token(64자리 16진수)을 넣어 주세요.',
    ]);
}

$given = isset($_GET['token']) ? trim((string) $_GET['token']) : bridge_request_header('X-Feed-Token');
if ($given === '' || !hash_equals($expected, $given)) {
    feed_respond(401, ['success' => false, 'error' => 'Forbidden']);
}

// --- 2. 15초 파일 캐시(연타·레이트리밋 보호) -----------------------------
// 잠금을 잡은 채로 조회해 동시 요청이 거래소로 몰리지 않게 한다.
$cachePath = $feedRoot . '/data/feed_cache.json';
$cacheFp = @fopen($cachePath, 'c+');
$cacheLocked = false;
if ($cacheFp) {
    $cacheLocked = flock($cacheFp, LOCK_EX);
    if ($cacheLocked) {
        $cachedRaw = stream_get_contents($cacheFp);
        $cached = $cachedRaw === '' ? null : json_decode($cachedRaw, true);
        if (is_array($cached) && isset($cached['payload'], $cached['at']) && is_array($cached['payload'])
            && time() - (int) $cached['at'] < 15) {
            $payload = $cached['payload'];
            flock($cacheFp, LOCK_UN);
            fclose($cacheFp);
            feed_respond(200, $payload);
        }
    }
}

if (!function_exists('feed_done')) {
    /** 응답을 내보내기 전에 캐시를 갱신하고 잠금을 푼다. */
    function feed_done($status, $payload, $cacheFp, $cacheLocked)
    {
        if ($cacheLocked && $cacheFp) {
            $json = json_encode(['at' => time(), 'payload' => $payload], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json !== false) {
                rewind($cacheFp);
                ftruncate($cacheFp, 0);
                fwrite($cacheFp, $json);
                fflush($cacheFp);
            }
            flock($cacheFp, LOCK_UN);
            fclose($cacheFp);
        } elseif ($cacheFp) {
            fclose($cacheFp);
        }
        feed_respond($status, $payload);
    }
}

// --- 3. 설정·거래소 자격증명 ---------------------------------------------
$config = bridge_load_config($feedRoot);
if (!is_array($config)) {
    feed_done(200, ['success' => false, 'error' => 'bridge_config_missing'], $cacheFp, $cacheLocked);
}

if (!function_exists('curl_init')) {
    feed_done(200, ['success' => false, 'error' => 'curl_unavailable'], $cacheFp, $cacheLocked);
}

$made = bridge_make_upbit($config, (string) ($secret['passphrase'] ?? ''));
if (!$made['client']) {
    feed_done(200, ['success' => false, 'error' => 'bridge_credentials_unavailable'], $cacheFp, $cacheLocked);
}
$client = $made['client'];

// --- 4. 읽기 전용 조회 ---------------------------------------------------
if (!function_exists('feed_error_name')) {
    /** 거래소 오류는 이름만 짧게 남긴다(키·토큰·패스프레이즈는 담지 않는다). */
    function feed_error_name($res)
    {
        $error = is_array($res) ? ($res['data']['error'] ?? null) : null;
        if (is_array($error) && !empty($error['name'])) {
            return (string) $error['name'];
        }
        return '';
    }
}

$balances = $client->getBalances();
if (!is_array($balances) || (int) ($balances['status'] ?? 0) !== 200 || !isset($balances['data']) || !is_array($balances['data'])) {
    $status = is_array($balances) ? (int) ($balances['status'] ?? 0) : 0;
    $name = feed_error_name($balances);
    feed_done(200, [
        'success' => false,
        'error' => 'balance_query_failed',
        'detail' => $status . ($name !== '' ? ' ' . $name : ''),
    ], $cacheFp, $cacheLocked);
}

$open = $client->getOpenOrders();
if (!is_array($open) || (int) ($open['status'] ?? 0) !== 200 || !isset($open['data']) || !is_array($open['data'])) {
    $status = is_array($open) ? (int) ($open['status'] ?? 0) : 0;
    $name = feed_error_name($open);
    feed_done(200, [
        'success' => false,
        'error' => 'orders_query_failed',
        'detail' => $status . ($name !== '' ? ' ' . $name : ''),
    ], $cacheFp, $cacheLocked);
}

$krw = 0.0;
$coins = [];
foreach ($balances['data'] as $row) {
    if (!is_array($row)) {
        continue;
    }
    $currency = (string) ($row['currency'] ?? '');
    if ($currency === '') {
        continue;
    }
    $unit = (string) ($row['unit_currency'] ?? '');
    if ($unit === '') {
        $unit = 'KRW';
    }
    if ($currency === 'KRW') {
        $krw = (float) ($row['balance'] ?? 0);
        continue;
    }
    $coins[] = [
        'market' => $unit . '-' . $currency,
        'currency' => $currency,
        'unit_currency' => $unit,
        'balance' => (string) ($row['balance'] ?? '0'),
        'locked' => (string) ($row['locked'] ?? '0'),
        'avg_buy_price' => (string) ($row['avg_buy_price'] ?? '0'),
    ];
}

$orders = [];
foreach (array_slice($open['data'], 0, 50) as $order) {
    if (!is_array($order)) {
        continue;
    }
    $orders[] = [
        'uuid' => (string) ($order['uuid'] ?? ''),
        'market' => (string) ($order['market'] ?? ''),
        'side' => (string) ($order['side'] ?? ''),
        'ord_type' => (string) ($order['ord_type'] ?? ''),
        'price' => isset($order['price']) ? (string) $order['price'] : null,
        'volume' => isset($order['volume']) ? (string) $order['volume'] : null,
        'remaining_volume' => isset($order['remaining_volume']) ? (string) $order['remaining_volume'] : null,
        'state' => (string) ($order['state'] ?? ''),
        'created_at' => (string) ($order['created_at'] ?? ''),
        'identifier' => isset($order['identifier']) ? (string) $order['identifier'] : null,
    ];
}

feed_done(200, [
    'success' => true,
    'sent_at' => feed_iso(),
    'krw' => $krw,
    'coins' => $coins,
    'orders' => $orders,
], $cacheFp, $cacheLocked);
?>
