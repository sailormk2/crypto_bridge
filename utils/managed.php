<?php
/**
 * iPick Bridge - 크립토아이봇 관리 주문 및 수동자산 감시 API 대행 엔드포인트
 *
 * 피클 미니앱/에이전트가 크립토아이봇의 관리 주문·수동자산 감시 API를 부르고 싶지만
 * 작업 환경 IP 가 크립토아이봇 화이트리스트에 없어 직접 호출이 막힌다(403).
 * 이 엔드포인트는 그 요청을 브릿지 서버가 대신 보내고 결과만 돌려준다.
 *
 * 인증은 두 겹이다.
 *   1) 미니앱 -> 브릿지: data/auto_secret.php 의 token (?token= 또는 X-Feed-Token 헤더).
 *      utils/feed.php · utils/order.php 와 같은 방식이다.
 *   2) 브릿지 -> 크립토아이봇: data/config.php 의 bridgeApiKey 로 X-Bridge-Key-Id ·
 *      X-Bridge-Timestamp · X-Bridge-Nonce · X-Bridge-Signature 를 만들어 붙인다.
 *      키가 v2:(AES-GCM/PBKDF2) 형식이면 data/auto_secret.php 의 passphrase 로 복호화해 쓴다.
 *      (구형 설치본처럼 평문으로 저장된 키도 그대로 받아들인다. 어느 쪽이든 키 값은
 *       응답·로그·예외 메시지에 남기지 않는다.)
 *   telegramId 는 클라이언트 값을 믿지 않고 서버 설정(data/config.php)의 값을 쓴다.
 *
 * 요청: POST /utils/managed.php?token=<토큰>   (또는 헤더 X-Feed-Token)
 *   JSON: {"action":"create|status|monitor_register|monitor_list|monitor_cancel", ...}
 *   예약 필드(telegramId · passphrase · apiKey 등)는 어떤 깊이에서든 오면 400 으로 거부한다.
 * 응답: HTTP 200 + {"success":true,"httpStatus":200,"action":"...","requestId":"...",
 *                  <크립토아이봇 응답의 안전한 필드>, "bridge":{...}}
 *       거절·오류도 HTTP 200 본문에 success:false, error, httpStatus 로 담는다
 *       (공유 호스팅이 4xx 본문을 HTML 로 바꾸는 것을 피하려고 api.php 와 같은 방식을 쓴다).
 *
 * 안전 원칙
 *   - 주문 요청은 재시도하지 않는다. 감시 등록 결과가 불명확하면 monitor_list 로 확인한다.
 *   - 보낼 주소는 설정값/상수뿐이다(클라이언트가 주소를 정할 수 없다). HTTPS 만 허용하고
 *     리디렉션을 따라가지 않는다.
 *   - IP 당 요청 상한(data/managed_rate.json)과 요청/응답 크기 제한이 있다.
 *   - 감사 기록(data/managed_log.json)에는 시각·action·requestId·결과만 남기고 본문은 남기지 않는다.
 */

if (!defined('IPICK_BRIDGE')) {
    define('IPICK_BRIDGE', true);
}

require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/bridge_core.php';

if (!defined('IPICK_MANAGED_ORDER_URL_DEFAULT')) {
    define('IPICK_MANAGED_ORDER_URL_DEFAULT', 'https://ai.ibotcrypto.shop/api/pickle-orders');
}
if (!defined('IPICK_MANUAL_EXIT_URL_DEFAULT')) {
    define('IPICK_MANUAL_EXIT_URL_DEFAULT', 'https://ai.ibotcrypto.shop/api/manual-asset-exit-bridge');
}
if (!defined('IPICK_MANAGED_MAX_BODY')) {
    define('IPICK_MANAGED_MAX_BODY', 16384);
}
if (!defined('IPICK_MANAGED_MAX_RESPONSE')) {
    define('IPICK_MANAGED_MAX_RESPONSE', 65536);
}

if (!function_exists('managed_secret_path')) {
    function managed_secret_path($root)
    {
        // 웹루트 밖에 두고 싶으면 IPICK_AUTO_SECRET 환경변수에 파일 경로를 지정한다.
        $env = getenv('IPICK_AUTO_SECRET');
        if (is_string($env) && $env !== '' && is_file($env)) {
            return $env;
        }
        return rtrim($root, '/\\') . '/data/auto_secret.php';
    }
}

if (!function_exists('managed_load_secret')) {
    /** data/auto_secret.php 를 읽는다. 파일이 없거나 배열이 아니면 null. */
    function managed_load_secret($root)
    {
        $path = managed_secret_path($root);
        if (!is_file($path)) {
            return null;
        }
        $secret = include $path;
        return is_array($secret) ? $secret : null;
    }
}

if (!function_exists('managed_respond')) {
    function managed_respond($status, $payload)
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

if (!function_exists('managed_iso')) {
    function managed_iso()
    {
        $dt = new DateTime('now', new DateTimeZone('Asia/Seoul'));
        return $dt->format('c');
    }
}

if (!function_exists('managed_invalid')) {
    /** 400 invalid_request 로 끝낸다. 넘겨받은 안내문만 그대로 쓴다(비밀값 없음). */
    function managed_invalid($message)
    {
        managed_respond(400, [
            'success' => false,
            'error' => 'invalid_request',
            'message' => $message,
        ]);
    }
}

if (!function_exists('managed_check_endpoint')) {
    /**
     * 대행 주소 하나를 검사한다. 쓸 수 있으면 그대로, 아니면 ''.
     * HTTPS 만 허용하고 사용자정보·fragment 가 붙은 주소는 거부한다.
     * 로컬 시험용 http 는 IPICK_MANAGED_ALLOW_INSECURE=1 이고 호스트가 루프백일 때만 통과한다.
     */
    function managed_check_endpoint($url)
    {
        $parts = parse_url(trim((string) $url));
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return '';
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        if ($scheme === 'https') {
            return trim((string) $url);
        }
        $loopback = in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true);
        if ($scheme === 'http' && $loopback && getenv('IPICK_MANAGED_ALLOW_INSECURE') === '1') {
            return trim((string) $url);
        }
        return '';
    }
}

if (!function_exists('managed_endpoint')) {
    /**
     * 보낼 관리 주문 API 주소. 환경변수 > data/config.php 의 managedOrderUrl > 기본 상수 순서.
     * 값을 지정했는데 형식이 틀리면 기본 주소로 몰래 되돌아가지 않고 빈 값(설정 오류)을 돌려준다.
     */
    function managed_endpoint($config, $kind = 'order')
    {
        $override = '';
        $envName = $kind === 'manual_exit' ? 'IPICK_MANUAL_EXIT_URL' : 'IPICK_MANAGED_ORDER_URL';
        $configName = $kind === 'manual_exit' ? 'managedMonitorUrl' : 'managedOrderUrl';
        $default = $kind === 'manual_exit' ? IPICK_MANUAL_EXIT_URL_DEFAULT : IPICK_MANAGED_ORDER_URL_DEFAULT;
        $env = getenv($envName);
        if (is_string($env) && trim($env) !== '') {
            $override = trim($env);
        } elseif (is_array($config) && isset($config[$configName]) && is_string($config[$configName]) && trim($config[$configName]) !== '') {
            $override = trim($config[$configName]);
        }
        if ($override !== '') {
            return managed_check_endpoint($override);
        }
        return managed_check_endpoint($default);
    }
}

if (!function_exists('managed_api_key')) {
    /**
     * data/config.php 의 bridgeApiKey 를 실제 키 문자열로 만든다. 실패하면 null.
     * v2: 로 시작하면 passphrase 로 AES-GCM 복호화하고, 그 밖의 값은 구형 평문 키로 본다.
     */
    function managed_api_key($config, $passphrase)
    {
        if (!is_array($config)) {
            return null;
        }
        $raw = $config['bridgeApiKey'] ?? '';
        if (!is_string($raw)) {
            return null;
        }
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (strpos($raw, 'v2:') === 0) {
            $decrypted = Crypto::decrypt($raw, (string) $passphrase);
            if (!is_string($decrypted) || trim($decrypted) === '') {
                return null;
            }
            $raw = trim($decrypted);
        }
        // 키는 한 줄의 토큰이어야 한다(개행·공백·제어문자가 섞이면 헤더 주입 위험).
        if (!preg_match('/^[\x21-\x7E]{16,512}$/', $raw)) {
            return null;
        }
        return $raw;
    }
}

if (!function_exists('managed_telegram_id')) {
    /** 서버 설정의 telegramId. 비어 있거나 형식이 이상하면 ''. */
    function managed_telegram_id($config)
    {
        $id = is_array($config) ? trim((string) ($config['telegramId'] ?? '')) : '';
        if ($id === '' || !preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $id)) {
            return '';
        }
        return $id;
    }
}

if (!function_exists('managed_rate_allow')) {
    /** IP 당 10초에 10건까지. 파일을 못 쓰면 막지 않는다(토큰 확인이 1차 관문). */
    function managed_rate_allow($root, $ip, $max = 10, $window = 10)
    {
        $path = rtrim($root, '/\\') . '/data/managed_rate.json';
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

if (!function_exists('managed_audit_path')) {
    function managed_audit_path($root)
    {
        return rtrim($root, '/\\') . '/data/managed_log.json';
    }
}

if (!function_exists('managed_audit')) {
    /** 최근 6시간·200건만 남긴다. 본문·키·토큰은 기록하지 않는다. */
    function managed_audit($root, $entry)
    {
        $path = managed_audit_path($root);
        $fp = @fopen($path, 'c+');
        if (!$fp) {
            return;
        }
        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            return;
        }
        $raw = stream_get_contents($fp);
        $log = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($log)) {
            $log = [];
        }
        $now = time();
        $kept = [];
        foreach ($log as $row) {
            if (is_array($row) && $now - (int) ($row['at'] ?? 0) <= 21600) {
                $kept[] = $row;
            }
        }
        $kept[] = $entry;
        if (count($kept) > 200) {
            $kept = array_slice($kept, -200);
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        @chmod($path, 0600);
    }
}

if (!function_exists('managed_reserved_key')) {
    /**
     * 클라이언트가 넣으면 안 되는 예약 필드를 찾는다(대소문자 무시).
     * 최상위에서는 action 을 허용하고, 그 아래 어떤 깊이에서든 action 도 예약이다.
     */
    function managed_reserved_key($node, $depth = 0, $top = true)
    {
        static $reserved = [
            'telegramid' => true, 'telegram_id' => true, 'passphrase' => true,
            'apikey' => true, 'api_key' => true, 'bridgeapikey' => true, 'bridge_api_key' => true,
        ];
        if ($depth > 6 || !is_array($node)) {
            return '';
        }
        foreach ($node as $key => $value) {
            $name = strtolower((string) $key);
            if (isset($reserved[$name]) || (!$top && $name === 'action')) {
                return (string) $key;
            }
            if (is_array($value)) {
                $found = managed_reserved_key($value, $depth + 1, false);
                if ($found !== '') {
                    return $found;
                }
            }
        }
        return '';
    }
}

if (!function_exists('managed_scrub')) {
    /** 응답에 담아도 되는 값만 남긴다. 비밀값으로 보이는 키는 모든 깊이에서 버린다. */
    function managed_scrub($node, $depth = 0)
    {
        static $drop = [
            'apikey' => true, 'api_key' => true, 'passphrase' => true, 'telegramid' => true,
            'telegram_id' => true, 'signature' => true, 'nonce' => true, 'token' => true,
            'bridgeapikey' => true, 'bridge_api_key' => true, 'secret' => true, 'privatekey' => true,
        ];
        if ($depth > 8) {
            return null;
        }
        if (is_array($node)) {
            $out = [];
            foreach ($node as $key => $value) {
                if (is_string($key) && isset($drop[strtolower($key)])) {
                    continue;
                }
                $out[$key] = managed_scrub($value, $depth + 1);
            }
            return $out;
        }
        if ($node === null || is_scalar($node)) {
            return $node;
        }
        return null;
    }
}

if (!function_exists('managed_forward')) {
    /**
     * 크립토아이봇으로 한 번만 보낸다(재시도 없음).
     * 돌려주는 값: body, status, errno, failed. 키·본문은 로그로 내보내지 않는다.
     */
    function managed_forward($endpoint, $apiKey, $body, $timeout = 15, $connectTimeout = 5)
    {
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $signature = hash_hmac('sha256', $timestamp . '.' . $nonce . '.' . $body, $apiKey);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            // 리디렉션을 따라가면 서명된 주문 요청이 다른 서버로 갈 수 있다.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'iPickBridge-Managed/1',
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-Bridge-Key-Id: ' . substr(hash('sha256', $apiKey), 0, 16),
                'X-Bridge-Timestamp: ' . $timestamp,
                'X-Bridge-Nonce: ' . $nonce,
                'X-Bridge-Signature: ' . $signature,
            ],
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);

        return [
            'body' => is_string($response) ? $response : '',
            'status' => $status,
            'errno' => $errno,
            'failed' => $response === false,
        ];
    }
}

if (!function_exists('managed_transport_detail')) {
    /** curl 실패를 짧은 이름으로만 남긴다(메시지에 주소·키가 섞일 수 있다). */
    function managed_transport_detail($errno)
    {
        if ((int) $errno === 28) {
            return 'timeout';
        }
        if (in_array((int) $errno, [6, 7], true)) {
            return 'connect';
        }
        if (in_array((int) $errno, [35, 51, 58, 59, 60, 64, 77, 82, 83, 90, 91], true)) {
            return 'tls';
        }
        return 'transport';
    }
}

if (!function_exists('managed_main')) {
    function managed_main($root)
    {
        // --- 1. HTTPS ---------------------------------------------------------
        if (!bridge_request_is_https()) {
            http_response_code(403);
            exit('HTTPS required');
        }
        header('Strict-Transport-Security: max-age=31536000');
        header('Cache-Control: no-store');

        // --- 2. 피드 토큰 확인 -------------------------------------------------
        $secret = managed_load_secret($root);
        $expected = is_array($secret) ? trim((string) ($secret['token'] ?? '')) : '';
        if ($expected === '') {
            managed_respond(503, [
                'success' => false,
                'error' => 'token_missing',
                'message' => 'data/auto_secret.php 가 없거나 token 이 비어 있습니다. 설치 페이지(index.php) 또는 utils/feed_setup.php 에서 설정을 저장해 주세요.',
            ]);
        }
        $given = isset($_GET['token']) ? trim((string) $_GET['token']) : bridge_request_header('X-Feed-Token');
        if ($given === '' || !hash_equals($expected, $given)) {
            managed_respond(401, [
                'success' => false,
                'error' => 'invalid_token',
                'message' => '토큰이 올바르지 않습니다. utils/feed.php 와 같은 data/auto_secret.php 의 token 을 보내 주세요.',
            ]);
        }

        // --- 3. POST 만 -------------------------------------------------------
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            header('Allow: POST');
            managed_respond(405, [
                'success' => false,
                'error' => 'method_not_allowed',
                'message' => 'POST 로 관리 주문 액션 또는 monitor_* 감시 액션을 보내 주세요.',
            ]);
        }

        // --- 4. IP 당 요청 상한 ------------------------------------------------
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        if (!managed_rate_allow($root, $ip)) {
            managed_respond(429, [
                'success' => false,
                'error' => 'too_many_requests',
                'message' => '요청이 너무 잦습니다. 잠시 뒤에 다시 시도해 주세요.',
            ]);
        }

        // --- 5. 본문 확인 ------------------------------------------------------
        $raw = (string) file_get_contents('php://input');
        if (trim($raw) === '') {
            managed_invalid('요청 본문(JSON)이 비어 있습니다.');
        }
        if (strlen($raw) > IPICK_MANAGED_MAX_BODY) {
            managed_invalid('요청 본문이 너무 큽니다(최대 16KB).');
        }
        $input = json_decode($raw, true, 8);
        // 최상위는 JSON 객체만 받는다(배열·스칼라는 거부). array_is_list 는 PHP 8.1+ 라 쓰지 않는다.
        if (!is_array($input) || substr(ltrim($raw), 0, 1) !== '{') {
            managed_invalid('요청 본문은 JSON 객체여야 합니다.');
        }

        $action = is_string($input['action'] ?? null) ? strtolower(trim($input['action'])) : '';
        $orderAction = $action === 'create' || $action === 'status';
        $monitorAction = in_array($action, ['monitor_register', 'monitor_list', 'monitor_cancel'], true);
        if (!$orderAction && !$monitorAction) {
            managed_invalid('action 은 create/status 또는 monitor_register/monitor_list/monitor_cancel 이어야 합니다.');
        }
        $requestId = is_string($input['requestId'] ?? null) ? trim($input['requestId']) : '';
        if ($requestId === '' || !preg_match('/^[A-Za-z0-9._:\-]{1,100}$/', $requestId)) {
            managed_invalid('requestId 는 1~100자의 영문·숫자·. _ : - 여야 합니다.');
        }
        $reserved = managed_reserved_key($input);
        if ($reserved !== '') {
            managed_invalid('예약된 필드는 보낼 수 없습니다: ' . preg_replace('/[^A-Za-z0-9_.\-]/', '', $reserved));
        }
        if ($action === 'create') {
            if (!isset($input['order']) || !is_array($input['order']) || !$input['order']) {
                managed_invalid('create 요청에는 주문 내용(order)이 필요합니다.');
            }
            // order 는 JSON 객체여야 한다(배열 거부).
            $orderKeys = array_keys($input['order']);
            if (!is_string($orderKeys[0])) {
                managed_invalid('order 는 JSON 객체여야 합니다.');
            }
        }
        if ($action === 'status' && isset($input['order']) && !is_array($input['order'])) {
            managed_invalid('order 는 JSON 객체여야 합니다.');
        }
        if ($action === 'monitor_register') {
            $allowed = ['action', 'requestId', 'symbol', 'takeProfitPercent', 'stopLossPercent', 'amountKrw', 'quantity', 'sellAll', 'durationMinutes'];
            if (array_diff(array_keys($input), $allowed) || !is_string($input['symbol'] ?? null) ||
                trim((string) ($input['symbol'] ?? '')) === '' || !is_numeric($input['takeProfitPercent'] ?? null) ||
                (isset($input['stopLossPercent']) && !is_numeric($input['stopLossPercent'])) ||
                (isset($input['durationMinutes']) && !is_numeric($input['durationMinutes']))) {
                managed_invalid('monitor_register 에는 symbol, takeProfitPercent와 amountKrw·quantity·sellAll 중 하나, 선택적 stopLossPercent·durationMinutes만 보낼 수 있습니다.');
            }
            // 매도 규모는 amountKrw(원화 금액) · quantity(코인 수량) · sellAll(전량 매도) 중 정확히 하나만 지정한다.
            $sizeFields = [];
            foreach (['amountKrw', 'quantity', 'sellAll'] as $sizeKey) {
                if (array_key_exists($sizeKey, $input)) {
                    $sizeFields[] = $sizeKey;
                }
            }
            if (count($sizeFields) !== 1) {
                managed_invalid('monitor_register 에는 amountKrw·quantity·sellAll 중 정확히 하나만 보내야 합니다.');
            }
            if (array_key_exists('amountKrw', $input) && (!is_numeric($input['amountKrw']) || (float) $input['amountKrw'] <= 0)) {
                managed_invalid('amountKrw 는 0보다 큰 숫자여야 합니다.');
            }
            if (array_key_exists('quantity', $input) && (!is_numeric($input['quantity']) || (float) $input['quantity'] <= 0)) {
                managed_invalid('quantity 는 0보다 큰 숫자여야 합니다.');
            }
            if (array_key_exists('sellAll', $input) && $input['sellAll'] !== true) {
                managed_invalid('sellAll 은 true 만 보낼 수 있습니다.');
            }
        }
        if ($action === 'monitor_list' && array_diff(array_keys($input), ['action', 'requestId'])) {
            managed_invalid('monitor_list 에는 추가 필드를 보낼 수 없습니다.');
        }
        if ($action === 'monitor_cancel' && (array_diff(array_keys($input), ['action', 'requestId', 'ruleId']) || !is_string($input['ruleId'] ?? null))) {
            managed_invalid('monitor_cancel 에는 ruleId가 필요합니다.');
        }

        // --- 6. 설정·브릿지 자격증명 --------------------------------------------
        $config = bridge_load_config($root);
        if (!is_array($config)) {
            managed_respond(503, ['success' => false, 'error' => 'bridge_config_missing']);
        }
        $endpoint = managed_endpoint($config, $monitorAction ? 'manual_exit' : 'order');
        if ($endpoint === '') {
            managed_respond(503, [
                'success' => false,
                'error' => 'endpoint_invalid',
                'message' => '관리 API 주소가 HTTPS 주소가 아니거나 형식이 잘못되었습니다. API 유형에 맞는 endpoint 설정을 확인해 주세요.',
            ]);
        }
        if (!function_exists('curl_init')) {
            managed_respond(503, ['success' => false, 'error' => 'curl_unavailable']);
        }
        $passphrase = (string) ($secret['passphrase'] ?? '');
        $apiKey = managed_api_key($config, $passphrase);
        $telegramId = managed_telegram_id($config);
        if ($apiKey === null || $telegramId === '') {
            managed_respond(503, [
                'success' => false,
                'error' => 'bridge_credentials_unavailable',
                'message' => 'data/config.php 의 bridgeApiKey(또는 복호화 암호)와 telegramId 를 확인해 주세요.',
            ]);
        }

        // --- 7. 보낼 본문·서명 -------------------------------------------------
        // 텔레그램 ID 와 action 은 서버가 정한다. 클라이언트가 넣은 값은 위에서 이미 거부했다.
        $forward = $input;
        $forward['action'] = $monitorAction ? str_replace('monitor_', '', $action) : $action;
        $forward['telegramId'] = $telegramId;
        $forward['requestId'] = $requestId;
        $body = json_encode($forward, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($body) || $body === '') {
            managed_invalid('요청 본문을 JSON 으로 만들지 못했습니다.');
        }

        // --- 8. 전달 ----------------------------------------------------------
        // 감시 등록은 서버가 잔고·시세를 확인하느라 조회보다 오래 걸린다.
        $res = $action === 'monitor_register'
            ? managed_forward($endpoint, $apiKey, $body, 45, 10)
            : managed_forward($endpoint, $apiKey, $body);
        if ($res['failed']) {
            $detail = managed_transport_detail($res['errno']);
            managed_audit($root, [
                'at' => time(),
                'action' => $action,
                'requestId' => $requestId,
                'result' => 'unavailable',
                'detail' => $detail,
            ]);
            managed_respond(502, [
                'success' => false,
                'error' => 'managed_unavailable',
                'detail' => $detail,
                'message' => $monitorAction ? '크립토아이봇 응답이 불명확합니다. 등록을 반복하지 말고 monitor_list 로 현재 감시를 확인하세요.' : '크립토아이봇에 요청을 보내지 못했습니다. 주문이 접수되었는지 알 수 없으니 같은 requestId 로 status 를 먼저 조회하세요.',
                'action' => $action,
                'requestId' => $requestId,
            ]);
        }

        $upstream = strlen($res['body']) > IPICK_MANAGED_MAX_RESPONSE ? null : json_decode($res['body'], true, 8);
        if (!is_array($upstream)) {
            managed_audit($root, [
                'at' => time(),
                'action' => $action,
                'requestId' => $requestId,
                'result' => 'unavailable',
                'detail' => 'response_' . (strlen($res['body']) > IPICK_MANAGED_MAX_RESPONSE ? 'too_large' : 'invalid'),
            ]);
            managed_respond(502, [
                'success' => false,
                'error' => 'managed_unavailable',
                'detail' => strlen($res['body']) > IPICK_MANAGED_MAX_RESPONSE ? 'response_too_large' : 'response_invalid',
                'message' => $monitorAction ? '크립토아이봇 응답이 불명확합니다. 등록을 반복하지 말고 monitor_list 로 현재 감시를 확인하세요.' : '크립토아이봇 응답을 읽지 못했습니다. 주문이 접수되었는지 알 수 없으니 같은 requestId 로 status 를 먼저 조회하세요.',
                'action' => $action,
                'requestId' => $requestId,
            ]);
        }

        $safe = managed_scrub($upstream);
        if (!is_array($safe)) {
            $safe = [];
        }

        // --- 9. 결과 판정 ------------------------------------------------------
        $declared = isset($safe['httpStatus']) ? (int) $safe['httpStatus'] : 0;
        $accepted = ($res['status'] >= 200 && $res['status'] < 300)
            && (($safe['success'] ?? null) === true)
            && ($declared === 0 || $declared < 400);

        if ($accepted) {
            managed_audit($root, [
                'at' => time(),
                'action' => $action,
                'requestId' => $requestId,
                'result' => 'forwarded',
            ]);
            $payload = $safe;
            // 크립토아이봇 필드는 그대로 살리되, 이 엔드포인트의 봉투가 이긴다.
            $payload['success'] = true;
            $payload['action'] = $action;
            $payload['requestId'] = $requestId;
            $payload['httpStatus'] = 200;
            $payload['bridge'] = ['forwarded_at' => managed_iso()];
            managed_respond(200, $payload);
        }

        $httpStatus = 502;
        if ($declared >= 400 && $declared <= 599) {
            $httpStatus = $declared;
        } elseif ($res['status'] >= 400 && $res['status'] <= 599) {
            $httpStatus = $res['status'];
        }
        $name = is_string($safe['error'] ?? null) && preg_match('/^[A-Za-z0-9._\-]{1,64}$/', $safe['error']) ? $safe['error'] : 'rejected';
        managed_audit($root, [
            'at' => time(),
            'action' => $action,
            'requestId' => $requestId,
            'result' => 'rejected',
            'httpStatus' => $httpStatus,
            'detail' => $name,
        ]);
        managed_respond(200, [
            'success' => false,
            'error' => 'managed_rejected',
            'detail' => $httpStatus . ' ' . $name,
            'message' => '크립토아이봇이 요청을 받아들이지 않았습니다. managed 안의 응답을 확인하세요.',
            'action' => $action,
            'requestId' => $requestId,
            'httpStatus' => $httpStatus,
            'managed' => $safe,
        ]);
    }
}

// 전달 로직만 시험하려면 IPICK_MANAGED_LIB_ONLY 를 먼저 정의하고 include 한다.
if (!defined('IPICK_MANAGED_LIB_ONLY')) {
    try {
        managed_main(dirname(__DIR__));
    } catch (Throwable $e) {
        // 내부 예외 메시지·키·토큰은 밖으로 내보내지 않는다.
        managed_respond(200, ['success' => false, 'error' => 'internal_error', 'detail' => get_class($e)]);
    }
}
?>
