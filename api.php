<?php
// 리버스 프록시는 신뢰할 수 있는 프록시에서만 환경 변수를 설정한다.
$bridgeHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443);
if (!$bridgeHttps && getenv('IPICK_TRUST_PROXY_HTTPS') === '1') {
    $bridgeHttps = strtolower(trim($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}
if (!$bridgeHttps) {
    http_response_code(403);
    exit('HTTPS required');
}
header('Strict-Transport-Security: max-age=31536000');

/**
 * iPick Bridge - External API Endpoint (v2.0 Hardened)
 * - Mutual Auth: Bridge API Key (HMAC-SHA256 + Timestamp + Nonce) + Telegram ID + Passphrase
 * - Optional IP Whitelist & Auth Failure Rate Limiter
 * - Upbit 429/418/5xx Retry & Status Propagation + Remaining-Req Header Forwarding
 */

// Hold a shared lock while processing requests, so an update cannot mix file versions.
$updateLock = @fopen(__DIR__ . '/data/update.lock', 'c+');
if (!$updateLock || !flock($updateLock, LOCK_SH)) { http_response_code(503); exit('Update lock unavailable'); }
define('IPICK_BRIDGE', true);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/utils/crypto.php';
require_once __DIR__ . '/utils/upbit.php';
require_once __DIR__ . '/utils/journal.php';

function respondJson($statusCode, $payload) {
    // Shared hostings (e.g. Apache ErrorDocument on 401/403/405) may replace non-200 bodies with HTML.
    // Always emit HTTP 200 for JSON responses and carry the logical status in `httpStatus`.
    http_response_code(200);
    if (!isset($payload['httpStatus'])) {
        $payload['httpStatus'] = $statusCode;
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function getClientIp() {
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function getRequestHeader($name) {
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$serverKey])) {
        return trim((string) $_SERVER[$serverKey]);
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp($k, $name) === 0) {
                return trim((string) $v);
            }
        }
    }
    return '';
}

function checkAndRecordRateLimit($ip, $isFailure = false) {
    $file = __DIR__ . '/data/rate_limit.json';
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return false;
    }
    if (!flock($fp, LOCK_EX)) { fclose($fp); return false; }
    $raw = stream_get_contents($fp);
    $data = $raw ? json_decode($raw, true) : [];
    if (!is_array($data)) {
        $data = [];
    }

    $now = time();
    // Cleanup expired entries
    foreach ($data as $k => $entry) {
        $blockedUntil = $entry['blockedUntil'] ?? 0;
        $firstAt = $entry['firstAt'] ?? 0;
        if ($blockedUntil < $now && ($now - $firstAt) > 300) {
            unset($data[$k]);
        }
    }

    $entry = $data[$ip] ?? ['count' => 0, 'firstAt' => $now, 'blockedUntil' => 0];
    if (($entry['blockedUntil'] ?? 0) > $now) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return false;
    }

    if ($isFailure) {
        if (($now - ($entry['firstAt'] ?? $now)) > 300) {
            $entry = ['count' => 1, 'firstAt' => $now, 'blockedUntil' => 0];
        } else {
            $entry['count'] = ($entry['count'] ?? 0) + 1;
            if ($entry['count'] >= 30) {
                $entry['blockedUntil'] = $now + 300; // 5 min block
            }
        }
        $data[$ip] = $entry;
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
    }

    flock($fp, LOCK_UN);
    fclose($fp);
    return true;
}

function checkAndStoreNonce($nonce) {
    $file = __DIR__ . '/data/nonces.json';
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return false;
    }
    if (!flock($fp, LOCK_EX)) { fclose($fp); return false; }
    $raw = stream_get_contents($fp);
    $nonces = $raw ? json_decode($raw, true) : [];
    if (!is_array($nonces)) {
        $nonces = [];
    }

    $now = time();
    foreach ($nonces as $n => $ts) {
        if (($now - (int) $ts) > 120) {
            unset($nonces[$n]);
        }
    }

    if (isset($nonces[$nonce])) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return false;
    }

    $nonces[$nonce] = $now;
    ftruncate($fp, 0);
    rewind($fp);
    $stored = fwrite($fp, json_encode($nonces));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $stored !== false;
}

// 1. Load Config (prefer PHP-guarded config.php, fallback to legacy config.json)
$configPhpPath = __DIR__ . '/data/config.php';
$configJsonPath = __DIR__ . '/data/config.json';
$config = null;

if (file_exists($configPhpPath)) {
    $config = include $configPhpPath;
} elseif (file_exists($configJsonPath)) {
    $config = json_decode(file_get_contents($configJsonPath), true);
}

if (!is_array($config)) {
    respondJson(503, ['success' => false, 'error' => 'Bridge is not configured. Run index.php first.']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondJson(405, ['success' => false, 'error' => 'Method Not Allowed']);
}

$clientIp = getClientIp();

// 2. IP Whitelist Check (if configured)
if (!empty($config['allowedIps']) && is_array($config['allowedIps'])) {
    if (!in_array($clientIp, $config['allowedIps'], true)) {
        error_log("[Bridge Security] Blocked unauthorized IP: {$clientIp}");
        respondJson(403, ['success' => false, 'error' => 'Forbidden: IP not whitelisted']);
    }
}

// 3. Brute-force Rate Limit Check
if (!checkAndRecordRateLimit($clientIp, false)) {
    respondJson(429, ['success' => false, 'error' => 'Too many failed authentication attempts. Temporarily blocked.']);
}

// 4. Read Raw Body & Verify HMAC Signature (when bridgeApiKey is configured)
$rawBody = file_get_contents('php://input');
$input = json_decode($rawBody, true);
if (!is_array($input)) {
    respondJson(400, ['success' => false, 'error' => 'Invalid JSON input']);
}

$bridgeApiKey = $config['bridgeApiKey'] ?? '';
if ($bridgeApiKey === '') {
    respondJson(503, ['success' => false, 'error' => 'Bridge API key is required; configure a key before use']);
}
if ($bridgeApiKey !== '') {
    $keyId = getRequestHeader('X-Bridge-Key-Id');
    $timestamp = getRequestHeader('X-Bridge-Timestamp');
    $nonce = getRequestHeader('X-Bridge-Nonce');
    $signature = getRequestHeader('X-Bridge-Signature');

    if (!$keyId || !$timestamp || !$nonce || !$signature) {
        checkAndRecordRateLimit($clientIp, true);
        respondJson(401, ['success' => false, 'error' => 'Missing Bridge API authentication headers']);
    }

    if (!ctype_digit((string) $timestamp) || abs(time() - (int) $timestamp) > 60) {
        checkAndRecordRateLimit($clientIp, true);
        respondJson(401, ['success' => false, 'error' => 'Request timestamp expired or invalid']);
    }

    if (!hash_equals(Crypto::getKeyId($bridgeApiKey), $keyId)) {
        checkAndRecordRateLimit($clientIp, true);
        respondJson(401, ['success' => false, 'error' => 'Invalid Bridge API Key ID']);
    }

    if (!Crypto::verifyHmacSignature($timestamp, $nonce, $rawBody, $signature, $bridgeApiKey)) {
        checkAndRecordRateLimit($clientIp, true);
        respondJson(401, ['success' => false, 'error' => 'Invalid HMAC signature']);
    }

    if (!checkAndStoreNonce($nonce)) {
        checkAndRecordRateLimit($clientIp, true);
        respondJson(401, ['success' => false, 'error' => 'Replay detected: duplicate nonce']);
    }
}

// 5. Telegram ID + Passphrase Verification & Upbit Key Decryption
$action = $input['action'] ?? 'order';
$telegramId = $input['telegramId'] ?? null;
$passphrase = $input['passphrase'] ?? null;

if (!$telegramId || !$passphrase) {
    checkAndRecordRateLimit($clientIp, true);
    respondJson(400, ['success' => false, 'error' => 'Missing telegramId or passphrase']);
}

if ((string) ($config['telegramId'] ?? '') !== (string) $telegramId) {
    checkAndRecordRateLimit($clientIp, true);
    respondJson(403, ['success' => false, 'error' => 'Telegram ID mismatch']);
}

$accessKey = Crypto::decrypt($config['upbitKey'] ?? '', $passphrase);
$secretKey = Crypto::decrypt($config['upbitSecret'] ?? '', $passphrase);

if (!$accessKey || !$secretKey) {
    checkAndRecordRateLimit($clientIp, true);
    respondJson(401, ['success' => false, 'error' => 'Invalid passphrase. Decryption failed.']);
}

$upbit = new UpbitClient($accessKey, $secretKey);

function formatUpbitError($data, $status = 0) {
    if (is_array($data) && isset($data['error'])) {
        $err = $data['error'];
        if (is_array($err)) {
            $name = $err['name'] ?? '';
            $msg = $err['message'] ?? json_encode($err, JSON_UNESCAPED_UNICODE);
            return $name ? "{$name}: {$msg}" : $msg;
        }
        return (string) $err;
    }
    return $status ? "Upbit API Error (HTTP {$status})" : "Unknown Upbit API Error";
}

function mapHttpStatus($upbitStatus) {
    if ($upbitStatus === 429 || $upbitStatus === 418) {
        return $upbitStatus;
    }
    if ($upbitStatus >= 500 || $upbitStatus === 0) {
        return 502;
    }
    if ($upbitStatus >= 400) {
        return 400;
    }
    return 200;
}

// 6. Action Dispatch
switch ($action) {
    case 'get_candles':
        $symbol = strtoupper(trim((string) ($input['symbol'] ?? '')));
        $isBatch = array_key_exists('timeframes', $input);
        $requested = $isBatch ? $input['timeframes'] : [$input['timeframe'] ?? '15'];
        if (!is_array($requested) || count($requested) < 1 || count($requested) > 4) {
            respondJson(400, ['success' => false, 'error' => 'Invalid timeframes']);
        }
        $aliases = ['15m' => '15', '1h' => '60', '60m' => '60', '4h' => '240', '240m' => '240', '1d' => '1440', '1440m' => '1440'];
        $timeframes = [];
        foreach ($requested as $value) {
            if (!is_string($value) && !is_int($value)) respondJson(400, ['success' => false, 'error' => 'Invalid timeframe']);
            $value = strtolower(trim((string) $value));
            $timeframes[] = $aliases[$value] ?? $value;
        }
        $limit = filter_var($input['limit'] ?? 200, FILTER_VALIDATE_INT);
        if (!preg_match('/^KRW-[A-Z0-9]{1,20}$/', $symbol) || count(array_unique($timeframes)) !== count($timeframes) || count(array_diff($timeframes, ['1', '3', '5', '10', '15', '30', '60', '240', '1440'])) > 0 || $limit === false || $limit < 1 || $limit > 500) {
            respondJson(400, ['success' => false, 'error' => 'Invalid symbol, timeframe or limit']);
        }
        if (!function_exists('curl_init')) {
            respondJson(503, ['success' => false, 'error' => 'PHP curl extension is required']);
        }
        $query = http_build_query(['symbol' => $symbol, $isBatch ? 'timeframes' : 'tf' => $isBatch ? implode(',', $timeframes) : $timeframes[0], 'limit' => $limit]);
        $candleTimestamp = (string) time();
        $candleNonce = bin2hex(random_bytes(16));
        $candleSignature = hash_hmac('sha256', "bridge-candles-v1\n{$telegramId}\n{$candleTimestamp}\n{$candleNonce}\n{$query}", $bridgeApiKey);
        $curl = curl_init('https://ai.ibotcrypto.shop/api/market/bridge-candles?' . $query);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_HTTPHEADER => ['Accept: application/json', 'X-Bridge-User: ' . $telegramId, 'X-Bridge-Timestamp: ' . $candleTimestamp, 'X-Bridge-Nonce: ' . $candleNonce, 'X-Bridge-Signature: ' . $candleSignature]]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        $result = is_string($body) ? json_decode($body, true) : null;
        $dataKey = $isBatch ? 'series' : 'candles';
        if ($status !== 200 || !is_array($result) || ($result['success'] ?? false) !== true || ($result['source'] ?? '') !== 'redis' || !isset($result[$dataKey]) || !is_array($result[$dataKey])) {
            respondJson(503, ['success' => false, 'error' => 'Candle data service unavailable']);
        }
        respondJson(200, $result);

    case 'health':
        respondJson(200, [
            'success' => true,
            'version' => trim((string) file_get_contents(__DIR__ . '/VERSION')),
            'hmacEnabled' => ($bridgeApiKey !== ''),
            'timestamp' => time()
        ]);

    case 'verify':
        $res = $upbit->getBalances();
        if ($res['status'] !== 200 || !is_array($res['data']) || isset($res['data']['error'])) {
            $upbitErr = formatUpbitError($res['data'], $res['status']);
            respondJson(200, [
                'success' => false,
                'bridgeConnected' => true,
                'upbitVerified' => false,
                'hmacEnabled' => ($bridgeApiKey !== ''),
                'error' => '브릿지 연결은 성공했으나 업비트 API 오류: ' . $upbitErr,
                'upbitError' => $upbitErr,
                'rateLimit' => $res['rateLimit'] ?? null
            ]);
        }
        $krwBalance = 0;
        $usdtBalance = 0;
        foreach ($res['data'] as $balance) {
            if (isset($balance['currency'])) {
                if ($balance['currency'] === 'KRW') $krwBalance = $balance['balance'];
                if ($balance['currency'] === 'USDT') $usdtBalance = $balance['balance'];
            }
        }
        respondJson(200, [
            'success' => true,
            'bridgeConnected' => true,
            'upbitVerified' => true,
            'message' => 'Bridge connected and authenticated',
            'hmacEnabled' => ($bridgeApiKey !== ''),
            'balances' => ['KRW' => $krwBalance, 'USDT' => $usdtBalance],
            'rateLimit' => $res['rateLimit'] ?? null
        ]);

    case 'get_balance':
        $targetCoin = $input['targetCoin'] ?? 'ALL';
        $res = $upbit->getBalances();
        if ($res['status'] !== 200 || !is_array($res['data']) || isset($res['data']['error'])) {
            respondJson(mapHttpStatus($res['status']), [
                'success' => false,
                'error' => formatUpbitError($res['data'], $res['status']),
                'rateLimit' => $res['rateLimit'] ?? null
            ]);
        }
        if ($targetCoin === 'ALL') {
            respondJson(200, [
                'success' => true,
                'accounts' => $res['data'],
                'rateLimit' => $res['rateLimit'] ?? null
            ]);
        }
        $available = 0;
        foreach ($res['data'] as $balance) {
            if (isset($balance['currency']) && $balance['currency'] === $targetCoin) {
                $available = $balance['balance'];
                break;
            }
        }
        respondJson(200, [
            'success' => true,
            'available' => $available,
            'rateLimit' => $res['rateLimit'] ?? null
        ]);

    case 'get_orders':
        $symbol = $input['symbol'] ?? null;
        $res = $upbit->getOpenOrders($symbol);
        if ($res['status'] !== 200 || isset($res['data']['error'])) {
            respondJson(mapHttpStatus($res['status']), [
                'success' => false,
                'error' => formatUpbitError($res['data'], $res['status']),
                'rateLimit' => $res['rateLimit'] ?? null
            ]);
        }
        respondJson(200, [
            'success' => true,
            'orders' => is_array($res['data']) ? $res['data'] : [],
            'rateLimit' => $res['rateLimit'] ?? null
        ]);

    case 'get_order':
        $uuid = $input['uuid'] ?? null;
        if (!$uuid) {
            $res = $upbit->getOpenOrders(null);
            if ($res['status'] !== 200 || isset($res['data']['error'])) {
                respondJson(mapHttpStatus($res['status']), [
                    'success' => false,
                    'error' => formatUpbitError($res['data'], $res['status']),
                    'orders' => [],
                    'rateLimit' => $res['rateLimit'] ?? null
                ]);
            }
            respondJson(200, [
                'success' => true,
                'orders' => is_array($res['data']) ? $res['data'] : [],
                'rateLimit' => $res['rateLimit'] ?? null
            ]);
        }
        $res = $upbit->getOrder($uuid);
        if ($res['status'] !== 200 || isset($res['data']['error'])) {
            respondJson(mapHttpStatus($res['status']), [
                'success' => false,
                'error' => formatUpbitError($res['data'], $res['status']),
                'rateLimit' => $res['rateLimit'] ?? null
            ]);
        }
        respondJson(200, [
            'success' => true,
            'order' => $res['data'],
            'rateLimit' => $res['rateLimit'] ?? null
        ]);

    case 'get_closed_orders':
        $symbol = $input['symbol'] ?? null;
        $limit = $input['limit'] ?? 20;
        $res = $upbit->getClosedOrders($symbol, $limit);
        if ($res['status'] !== 200 || isset($res['data']['error'])) {
            respondJson(mapHttpStatus($res['status']), [
                'success' => false,
                'error' => formatUpbitError($res['data'], $res['status']),
                'rateLimit' => $res['rateLimit'] ?? null
            ]);
        }
        respondJson(200, [
            'success' => true,
            'orders' => is_array($res['data']) ? $res['data'] : [],
            'rateLimit' => $res['rateLimit'] ?? null
        ]);

    case 'get_ticker':
        $symbol = $input['symbol'] ?? null;
        if (!$symbol) {
            respondJson(400, ['success' => false, 'error' => 'Missing symbol for get_ticker']);
        }
        $res = $upbit->getTicker($symbol);
        if ($res['status'] !== 200 || !is_array($res['data']) || isset($res['data']['error']) || count($res['data']) === 0) {
            respondJson(mapHttpStatus($res['status']), [
                'success' => false,
                'error' => formatUpbitError($res['data'], $res['status']),
                'rateLimit' => $res['rateLimit'] ?? null
            ]);
        }
        respondJson(200, [
            'success' => true,
            'ticker' => $res['data'][0],
            'rateLimit' => $res['rateLimit'] ?? null
        ]);

    case 'cancel_order':
        $uuid = $input['uuid'] ?? $input['orderId'] ?? null;
        if (!$uuid) {
            respondJson(400, ['success' => false, 'error' => 'Missing uuid for cancel_order']);
        }
        $res = $upbit->cancelOrder($uuid);
        $isSuccess = ($res['status'] === 200 || $res['status'] === 201);
        respondJson($isSuccess ? 200 : mapHttpStatus($res['status']), [
            'success' => $isSuccess,
            'alreadyCancelled' => !empty($res['alreadyCancelled']),
            'result' => $res['data'],
            'error' => !$isSuccess ? formatUpbitError($res['data'], $res['status']) : null,
            'rateLimit' => $res['rateLimit'] ?? null
        ]);

    case 'cancel_all':
        $symbol = $input['symbol'] ?? null;
        if (!$symbol) {
            respondJson(400, ['success' => false, 'error' => 'Missing symbol for cancel_all']);
        }
        $openRes = $upbit->getOpenOrders($symbol);
        if ($openRes['status'] !== 200 || isset($openRes['data']['error'])) {
            respondJson(mapHttpStatus($openRes['status']), [
                'success' => false,
                'error' => formatUpbitError($openRes['data'], $openRes['status']),
                'rateLimit' => $openRes['rateLimit'] ?? null
            ]);
        }
        $cancelledCount = 0;
        $errors = [];
        if (is_array($openRes['data'])) {
            foreach ($openRes['data'] as $order) {
                $cRes = $upbit->cancelOrder($order['uuid']);
                if ($cRes['status'] === 200 || $cRes['status'] === 201) {
                    $cancelledCount++;
                } else {
                    $errors[] = ['uuid' => $order['uuid'], 'error' => formatUpbitError($cRes['data'], $cRes['status'])];
                }
                usleep(120000); // 120ms delay to respect order rate limit
            }
        }
        respondJson(count($errors) === 0 ? 200 : 502, [
            'success' => count($errors) === 0,
            'cancelled' => $cancelledCount,
            'errors' => count($errors) > 0 ? $errors : null,
            'rateLimit' => $upbit->getLastRateLimit()
        ]);

    case 'cancel_and_new':
        $prevOrderId = $input['prevOrderId'] ?? $input['prev_order_uuid'] ?? null;
        $symbol = $input['symbol'] ?? null;
        $side = $input['side'] ?? 'sell';
        $type = $input['type'] ?? 'limit';
        if (!$prevOrderId || !$symbol) {
            respondJson(400, ['success' => false, 'error' => 'Missing prevOrderId or symbol for cancel_and_new']);
        }
        $newOrdType = ($type === 'limit') ? 'limit' : ($side === 'buy' ? 'price' : 'market');
        $params = [
            'prev_order_uuid' => $prevOrderId,
            'new_ord_type' => $newOrdType
        ];
        if (!empty($input['remainOnly'])) {
            $params['new_volume'] = 'remain_only';
        } elseif ($side === 'sell' || $newOrdType === 'limit') {
            $params['new_volume'] = (string) ($input['quantity'] ?? $input['volume'] ?? '');
        }
        if ($newOrdType === 'limit' || $side === 'buy') {
            if (isset($input['price'])) {
                $params['new_price'] = (string) $input['price'];
            }
        }
        if (!empty($input['identifier'])) {
            $params['new_identifier'] = (string) $input['identifier'];
        }
        $res = $upbit->cancelAndNewOrder($params);
        $isSuccess = ($res['status'] === 200 || $res['status'] === 201);
        respondJson($isSuccess ? 200 : mapHttpStatus($res['status']), [
            'success' => $isSuccess,
            'order' => $res['data'],
            'error' => !$isSuccess ? formatUpbitError($res['data'], $res['status']) : null,
            'rateLimit' => $res['rateLimit'] ?? null
        ]);

    case 'order':
        $symbol = $input['symbol'] ?? null;
        $side = $input['side'] ?? 'buy';
        $type = $input['type'] ?? 'market';
        $signalId = $input['signalId'] ?? null;
        $identifier = $input['identifier'] ?? null;

        if (!$symbol) {
            respondJson(400, ['success' => false, 'error' => 'Missing symbol for order']);
        }

        $orderParams = [
            'market' => $symbol,
            'side' => ($side === 'buy') ? 'bid' : 'ask',
            'ord_type' => ($type === 'market') ? ($side === 'buy' ? 'price' : 'market') : 'limit',
        ];

        if ($type === 'limit') {
            $orderParams['price'] = (string) ($input['price'] ?? 0);
            $orderParams['volume'] = (string) ($input['volume'] ?? $input['quantity'] ?? 0);
        } elseif ($side === 'buy') {
            // Accept amount, price, or quantity for market buy (total KRW)
            $buyAmount = $input['amount'] ?? $input['price'] ?? $input['quantity'] ?? 0;
            $orderParams['price'] = (string) $buyAmount;
        } else {
            $orderParams['volume'] = (string) ($input['volume'] ?? $input['quantity'] ?? 0);
        }

        if ($identifier) {
            $orderParams['identifier'] = (string) $identifier;
        }

        $res = $upbit->placeOrder($orderParams);
        $isSuccess = ($res['status'] === 200 || $res['status'] === 201);

        respondJson($isSuccess ? 200 : mapHttpStatus($res['status']), [
            'success' => $isSuccess,
            'status' => $res['status'],
            'order' => $res['data'],
            'signalId' => $signalId,
            'error' => !$isSuccess ? formatUpbitError($res['data'], $res['status']) : null,
            'rateLimit' => $res['rateLimit'] ?? null
        ]);

    case 'log_trade':
        $trade = $input['trade'] ?? null;
        if (!is_array($trade) || empty($trade['symbol'])) {
            respondJson(400, ['success' => false, 'error' => 'Missing trade payload']);
        }
        $journal = new JournalStore($config);
        $saved = $journal->recordTrade($trade);
        respondJson($saved ? 200 : 500, [
            'success' => $saved,
            'storage' => $journal->isUsingMysql() ? 'mysql' : 'json'
        ]);

    case 'sync_trades':
        $trades = $input['trades'] ?? null;
        if (!is_array($trades)) {
            respondJson(400, ['success' => false, 'error' => 'Missing trades array']);
        }
        $journal = new JournalStore($config);
        $count = $journal->recordTradesBatch(array_slice($trades, 0, 200));
        respondJson(200, [
            'success' => true,
            'syncedCount' => $count,
            'storage' => $journal->isUsingMysql() ? 'mysql' : 'json'
        ]);

    case 'get_journal':
        $modeFilter = $input['mode'] ?? 'all';
        $journal = new JournalStore($config);
        respondJson(200, array_merge(['success' => true], $journal->getSummaryAndJournals($modeFilter)));

    default:
        respondJson(400, ['success' => false, 'error' => 'Unknown action: ' . $action]);
}
?>
