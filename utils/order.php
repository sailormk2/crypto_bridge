<?php
/**
 * iPick Bridge - 미체결 주문 취소 엔드포인트
 *
 * data/auto_secret.php 의 token 으로 인증된 요청에 한해, 지금 미체결 목록에 있는
 * 주문 하나를 업비트에서 취소한다(또는 전부 취소한다). 피클 미니앱이 크레딧을 거치지
 * 않고 바로 취소한다.
 *
 * 안전 원칙
 *   - 취소만 한다. 주문 생성·정정은 넣지 않는다.
 *   - 단건 취소는 요청이 가리킨 주문이 현재 미체결 목록에 있을 때만 취소한다(임의 uuid 차단).
 *     목록에 없으면 거래소를 건드리지 않고 404 로 거절한다.
 *   - cancel_all 은 서버가 방금 받은 미체결 목록만 취소한다(클라이언트가 대상을 정하지 않는다).
 *     일부가 실패해도 나머지는 계속 취소하고 성공·실패를 함께 보고한다.
 *   - 같은 주문은 짧은 기록(data/order_cancel_log.json)으로 한 번만 취소한다.
 *   - 토큰·패스프레이즈·거래소 키·내부 예외 메시지는 응답과 로그에 남기지 않는다.
 *     실패는 오류 이름만 짧게 돌려준다.
 *   - 요청은 초당 상한(data/order_rate.json)으로 막는다.
 *
 * 요청: POST /utils/order.php?token=<토큰>   (또는 헤더 X-Feed-Token)
 *   JSON: {"uuid":"..."} 또는 {"identifier":"..."}      (action 없으면 단건 취소)
 *         {"action":"cancel_all"}                           (미체결 전부 취소)
 *   form: uuid=... / identifier=... / action=cancel_all
 * 응답: HTTP 200 + {"success":true,"canceled":{uuid,market,side,price,volume,identifier}}
 *       cancel_all: {"success":true,"action":"cancel_all","canceled":[...],"canceledCount":N,
 *                    "failed":[...],"failedCount":N,"checkedAt":"..."}
 *       거절도 HTTP 200 본문에 success:false, error, httpStatus(400·401·404·405·409·429·503)로 담는다.
 *       (공유 호스팅이 4xx 본문을 HTML 로 바꾸는 것을 피하려고 api.php 와 같은 방식을 쓴다.)
 */

if (!defined('IPICK_BRIDGE')) {
    define('IPICK_BRIDGE', true);
}

require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/upbit.php';
require_once __DIR__ . '/bridge_core.php';

if (!function_exists('order_secret_path')) {
    function order_secret_path($root)
    {
        // 웹루트 밖에 두고 싶으면 IPICK_AUTO_SECRET 환경변수에 파일 경로를 지정한다.
        $env = getenv('IPICK_AUTO_SECRET');
        if (is_string($env) && $env !== '' && is_file($env)) {
            return $env;
        }
        return rtrim($root, '/\\') . '/data/auto_secret.php';
    }
}

if (!function_exists('order_load_secret')) {
    /** data/auto_secret.php 를 읽는다. 파일이 없거나 배열이 아니면 null. */
    function order_load_secret($root)
    {
        $path = order_secret_path($root);
        if (!is_file($path)) {
            return null;
        }
        $secret = include $path;
        return is_array($secret) ? $secret : null;
    }
}

if (!function_exists('order_respond')) {
    function order_respond($status, $payload)
    {
        // 공유 호스팅(Apache)은 4xx/5xx 본문을 자기 HTML 오류 페이지로 바꾼다.
        // 그래서 이 저장소의 api.php 처럼 HTTP 200 안에 httpStatus 로 실제 상태를 담는다.
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if (!isset($payload['httpStatus'])) {
            $payload['httpStatus'] = $status;
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

if (!function_exists('order_iso')) {
    function order_iso()
    {
        $dt = new DateTime('now', new DateTimeZone('Asia/Seoul'));
        return $dt->format('c');
    }
}

if (!function_exists('order_error_name')) {
    /** 거래소 오류는 이름만 짧게 남긴다(키·토큰·패스프레이즈는 담지 않는다). */
    function order_error_name($res)
    {
        $error = is_array($res) ? ($res['data']['error'] ?? null) : null;
        if (is_array($error) && !empty($error['name'])) {
            return (string) $error['name'];
        }
        return '';
    }
}

if (!function_exists('order_find_open')) {
    /**
     * 미체결 목록에서 uuid 또는 identifier 로 주문 하나를 찾는다.
     * 둘 다 주어지면 둘 다 맞아야 한다.
     */
    function order_find_open($rows, $uuid, $identifier)
    {
        if (!is_array($rows)) {
            return null;
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($uuid !== '' && strcasecmp((string) ($row['uuid'] ?? ''), $uuid) !== 0) {
                continue;
            }
            if ($identifier !== '' && (string) ($row['identifier'] ?? '') !== $identifier) {
                continue;
            }
            return $row;
        }
        return null;
    }
}

if (!function_exists('order_log_path')) {
    function order_log_path($root)
    {
        return rtrim($root, '/\\') . '/data/order_cancel_log.json';
    }
}

if (!function_exists('order_log_read')) {
    /** 취소 기록을 읽고 오래된 항목은 버린다(6시간, 300건). */
    function order_log_read($root)
    {
        $raw = @file_get_contents(order_log_path($root));
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($data)) {
            $data = [];
        }
        $now = time();
        $kept = [];
        foreach ($data as $key => $entry) {
            if (!is_array($entry) || $now - (int) ($entry['at'] ?? 0) > 21600) {
                continue;
            }
            $kept[$key] = $entry;
        }
        if (count($kept) > 300) {
            $kept = array_slice($kept, -300, null, true);
        }
        return $kept;
    }
}

if (!function_exists('order_log_seen')) {
    /** 이 주문을 이미 취소했는지. 기록 파일을 못 읽으면 false(진행)로 둔다. */
    function order_log_seen($root, $key)
    {
        if ($key === '') {
            return false;
        }
        $log = order_log_read($root);
        return isset($log[$key]);
    }
}

if (!function_exists('order_log_add')) {
    function order_log_add($root, $key, $entry)
    {
        if ($key === '') {
            return;
        }
        $log = order_log_read($root);
        $log[$key] = $entry;
        $fp = @fopen(order_log_path($root), 'c+');
        if (!$fp) {
            return;
        }
        if (flock($fp, LOCK_EX)) {
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($log, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            fflush($fp);
            flock($fp, LOCK_UN);
        }
        fclose($fp);
        @chmod(order_log_path($root), 0600);
    }
}

if (!function_exists('order_rate_allow')) {
    /** IP 당 10초에 6건까지. 파일을 못 쓰면 막지 않는다(토큰 확인이 1차 관문). */
    function order_rate_allow($root, $ip, $max = 6, $window = 10)
    {
        $path = rtrim($root, '/\\') . '/data/order_rate.json';
        $fp = @fopen($path, 'c+');
        if (!$fp) {
            return true;
        }
        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            return true;
        }
        $raw = stream_get_contents($fp);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($data)) {
            $data = [];
        }
        $now = time();
        $kept = [];
        $mine = [];
        foreach ($data as $key => $stamps) {
            if (!is_array($stamps)) {
                continue;
            }
            $recent = [];
            foreach ($stamps as $at) {
                if ($now - (int) $at < $window) {
                    $recent[] = (int) $at;
                }
            }
            if (!$recent) {
                continue;
            }
            $kept[$key] = array_slice($recent, -$max);
            if ($key === $ip) {
                $mine = $kept[$key];
            }
        }
        $allowed = count($mine) < $max;
        if ($allowed) {
            $mine[] = $now;
            $kept[$ip] = $mine;
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($kept));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        return $allowed;
    }
}

if (!function_exists('order_read_input')) {
    /** POST 본문(JSON 또는 form)에서 uuid·identifier·action 을 읽는다. */
    function order_read_input()
    {
        $uuid = '';
        $identifier = '';
        $action = 'cancel';
        $raw = file_get_contents('php://input');
        $data = null;
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $data = $decoded;
            } else {
                $parsed = [];
                parse_str($raw, $parsed);
                if (is_array($parsed) && $parsed) {
                    $data = $parsed;
                }
            }
        }
        if (!is_array($data)) {
            $data = $_POST;
        }
        if (is_array($data)) {
            $uuid = trim((string) ($data['uuid'] ?? ''));
            $identifier = trim((string) ($data['identifier'] ?? ''));
            $rawAction = strtolower(trim((string) ($data['action'] ?? '')));
            if ($rawAction !== '') {
                $action = $rawAction;
            }
        }
        return [$uuid, $identifier, $action];
    }
}

if (!function_exists('order_view')) {
    /** 응답에 담을 취소된 주문 요약(키·토큰 없음). */
    function order_view($order)
    {
        $order = is_array($order) ? $order : [];
        $volume = $order['remaining_volume'] ?? ($order['volume'] ?? null);
        return [
            'uuid' => (string) ($order['uuid'] ?? ''),
            'market' => (string) ($order['market'] ?? ''),
            'side' => (string) ($order['side'] ?? ''),
            'price' => isset($order['price']) ? (string) $order['price'] : null,
            'volume' => isset($volume) ? (string) $volume : null,
            'identifier' => isset($order['identifier']) ? (string) $order['identifier'] : null,
        ];
    }
}

if (!function_exists('order_cancel_all')) {
    /**
     * 지금 미체결 목록의 주문을 차례로 취소한다. 일부가 실패해도 나머지를 계속 시도하고
     * 성공·실패를 함께 돌려준다. 미체결이 0건이면 거절하지 않고 0건 성공으로 답한다.
     * 키·토큰·내부 예외 메시지는 담지 않는다.
     */
    function order_cancel_all($client, $rows)
    {
        $canceled = [];
        $failed = [];
        $checkedAt = order_iso();
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $uuid = (string) ($row['uuid'] ?? '');
            if ($uuid === '') {
                $failed[] = [
                    'uuid' => '',
                    'market' => (string) ($row['market'] ?? ''),
                    'side' => (string) ($row['side'] ?? ''),
                    'identifier' => isset($row['identifier']) ? (string) $row['identifier'] : null,
                    'result' => 'failed',
                    'error' => 'order_uuid_missing',
                    'detail' => 'uuid 없음',
                ];
                continue;
            }

            $res = $client->cancelOrder($uuid);
            $status = is_array($res) ? (int) ($res['status'] ?? 0) : 0;
            if ($status !== 200) {
                $name = order_error_name($res);
                $failed[] = [
                    'uuid' => $uuid,
                    'market' => (string) ($row['market'] ?? ''),
                    'side' => (string) ($row['side'] ?? ''),
                    'identifier' => isset($row['identifier']) ? (string) $row['identifier'] : null,
                    'result' => 'failed',
                    'error' => 'cancel_failed',
                    'detail' => $status . ($name !== '' ? ' ' . $name : ''),
                ];
                continue;
            }

            // 응답에 없는 값은 미체결 목록의 행에서 가져온다.
            $item = order_view($row);
            if (isset($res['data']) && is_array($res['data'])) {
                $extra = order_view($res['data']);
                foreach (['uuid', 'market', 'side', 'price', 'volume', 'identifier'] as $key) {
                    if ($extra[$key] !== null && $extra[$key] !== '') {
                        $item[$key] = $extra[$key];
                    }
                }
            }
            if ($item['uuid'] === '') {
                $item['uuid'] = $uuid;
            }
            if (($item['volume'] === null || $item['volume'] === '') && isset($row['volume'])) {
                $item['volume'] = (string) $row['volume'];
            }
            $item['result'] = 'canceled';
            if (!empty($res['alreadyCancelled'])) {
                $item['alreadyCanceled'] = true;
            }
            $canceled[] = $item;
        }

        $payload = [
            'success' => count($failed) === 0,
            'action' => 'cancel_all',
            'canceled' => $canceled,
            'canceledCount' => count($canceled),
            'failed' => $failed,
            'failedCount' => count($failed),
            'checkedAt' => $checkedAt,
        ];
        if (count($failed) > 0) {
            $payload['error'] = 'cancel_partial';
            $payload['message'] = count($canceled) . '건 취소, ' . count($failed) . '건 실패했습니다. 남은 주문은 미체결 목록에서 확인해 주세요.';
        } elseif (!$canceled) {
            $payload['message'] = '취소할 미체결 주문이 없습니다.';
        }
        order_respond(200, $payload);
    }
}

if (!function_exists('order_main')) {
    function order_main($root)
    {
        // --- 1. HTTPS ---------------------------------------------------------
        if (!bridge_request_is_https()) {
            http_response_code(403);
            exit('HTTPS required');
        }
        header('Strict-Transport-Security: max-age=31536000');
        header('Cache-Control: no-store');

        // --- 2. 토큰 확인 -----------------------------------------------------
        $secret = order_load_secret($root);
        $expected = is_array($secret) ? trim((string) ($secret['token'] ?? '')) : '';
        if ($expected === '') {
            order_respond(503, [
                'success' => false,
                'error' => 'order_token_missing',
                'message' => 'data/auto_secret.php 가 없거나 token 이 비어 있습니다. 설치 페이지(index.php) 또는 utils/feed_setup.php 에서 설정을 저장해 주세요.',
            ]);
        }

        $given = isset($_GET['token']) ? trim((string) $_GET['token']) : bridge_request_header('X-Feed-Token');
        if ($given === '' || !hash_equals($expected, $given)) {
            order_respond(401, ['success' => false, 'error' => 'Forbidden']);
        }

        // --- 3. 요청 형식 -----------------------------------------------------
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            header('Allow: POST');
            order_respond(405, [
                'success' => false,
                'error' => 'method_not_allowed',
                'message' => 'POST 로 uuid·identifier 또는 {"action":"cancel_all"} 를 보내 주세요.',
            ]);
        }

        list($uuid, $identifier, $action) = order_read_input();
        if ($action !== 'cancel' && $action !== 'cancel_all') {
            order_respond(400, [
                'success' => false,
                'error' => 'invalid_request',
                'message' => 'action 은 cancel 또는 cancel_all 이어야 합니다.',
            ]);
        }
        if ($action === 'cancel') {
            if ($uuid === '' && $identifier === '') {
                order_respond(400, [
                    'success' => false,
                    'error' => 'invalid_request',
                    'message' => 'uuid 또는 identifier 가 필요합니다.',
                ]);
            }
            if ($uuid !== '' && !preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $uuid)) {
                order_respond(400, ['success' => false, 'error' => 'invalid_request', 'message' => 'uuid 형식이 올바르지 않습니다.']);
            }
            if ($identifier !== '' && !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $identifier)) {
                order_respond(400, ['success' => false, 'error' => 'invalid_request', 'message' => 'identifier 형식이 올바르지 않습니다.']);
            }
        }

        // --- 4. 초당 상한 -----------------------------------------------------
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        if (!order_rate_allow($root, $ip)) {
            order_respond(429, [
                'success' => false,
                'error' => 'too_many_requests',
                'message' => '요청이 너무 잦습니다. 잠시 뒤에 다시 시도해 주세요.',
            ]);
        }

        // --- 5. 설정·거래소 자격증명 -------------------------------------------
        $config = bridge_load_config($root);
        if (!is_array($config)) {
            order_respond(200, ['success' => false, 'error' => 'bridge_config_missing']);
        }
        if (!function_exists('curl_init')) {
            order_respond(200, ['success' => false, 'error' => 'curl_unavailable']);
        }
        $made = bridge_make_upbit($config, (string) ($secret['passphrase'] ?? ''));
        if (empty($made['client'])) {
            order_respond(200, ['success' => false, 'error' => 'bridge_credentials_unavailable']);
        }
        $client = $made['client'];

        // --- 6. 지금 미체결 목록에 있는 주문인지 먼저 확인 ---------------------
        $open = $client->getOpenOrders();
        if (!is_array($open) || (int) ($open['status'] ?? 0) !== 200 || !isset($open['data']) || !is_array($open['data'])) {
            $status = is_array($open) ? (int) ($open['status'] ?? 0) : 0;
            $name = order_error_name($open);
            order_respond(200, [
                'success' => false,
                'error' => 'orders_query_failed',
                'detail' => $status . ($name !== '' ? ' ' . $name : ''),
            ]);
        }

        // --- 6-b. 미체결 전부 취소 --------------------------------------------
        if ($action === 'cancel_all') {
            order_cancel_all($client, $open['data']);
        }

        $order = order_find_open($open['data'], $uuid, $identifier);
        if (!is_array($order)) {
            order_respond(404, [
                'success' => false,
                'error' => 'order_not_open',
                'message' => '미체결 목록에 없는 주문입니다. 이미 체결되었거나 취소되었을 수 있어 취소하지 않았습니다.',
            ]);
        }

        $orderUuid = (string) ($order['uuid'] ?? '');
        $orderIdentifier = isset($order['identifier']) ? (string) $order['identifier'] : '';
        if ($orderUuid === '') {
            order_respond(200, ['success' => false, 'error' => 'order_uuid_missing']);
        }
        $logKey = $orderUuid;

        // --- 7. 같은 주문은 한 번만 -------------------------------------------
        if (order_log_seen($root, $logKey)) {
            order_respond(409, [
                'success' => false,
                'error' => 'already_canceled',
                'message' => '이 주문은 방금 취소를 요청했습니다. 잠시 뒤 미체결 목록을 확인해 주세요.',
            ]);
        }

        // --- 8. 취소 ----------------------------------------------------------
        $res = $client->cancelOrder($orderUuid);
        $status = is_array($res) ? (int) ($res['status'] ?? 0) : 0;
        if ($status !== 200) {
            $name = order_error_name($res);
            order_respond(200, [
                'success' => false,
                'error' => 'cancel_failed',
                'detail' => $status . ($name !== '' ? ' ' . $name : ''),
            ]);
        }

        // 실제로 취소된 수량은 미체결 목록의 잔량이다. 응답에 없는 값은 그 행에서 가져온다.
        $canceled = order_view($order);
        if (isset($res['data']) && is_array($res['data'])) {
            $extra = order_view($res['data']);
            foreach (['uuid', 'market', 'side', 'price', 'volume', 'identifier'] as $key) {
                if ($extra[$key] !== null && $extra[$key] !== '') {
                    $canceled[$key] = $extra[$key];
                }
            }
        }
        if ($canceled['uuid'] === '') {
            $canceled['uuid'] = $orderUuid;
        }
        if (($canceled['volume'] === null || $canceled['volume'] === '') && isset($order['volume'])) {
            $canceled['volume'] = (string) $order['volume'];
        }

        order_log_add($root, $logKey, [
            'at' => time(),
            'uuid' => $orderUuid,
            'identifier' => $orderIdentifier,
            'market' => $canceled['market'],
            'side' => $canceled['side'],
        ]);

        order_respond(200, [
            'success' => true,
            'canceled' => $canceled,
            'canceled_at' => order_iso(),
        ]);
    }
}

// 취소 로직만 시험하려면 IPICK_ORDER_LIB_ONLY 를 먼저 정의하고 include 한다.
if (!defined('IPICK_ORDER_LIB_ONLY')) {
    try {
        order_main(dirname(__DIR__));
    } catch (Throwable $e) {
        // 내부 예외 메시지·키·토큰은 밖으로 내보내지 않는다.
        order_respond(200, ['success' => false, 'error' => 'internal_error', 'detail' => get_class($e)]);
    }
}
?>
