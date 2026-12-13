<?php
/**
 * iPick Bridge - 중단된 기존 자동 실행기
 *
 * 직접 실행은 차단한다. 주문 관리 주체는 크립토아이봇으로 이전한다.
 * 기존 예약·규칙 파일은 삭제하지 않으며, 이관 완료 전까지 자동 처리되지 않는다.
 *
 * 안전 원칙
 *   - 주문 결과가 불명확하면(타임아웃·5xx·응답 해석 실패) 다시 보내지 않고 거래소 주문 상태를 먼저 확인한다.
 *   - 확인되지 않은 주문은 3회 조회 후 사람이 볼 수 있게 error 로 멈춘다.
 *   - 시장가 매도는 코인 수량 기준이다. 원화 금액으로 수량을 추측하지 않는다.
 *   - 토큰·패스프레이즈·복호화된 키는 로그와 응답에 남기지 않는다.
 */

if (!defined('IPICK_BRIDGE')) {
    define('IPICK_BRIDGE', true);
}
if (!defined('AUTO_TICK_VERSION')) {
    define('AUTO_TICK_VERSION', '1.0.0');
}

require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/upbit.php';
require_once __DIR__ . '/bridge_core.php';

/** ------------------------------------------------
 *  공용 helper
 *  ------------------------------------------------ */

if (!function_exists('auto_tick_iso')) {
    function auto_tick_iso($ts = null)
    {
        $dt = new DateTime('@' . ($ts === null ? time() : (int) $ts));
        $dt->setTimezone(new DateTimeZone('Asia/Seoul'));
        return $dt->format('c');
    }
}

if (!function_exists('auto_tick_parse_time')) {
    /**
     * ISO8601 / 'YYYY-MM-DD HH:MM(:SS)' / 유닉스 초·밀리초 값을 유닉스 초로 바꾼다.
     * 해석할 수 없으면 false.
     */
    function auto_tick_parse_time($value)
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            $n = (int) $value;
            return $n > 1000000000000 ? (int) round($n / 1000) : $n;
        }
        if (!is_string($value)) {
            return false;
        }
        $text = trim($value);
        if ($text === '') {
            return null;
        }
        if (preg_match('/^\d{10,13}$/', $text)) {
            $n = (int) $text;
            return $n > 1000000000000 ? (int) round($n / 1000) : $n;
        }
        $ts = strtotime($text);
        return $ts === false ? false : $ts;
    }
}

if (!function_exists('auto_tick_read_json')) {
    function auto_tick_read_json($path)
    {
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }
}

if (!function_exists('auto_tick_write_json')) {
    /** 같은 디렉터리에 임시 파일을 쓰고 rename 으로 교체한다(중간에 깨진 JSON 이 남지 않게). */
    function auto_tick_write_json($path, $data)
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            // 한글 라벨에 깨진 바이트가 있어도 저장 자체는 실패하지 않게 한다.
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        if ($json === false) {
            return false;
        }
        $tmp = $path . '.tmp-' . getmypid();
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0640);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }
}

if (!function_exists('mb_substr_compat')) {
    /** mbstring 없이도 동작하는 UTF-8 안전 자르기(깨진 바이트는 버린다). */
    function mb_substr_compat($text, $start, $length)
    {
        $text = (string) $text;
        if (function_exists('mb_substr')) {
            return mb_substr($text, $start, $length, 'UTF-8');
        }
        if (function_exists('iconv_substr')) {
            $cut = @iconv_substr($text, $start, $length, 'UTF-8');
            if ($cut !== false) {
                return $cut;
            }
        }
        $cut = substr($text, $start, $length);
        // 잘린 끝의 불완전한 UTF-8 바이트만 제거한다(정상 한글의 끝 바이트는 남긴다).
        while ($cut !== '' && !preg_match('//u', $cut)) {
            $cut = substr($cut, 0, -1);
        }
        return $cut;
    }
}

if (!function_exists('auto_tick_volume_str')) {
    function auto_tick_volume_str($volume)
    {
        $text = rtrim(rtrim(number_format((float) $volume, 8, '.', ''), '0'), '.');
        return $text === '' ? '0' : $text;
    }
}

if (!function_exists('auto_tick_price_str')) {
    /** KRW 마켓 호가 단위가 정수이므로 소수점이 없으면 정수 문자열로 보낸다. */
    function auto_tick_price_str($price)
    {
        $value = (float) $price;
        if (abs($value - round($value)) < 0.0000001) {
            return (string) (int) round($value);
        }
        return rtrim(rtrim(number_format($value, 8, '.', ''), '0'), '.');
    }
}

/** ------------------------------------------------
 *  자동 실행 엔진
 *  ------------------------------------------------ */

if (!class_exists('AutoTickEngine')) {
    class AutoTickEngine
    {
        const TERMINAL = ['filled', 'cancelled', 'expired'];

        private $root;
        private $config;
        private $secret;
        private $client;
        private $options;

        private $items = [];
        private $ledgerDirty = false;
        private $ledgerLoadedAt = null;

        private $counts = [
            'checked' => 0,
            'expired' => 0,
            'cancelled' => 0,
            'placed' => 0,
            'filled' => 0,
            'reconciled' => 0,
            'rules_checked' => 0,
            'rule_sold' => 0,
            'errors' => 0,
        ];
        private $errors = [];
        private $notes = [];
        private $ruleState = [];

        private $tickerCache = [];
        private $apiCalls = 0;
        private $maxApiCalls = 60;
        private $ordersPlaced = 0;
        private $cancelsIssued = 0;
        private $maxOrders = 8;
        private $maxCancels = 10;
        private $deadline = 0;

        public function __construct($root, $config, $secret, $client, $options = [])
        {
            $this->root = rtrim($root, '/\\');
            $this->config = is_array($config) ? $config : [];
            $this->secret = is_array($secret) ? $secret : [];
            $this->client = $client;
            $this->options = $options;
            if (!empty($this->secret['max_orders_per_run'])) {
                $this->maxOrders = max(1, min(20, (int) $this->secret['max_orders_per_run']));
            }
            if (!empty($this->secret['max_cancels_per_run'])) {
                $this->maxCancels = max(1, min(30, (int) $this->secret['max_cancels_per_run']));
            }
            $budget = isset($this->options['deadline_seconds']) ? (float) $this->options['deadline_seconds'] : 40.0;
            $this->deadline = microtime(true) + max(5.0, $budget);
        }

        /** @return array 실행 요약(= data/auto_state.json 에 기록되는 내용) */
        public function run()
        {
            $started = microtime(true);
            $this->loadLedger();
            $state = $this->loadState();
            $this->ruleState = isset($state['rules']) && is_array($state['rules']) ? $state['rules'] : [];

            // 1) 만료·체결 확인 (위험을 먼저 줄인다)
            foreach ($this->items as $uuid => $item) {
                if ($this->outOfBudget()) {
                    $this->note('시간 예산 초과: 남은 항목은 다음 실행에서 처리');
                    break;
                }
                $status = $item['status'] ?? 'pending';
                if ($status === 'placed') {
                    $this->counts['checked']++;
                    $this->guard($uuid, 'expiry', function () use ($uuid) {
                        $this->checkPlaced($uuid);
                    });
                }
            }

            // 2) 결과가 불명확한 주문 확인
            foreach ($this->items as $uuid => $item) {
                if ($this->outOfBudget()) {
                    break;
                }
                if (($item['status'] ?? '') !== 'unknown') {
                    continue;
                }
                $this->counts['checked']++;
                $this->guard($uuid, 'reconcile', function () use ($uuid) {
                    $this->reconcileUnknown($uuid);
                });
            }

            // 3) 조건 충족·즉시 주문
            foreach ($this->items as $uuid => $item) {
                if ($this->outOfBudget()) {
                    break;
                }
                if (($item['status'] ?? '') !== 'pending') {
                    continue;
                }
                $this->counts['checked']++;
                $this->guard($uuid, 'place', function () use ($uuid) {
                    $this->processPending($uuid);
                });
            }

            // 4) 익절/손절 규칙 (파일이 없거나 비어 있으면 아무것도 하지 않는다)
            if (!$this->outOfBudget()) {
                try {
                    $this->evaluateRules();
                } catch (Throwable $e) {
                    $this->error('rules', '규칙 처리 예외: ' . $e->getMessage());
                }
            }

            // 저장
            if ($this->ledgerDirty) {
                $this->saveLedger();
            }
            $summary = $this->buildState($started, $state);
            $this->saveState($summary);
            $this->logLine($summary);
            return $summary;
        }

        /** --------------------------------------------
         *  대장(reserved.json)
         *  -------------------------------------------- */

        private function ledgerPath()
        {
            return $this->root . '/data/reserved.json';
        }

        private function loadLedger()
        {
            $raw = auto_tick_read_json($this->ledgerPath());
            $items = [];
            if ($raw !== null) {
                $list = null;
                if (isset($raw['items']) && is_array($raw['items'])) {
                    $list = $raw['items'];
                } elseif (array_keys($raw) === range(0, count($raw) - 1)) {
                    $list = $raw;                      // 항목 배열
                } else {
                    $list = $raw;                      // {uuid: 항목} 형태(구버전/미니앱 표시용)
                }
                foreach ($list as $key => $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $uuid = isset($entry['uuid']) && $entry['uuid'] !== '' ? (string) $entry['uuid'] : (is_string($key) ? $key : '');
                    $uuid = preg_replace('/[^A-Za-z0-9._-]/', '', $uuid);
                    if ($uuid === '') {
                        continue;
                    }
                    $items[$uuid] = $this->normalizeItem($entry, $uuid);
                }
            }
            $this->items = $items;
            $this->ledgerLoadedAt = time();
        }

        private function normalizeItem($entry, $uuid)
        {
            $item = [
                'uuid' => $uuid,
                'market' => strtoupper(trim((string) ($entry['market'] ?? $entry['symbol'] ?? ''))),
                'side' => strtolower(trim((string) ($entry['side'] ?? 'buy'))),
                'type' => strtolower(trim((string) ($entry['type'] ?? $entry['ord_type'] ?? 'limit'))),
                'price' => isset($entry['price']) && is_numeric($entry['price']) ? (float) $entry['price'] : null,
                'volume' => isset($entry['volume']) && is_numeric($entry['volume']) ? (float) $entry['volume'] : null,
                'amount' => isset($entry['amount']) && is_numeric($entry['amount']) ? (float) $entry['amount'] : null,
                'label' => isset($entry['label']) ? mb_substr_compat((string) $entry['label'], 0, 60) : '',
                'condition' => trim((string) ($entry['condition'] ?? '')),
                'condition_price' => isset($entry['condition_price']) && is_numeric($entry['condition_price']) ? (float) $entry['condition_price'] : null,
                'created_at' => isset($entry['created_at']) ? (string) $entry['created_at'] : auto_tick_iso(),
                'cancel_at' => isset($entry['cancel_at']) && $entry['cancel_at'] !== '' ? (string) $entry['cancel_at'] : null,
                'status' => strtolower(trim((string) ($entry['status'] ?? 'pending'))),
                'order_uuid' => isset($entry['order_uuid']) && $entry['order_uuid'] !== '' ? (string) $entry['order_uuid'] : null,
                'identifier' => isset($entry['identifier']) && $entry['identifier'] !== '' ? (string) $entry['identifier'] : 'auto-' . $uuid,
                'attempts' => isset($entry['attempts']) ? (int) $entry['attempts'] : 0,
                'retryable' => !empty($entry['retryable']),
                'next_attempt_at' => isset($entry['next_attempt_at']) ? (string) $entry['next_attempt_at'] : null,
                'last_check' => isset($entry['last_check']) ? (string) $entry['last_check'] : null,
                'placed_at' => isset($entry['placed_at']) ? (string) $entry['placed_at'] : null,
                'closed_at' => isset($entry['closed_at']) ? (string) $entry['closed_at'] : null,
                'executed_volume' => isset($entry['executed_volume']) && is_numeric($entry['executed_volume']) ? (float) $entry['executed_volume'] : null,
                'avg_fill_price' => isset($entry['avg_fill_price']) && is_numeric($entry['avg_fill_price']) ? (float) $entry['avg_fill_price'] : null,
                'error' => isset($entry['error']) ? (string) $entry['error'] : null,
                'needs_attention' => !empty($entry['needs_attention']),
                'history' => isset($entry['history']) && is_array($entry['history']) ? array_slice($entry['history'], -4) : [],
                'last_result' => isset($entry['last_result']) && is_array($entry['last_result']) ? $entry['last_result'] : null,
            ];
            return $item;
        }

        private function saveLedger()
        {
            $items = [];
            foreach ($this->items as $item) {
                $items[] = $item;
            }
            $payload = [
                'version' => 1,
                'updated_at' => auto_tick_iso(),
                'items' => $items,
            ];
            if (!auto_tick_write_json($this->ledgerPath(), $payload)) {
                $this->error('ledger', '대장 저장 실패: data/reserved.json 쓰기 권한 확인');
            }
            $this->ledgerDirty = false;
        }

        private function touchItem($uuid, $changes = [])
        {
            if (!isset($this->items[$uuid])) {
                return;
            }
            foreach ($changes as $key => $value) {
                $this->items[$uuid][$key] = $value;
            }
            $this->items[$uuid]['last_check'] = auto_tick_iso();
            $this->ledgerDirty = true;
        }

        private function recordEvent($uuid, $event, $note = null)
        {
            if (!isset($this->items[$uuid])) {
                return;
            }
            $history = $this->items[$uuid]['history'];
            $history[] = ['at' => auto_tick_iso(), 'event' => $event, 'note' => $note];
            $this->items[$uuid]['history'] = array_slice($history, -4);
        }

        /** --------------------------------------------
         *  상태(auto_state.json)
         *  -------------------------------------------- */

        private function statePath()
        {
            return $this->root . '/data/auto_state.json';
        }

        private function loadState()
        {
            $state = auto_tick_read_json($this->statePath());
            return is_array($state) ? $state : [];
        }

        private function buildState($started, $previous)
        {
            $history = isset($previous['history']) && is_array($previous['history']) ? $previous['history'] : [];
            $statusCounts = ['pending' => 0, 'placed' => 0, 'unknown' => 0, 'error' => 0, 'filled' => 0, 'cancelled' => 0, 'expired' => 0];
            foreach ($this->items as $item) {
                $status = (string) ($item['status'] ?? 'pending');
                if (!isset($statusCounts[$status])) {
                    $statusCounts[$status] = 0;
                }
                $statusCounts[$status]++;
            }
            $ok = $this->counts['errors'] === 0;
            $entry = [
                'at' => auto_tick_iso(),
                'at_ts' => time(),
                'trigger' => (string) ($this->options['trigger'] ?? 'unknown'),
                'ok' => $ok,
                'counts' => $this->counts,
            ];
            $history[] = $entry;
            $history = array_slice($history, -30);

            $lastError = null;
            if (count($this->errors) > 0) {
                $lastError = $this->errors[count($this->errors) - 1]['message'];
            }

            return [
                'version' => 1,
                'last_run' => auto_tick_iso(),
                'last_run_ts' => time(),
                'last_trigger' => (string) ($this->options['trigger'] ?? 'unknown'),
                'ok' => $ok,
                'dry_run' => !empty($this->options['dry_run']),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'counts' => $this->counts,
                'items' => $statusCounts,
                'pending_attention' => array_values(array_map(function ($item) {
                    return [
                        'uuid' => $item['uuid'],
                        'market' => $item['market'],
                        'status' => $item['status'],
                        'error' => $item['error'],
                    ];
                }, array_filter($this->items, function ($item) {
                    return !empty($item['needs_attention']) || ($item['status'] ?? '') === 'error';
                }))),
                'errors' => array_slice($this->errors, -5),
                'last_error' => $lastError,
                'notes' => array_slice($this->notes, -8),
                'rules' => $this->ruleState,
                'history' => $history,
            ];
        }

        private function saveState($summary)
        {
            if (!auto_tick_write_json($this->statePath(), $summary)) {
                error_log('[Bridge AutoTick] data/auto_state.json 저장 실패');
            }
        }

        private function logLine($summary)
        {
            $path = $this->root . '/data/auto_tick.log';
            if (is_file($path) && filesize($path) > 512000) {
                @rename($path, $path . '.1');
            }
            $line = sprintf(
                "[%s] trigger=%s ok=%s duration=%dms checked=%d expired=%d placed=%d filled=%d errors=%d%s\n",
                auto_tick_iso(),
                (string) ($summary['last_trigger'] ?? ''),
                $summary['ok'] ? 'true' : 'false',
                (int) ($summary['duration_ms'] ?? 0),
                (int) ($summary['counts']['checked'] ?? 0),
                (int) ($summary['counts']['expired'] ?? 0),
                (int) ($summary['counts']['placed'] ?? 0),
                (int) ($summary['counts']['filled'] ?? 0),
                (int) ($summary['counts']['errors'] ?? 0),
                $summary['last_error'] ? ' last_error=' . str_replace(["\r", "\n"], ' ', $summary['last_error']) : ''
            );
            @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
            @chmod($path, 0640);
        }

        /** --------------------------------------------
         *  기록 도우미
         *  -------------------------------------------- */

        private function note($message)
        {
            $this->notes[] = $message;
        }

        private function error($uuid, $message)
        {
            $message = str_replace(["\r", "\n"], ' ', (string) $message);
            $this->counts['errors']++;
            $this->errors[] = ['at' => auto_tick_iso(), 'uuid' => $uuid, 'message' => $message];
            if ($uuid !== 'rules' && $uuid !== 'ledger' && isset($this->items[$uuid])) {
                $this->items[$uuid]['error'] = $message;
                $this->ledgerDirty = true;
            }
        }

        private function guard($uuid, $stage, $fn)
        {
            try {
                $fn();
            } catch (Throwable $e) {
                $this->error($uuid, $stage . ' 예외: ' . $e->getMessage());
            }
        }

        private function outOfBudget()
        {
            if (microtime(true) > $this->deadline) {
                return true;
            }
            return $this->apiCalls >= $this->maxApiCalls;
        }

        private function apiTick()
        {
            $this->apiCalls++;
            usleep(120000); // 거래소 주문 API 초당 제한을 피한다
        }

        /** --------------------------------------------
         *  거래소 호출
         *  -------------------------------------------- */

        private function callTicker($market)
        {
            if (isset($this->tickerCache[$market])) {
                return $this->tickerCache[$market];
            }
            if (!$this->client) {
                return null;
            }
            $this->apiTick();
            $res = $this->client->getTicker($market);
            $price = null;
            if (($res['status'] ?? 0) === 200 && is_array($res['data'] ?? null) && isset($res['data'][0]['trade_price'])) {
                $price = (float) $res['data'][0]['trade_price'];
            }
            $this->tickerCache[$market] = $price;
            return $price;
        }

        private function fmtError($res)
        {
            $err = $res['data']['error'] ?? null;
            if (is_array($err)) {
                $name = (string) ($err['name'] ?? '');
                $msg = (string) ($err['message'] ?? '');
                $text = trim($name . ' ' . $msg);
                return $text !== '' ? $text : '거래소 오류';
            }
            if (is_string($err) && $err !== '') {
                return $err;
            }
            return '거래소 오류 (HTTP ' . (int) ($res['status'] ?? 0) . ')';
        }

        /** 결과가 확정되지 않았는가 (재전송 금지 대상) */
        private function isAmbiguous($res)
        {
            $status = (int) ($res['status'] ?? 0);
            if ($status === 0) {
                return true; // cURL 실패/타임아웃
            }
            if ($status === 408 || $status === 429 || $status === 418) {
                return ($status === 408);
            }
            return $status >= 500;
        }

        /** --------------------------------------------
         *  주문 상태 확인·취소
         *  -------------------------------------------- */

        private function checkPlaced($uuid)
        {
            $item = $this->items[$uuid];
            $orderUuid = (string) ($item['order_uuid'] ?? '');
            if ($orderUuid === '') {
                $this->touchItem($uuid, ['status' => 'unknown', 'needs_attention' => false]);
                return;
            }

            $this->apiTick();
            $res = $this->client->getOrder($orderUuid);
            $status = (int) ($res['status'] ?? 0);
            if ($status !== 200 || !is_array($res['data'] ?? null) || isset($res['data']['error'])) {
                if ($status === 404) {
                    $this->error($uuid, '거래소에서 주문을 찾을 수 없음: ' . $orderUuid);
                    $this->touchItem($uuid, ['status' => 'error', 'needs_attention' => true]);
                    return;
                }
                $this->error($uuid, '주문 상태 조회 실패: ' . $this->fmtError($res));
                return;
            }

            $order = $res['data'];
            $state = (string) ($order['state'] ?? '');
            $executed = isset($order['executed_volume']) && is_numeric($order['executed_volume']) ? (float) $order['executed_volume'] : null;

            if ($state === 'done') {
                $this->counts['filled']++;
                $this->recordEvent($uuid, 'filled', '체결 수량 ' . auto_tick_volume_str($executed ?? 0));
                $this->touchItem($uuid, [
                    'status' => 'filled',
                    'closed_at' => auto_tick_iso(),
                    'executed_volume' => $executed,
                    'needs_attention' => false,
                    'error' => null,
                ]);
                return;
            }
            if ($state === 'cancel' || $state === 'canceled') {
                $this->recordEvent($uuid, 'cancelled', '거래소에서 이미 취소됨');
                $this->counts['cancelled']++;
                $this->touchItem($uuid, [
                    'status' => 'cancelled',
                    'closed_at' => auto_tick_iso(),
                    'executed_volume' => $executed,
                    'needs_attention' => false,
                    'error' => null,
                ]);
                return;
            }

            // 아직 살아 있음 → 유효시간 확인
            $cancelAt = auto_tick_parse_time($item['cancel_at'] ?? null);
            if ($cancelAt !== false && $cancelAt !== null && $cancelAt <= time()) {
                $this->cancelItem($uuid);
            }
        }

        private function cancelItem($uuid)
        {
            if ($this->cancelsIssued >= $this->maxCancels) {
                $this->note('이번 실행 취소 한도 도달: 남은 취소는 다음 실행');
                return;
            }
            $item = $this->items[$uuid];
            $orderUuid = (string) ($item['order_uuid'] ?? '');
            if ($orderUuid === '') {
                $this->touchItem($uuid, ['status' => 'expired', 'closed_at' => auto_tick_iso()]);
                return;
            }
            if (!empty($this->options['dry_run'])) {
                $this->note('모의 실행: 주문 취소 예정 ' . $orderUuid . ' (' . ($item['market'] ?? '') . ')');
                return;
            }

            $this->cancelsIssued++;
            $this->apiTick();
            $res = $this->client->cancelOrder($orderUuid);
            $status = (int) ($res['status'] ?? 0);
            $ok = in_array($status, [200, 201], true) || !empty($res['alreadyCancelled']);

            if (!$ok) {
                if ($this->isAmbiguous($res)) {
                    // 취소가 되었는지 알 수 없다 → 다음 실행에서 주문 상태로 확인한다
                    $this->error($uuid, '취소 결과 불명확: ' . $this->fmtError($res));
                    $this->touchItem($uuid, ['last_result' => ['action' => 'cancel', 'ok' => null, 'at' => auto_tick_iso()]]);
                    return;
                }
                $this->error($uuid, '취소 실패: ' . $this->fmtError($res));
                return;
            }

            // 취소 후 실제 상태를 확인한다 (그 사이 체결되었을 수 있다)
            $this->apiTick();
            $check = $this->client->getOrder($orderUuid);
            $state = (string) ($check['data']['state'] ?? '');
            if (($check['status'] ?? 0) === 200 && $state === 'done') {
                $this->counts['filled']++;
                $this->recordEvent($uuid, 'filled', '취소 직전 체결');
                $this->touchItem($uuid, ['status' => 'filled', 'closed_at' => auto_tick_iso(), 'needs_attention' => false, 'error' => null]);
                return;
            }
            $this->counts['expired']++;
            $this->counts['cancelled']++;
            $this->recordEvent($uuid, 'expired', '유효시간 만료로 취소');
            $this->touchItem($uuid, [
                'status' => 'expired',
                'closed_at' => auto_tick_iso(),
                'executed_volume' => isset($check['data']['executed_volume']) && is_numeric($check['data']['executed_volume']) ? (float) $check['data']['executed_volume'] : null,
                'needs_attention' => false,
                'error' => null,
            ]);
        }

        /** --------------------------------------------
         *  주문 내기
         *  -------------------------------------------- */

        private function processPending($uuid)
        {
            $item = $this->items[$uuid];
            $cancelAt = auto_tick_parse_time($item['cancel_at'] ?? null);
            if ($cancelAt === false) {
                $this->error($uuid, 'cancel_at 형식 오류: ' . (string) $item['cancel_at']);
                $this->touchItem($uuid, ['status' => 'error', 'needs_attention' => true]);
                return;
            }
            if ($cancelAt !== null && $cancelAt <= time()) {
                $this->recordEvent($uuid, 'expired', '주문 전에 유효시간 경과');
                $this->counts['expired']++;
                $this->touchItem($uuid, ['status' => 'expired', 'closed_at' => auto_tick_iso(), 'needs_attention' => false]);
                return;
            }

            $condition = (string) ($item['condition'] ?? '');
            if ($condition !== '') {
                $threshold = $this->conditionThreshold($item);
                if ($threshold === null) {
                    $this->error($uuid, '조건 가격이 없습니다 (condition_price 필요)');
                    $this->touchItem($uuid, ['status' => 'error', 'needs_attention' => true]);
                    return;
                }
                $price = $this->callTicker($item['market']);
                if ($price === null) {
                    $this->error($uuid, '시세 조회 실패: ' . $item['market']);
                    return;
                }
                $met = ($condition === 'price_at_or_below' && $price <= $threshold)
                    || ($condition === 'price_at_or_above' && $price >= $threshold);
                if (!$met) {
                    $this->touchItem($uuid, ['error' => null]);
                    return;
                }
                $this->note($item['market'] . ' 조건 충족: 현재 ' . $price . ' / 기준 ' . $threshold);
            }

            // 재시도 대기 중이면 아직 보내지 않는다
            $nextAt = auto_tick_parse_time($item['next_attempt_at'] ?? null);
            if ($nextAt !== false && $nextAt !== null && $nextAt > time()) {
                return;
            }
            if ($this->ordersPlaced >= $this->maxOrders) {
                $this->note('이번 실행 주문 한도 도달: 남은 주문은 다음 실행');
                return;
            }

            $this->placeItem($uuid);
        }

        private function conditionThreshold($item)
        {
            if (isset($item['condition_price']) && $item['condition_price'] !== null && $item['condition_price'] > 0) {
                return (float) $item['condition_price'];
            }
            // 지정가 매수는 주문 가격이 곧 기준가가 된다. 시장가 주문에 조건만 있으면 기준가를 알 수 없다.
            if ($item['type'] === 'limit' && isset($item['price']) && $item['price'] !== null && $item['price'] > 0) {
                return (float) $item['price'];
            }
            return null;
        }

        private function buildOrderParams($item, $identifier)
        {
            $side = $item['side'] === 'sell' ? 'sell' : 'buy';
            $type = $item['type'] === 'market' ? 'market' : 'limit';
            $params = [
                'market' => $item['market'],
                'side' => $side === 'buy' ? 'bid' : 'ask',
                'ord_type' => $type === 'market' ? ($side === 'buy' ? 'price' : 'market') : 'limit',
                'identifier' => $identifier,
            ];
            if ($type === 'limit') {
                $params['price'] = auto_tick_price_str($item['price']);
                $params['volume'] = auto_tick_volume_str($item['volume']);
            } elseif ($side === 'buy') {
                // 시장가 매수는 원화 금액
                $amount = $item['amount'] ?? $item['price'];
                $params['price'] = auto_tick_price_str($amount);
            } else {
                // 시장가 매도는 코인 수량 (원화 금액으로 수량을 추측하지 않는다)
                $params['volume'] = auto_tick_volume_str($item['volume']);
            }
            return $params;
        }

        private function placeItem($uuid)
        {
            $item = $this->items[$uuid];
            $attempts = (int) ($item['attempts'] ?? 0);
            // 업비트는 성공·실패와 무관하게 같은 identifier 재사용을 거부한다.
            // 첫 시도만 기본값을 쓰고, 재시도는 새 identifier 를 만든다.
            $identifier = $attempts > 0
                ? 'auto-' . $uuid . '-r' . $attempts
                : (string) ($item['identifier'] ?? ('auto-' . $uuid));

            $problem = $this->orderProblem($item);
            if ($problem !== null) {
                $this->error($uuid, $problem);
                $this->touchItem($uuid, ['status' => 'error', 'needs_attention' => true]);
                return;
            }

            if (!empty($this->options['dry_run'])) {
                $this->note('모의 실행: 주문 예정 ' . $item['market'] . ' ' . $item['side'] . ' ' . $item['type']);
                return;
            }

            $params = $this->buildOrderParams($item, $identifier);
            $this->ordersPlaced++;
            $this->apiTick();
            $res = $this->client->placeOrder($params);
            $status = (int) ($res['status'] ?? 0);

            if (in_array($status, [200, 201], true) && !empty($res['data']['uuid'])) {
                $order = $res['data'];
                $state = (string) ($order['state'] ?? '');
                $executed = isset($order['executed_volume']) && is_numeric($order['executed_volume']) ? (float) $order['executed_volume'] : null;
                if ($state === 'done') {
                    $this->counts['placed']++;
                    $this->counts['filled']++;
                    $this->recordEvent($uuid, 'filled', '주문 즉시 체결');
                    $this->touchItem($uuid, [
                        'status' => 'filled',
                        'order_uuid' => (string) $order['uuid'],
                        'identifier' => $identifier,
                        'placed_at' => auto_tick_iso(),
                        'closed_at' => auto_tick_iso(),
                        'executed_volume' => $executed,
                        'needs_attention' => false,
                        'error' => null,
                        'attempts' => 0,
                    ]);
                    return;
                }
                $this->counts['placed']++;
                $this->recordEvent($uuid, 'placed', '주문 접수 ' . (string) $order['uuid']);
                $this->touchItem($uuid, [
                    'status' => 'placed',
                    'order_uuid' => (string) $order['uuid'],
                    'identifier' => $identifier,
                    'placed_at' => auto_tick_iso(),
                    'needs_attention' => false,
                    'error' => null,
                    'attempts' => 0,
                ]);
                return;
            }

            if ($this->isAmbiguous($res)) {
                // 접수되었는지 알 수 없다 → 다시 보내지 않고 다음 실행에서 조회한다
                $this->error($uuid, '주문 결과 불명확(재전송 안 함): ' . $this->fmtError($res));
                $this->recordEvent($uuid, 'unknown', '결과 불명확, 주문 상태 조회 필요');
                $this->touchItem($uuid, [
                    'status' => 'unknown',
                    'identifier' => $identifier,
                    'attempts' => $attempts + 1,
                    'last_result' => ['action' => 'order', 'ok' => null, 'at' => auto_tick_iso(), 'status' => $status],
                    'needs_attention' => false,
                ]);
                return;
            }

            // 확정 실패 → 오류로 남긴다. 일시적 오류만 재시도를 허용한다.
            $retryable = in_array($status, [429, 418, 409], true);
            $attempts = $attempts + 1;
            $next = $retryable && $attempts < 3 ? auto_tick_iso(time() + 120 * $attempts) : null;
            $this->error($uuid, '주문 실패: ' . $this->fmtError($res));
            $this->recordEvent($uuid, 'error', $this->fmtError($res));
            $this->touchItem($uuid, [
                'status' => $retryable && $attempts < 3 ? 'pending' : 'error',
                'retryable' => $retryable,
                'attempts' => $attempts,
                'next_attempt_at' => $next,
                'needs_attention' => !($retryable && $attempts < 3),
                'last_result' => ['action' => 'order', 'ok' => false, 'at' => auto_tick_iso(), 'status' => $status],
            ]);
        }

        private function orderProblem($item)
        {
            if (!preg_match('/^KRW-[A-Z0-9]{2,20}$/', (string) $item['market'])) {
                return '시장 코드 오류: ' . (string) $item['market'];
            }
            if (!in_array($item['side'], ['buy', 'sell'], true)) {
                return 'side 오류: ' . (string) $item['side'];
            }
            if (!in_array($item['type'], ['limit', 'market'], true)) {
                return 'type 오류: ' . (string) $item['type'];
            }
            if ($item['type'] === 'limit') {
                if (!$item['price'] || $item['price'] <= 0) {
                    return '지정가 주문에 price 가 없습니다';
                }
                if (!$item['volume'] || $item['volume'] <= 0) {
                    return '지정가 주문에 volume(코인 수량) 이 없습니다';
                }
            } elseif ($item['side'] === 'buy') {
                $amount = $item['amount'] ?? $item['price'];
                if (!$amount || $amount <= 0) {
                    return '시장가 매수에 원화 금액(amount 또는 price) 이 없습니다';
                }
            } elseif (!$item['volume'] || $item['volume'] <= 0) {
                return '시장가 매도에 volume(코인 수량) 이 없습니다';
            }
            return null;
        }

        /** --------------------------------------------
         *  불명확한 주문 확인 (재전송 금지)
         *  -------------------------------------------- */

        private function reconcileUnknown($uuid)
        {
            $item = $this->items[$uuid];
            $identifier = (string) ($item['identifier'] ?? '');
            $found = $this->findOrderByIdentifier($identifier, $item['market']);
            $attempts = (int) $item['attempts'] + 1;

            if ($found !== null) {
                $state = (string) ($found['state'] ?? '');
                $orderUuid = (string) ($found['uuid'] ?? '');
                $executed = isset($found['executed_volume']) && is_numeric($found['executed_volume']) ? (float) $found['executed_volume'] : null;
                $this->counts['reconciled']++;
                $this->recordEvent($uuid, 'reconciled', '주문 확인 ' . $orderUuid . ' (state=' . $state . ')');
                if ($state === 'done') {
                    $this->counts['filled']++;
                    $this->touchItem($uuid, [
                        'status' => 'filled',
                        'order_uuid' => $orderUuid,
                        'placed_at' => $item['placed_at'] ?: auto_tick_iso(),
                        'closed_at' => auto_tick_iso(),
                        'executed_volume' => $executed,
                        'attempts' => 0,
                        'error' => null,
                        'needs_attention' => false,
                    ]);
                } elseif ($state === 'cancel' || $state === 'canceled') {
                    $this->counts['cancelled']++;
                    $this->touchItem($uuid, [
                        'status' => 'cancelled',
                        'order_uuid' => $orderUuid,
                        'closed_at' => auto_tick_iso(),
                        'attempts' => 0,
                        'error' => null,
                        'needs_attention' => false,
                    ]);
                } else {
                    $this->touchItem($uuid, [
                        'status' => 'placed',
                        'order_uuid' => $orderUuid,
                        'placed_at' => $item['placed_at'] ?: auto_tick_iso(),
                        'attempts' => 0,
                        'error' => null,
                        'needs_attention' => false,
                    ]);
                }
                return;
            }

            if ($attempts >= 3) {
                $this->error($uuid, '주문 접수 여부를 확인하지 못했습니다(3회). 거래소에서 직접 확인하세요.');
                $this->touchItem($uuid, [
                    'status' => 'error',
                    'attempts' => $attempts,
                    'needs_attention' => true,
                ]);
                return;
            }
            $this->touchItem($uuid, ['attempts' => $attempts]);
        }

        /** identifier 로 주문을 찾는다. 없으면 null. */
        private function findOrderByIdentifier($identifier, $market)
        {
            if ($identifier === '' || !$this->client) {
                return null;
            }
            if (method_exists($this->client, 'getOrderByIdentifier')) {
                $this->apiTick();
                $res = $this->client->getOrderByIdentifier($identifier);
                $status = (int) ($res['status'] ?? 0);
                if ($status === 200 && is_array($res['data'] ?? null) && !empty($res['data']['uuid'])) {
                    return $res['data'];
                }
                if ($this->isAmbiguous($res)) {
                    return null;
                }
            }

            // 미체결 목록에서 찾는다. 목록 조회가 잘리거나 오류를 0건처럼 보여 주는 경로는 쓰지 않는다.
            $this->apiTick();
            $open = $this->client->getOpenOrders($market);
            if (($open['status'] ?? 0) === 200 && is_array($open['data'] ?? null)) {
                foreach ($open['data'] as $order) {
                    if (isset($order['identifier']) && (string) $order['identifier'] === $identifier) {
                        return $order;
                    }
                }
            }

            // 이미 체결된 시장가 주문은 미체결 목록에 없다 → 최근 체결 목록에서 확인
            $this->apiTick();
            $closed = $this->client->getClosedOrders($market, 50);
            if (($closed['status'] ?? 0) === 200 && is_array($closed['data'] ?? null)) {
                foreach ($closed['data'] as $order) {
                    if (isset($order['identifier']) && (string) $order['identifier'] === $identifier) {
                        return $order;
                    }
                }
            }
            return null;
        }

        /** --------------------------------------------
         *  익절/손절 규칙 (data/auto_rules.json)
         *  -------------------------------------------- */

        private function evaluateRules()
        {
            $path = $this->root . '/data/auto_rules.json';
            $cfg = auto_tick_read_json($path);
            if ($cfg === null) {
                return; // 규칙 파일 없음/비어 있음 → 아무것도 하지 않는다
            }
            $rules = isset($cfg['rules']) ? $cfg['rules'] : $cfg;
            if (!is_array($rules) || count($rules) === 0) {
                return;
            }
            $dryRun = !empty($cfg['dry_run']) || !empty($this->options['dry_run']);
            $balances = null;

            foreach ($rules as $rule) {
                if ($this->outOfBudget()) {
                    $this->note('시간 예산 초과: 남은 규칙은 다음 실행');
                    return;
                }
                if (!is_array($rule) || empty($rule['enabled'])) {
                    continue;
                }
                $this->counts['rules_checked']++;
                $market = strtoupper(trim((string) ($rule['market'] ?? '')));
                $ruleId = trim((string) ($rule['id'] ?? ''));
                if ($ruleId === '') {
                    $ruleId = 'rule-' . substr(md5($market . '|' . json_encode($rule)), 0, 10);
                }
                if (!preg_match('/^KRW-[A-Z0-9]{2,20}$/', $market)) {
                    $this->error('rules', $ruleId . ' 시장 코드 오류: ' . $market);
                    continue;
                }
                $currency = substr($market, 4);
                $state = isset($this->ruleState[$ruleId]) && is_array($this->ruleState[$ruleId]) ? $this->ruleState[$ruleId] : [];

                // 이전 실행에서 결과가 불명확했던 매도 확인
                if (!empty($state['pending']) && is_array($state['pending'])) {
                    $pending = $state['pending'];
                    $found = $this->findOrderByIdentifier((string) ($pending['identifier'] ?? ''), $market);
                    if ($found !== null) {
                        $this->ruleState[$ruleId] = [
                            'last_fired_at' => auto_tick_iso(),
                            'last_reason' => (string) ($pending['reason'] ?? ''),
                            'order_uuid' => (string) ($found['uuid'] ?? ''),
                            'price' => $pending['price'] ?? null,
                            'volume' => $pending['volume'] ?? null,
                        ];
                        $this->counts['rule_sold']++;
                        $this->note($ruleId . ' 매도 확인: ' . (string) ($found['uuid'] ?? ''));
                    } else {
                        $pending['attempts'] = (int) ($pending['attempts'] ?? 0) + 1;
                        if ($pending['attempts'] >= 3) {
                            $this->error('rules', $ruleId . ' 매도 접수 여부를 확인하지 못했습니다. 거래소에서 직접 확인하세요.');
                            $state['pending'] = null;
                            $state['needs_attention'] = true;
                            $this->ruleState[$ruleId] = $state;
                        } else {
                            $state['pending'] = $pending;
                            $this->ruleState[$ruleId] = $state;
                        }
                    }
                    continue;
                }

                $cooldown = isset($rule['cooldown_seconds']) ? max(60, (int) $rule['cooldown_seconds']) : 3600;
                $lastFired = auto_tick_parse_time($state['last_fired_at'] ?? null);
                if ($lastFired !== false && $lastFired !== null && (time() - $lastFired) < $cooldown) {
                    continue;
                }

                if ($balances === null) {
                    $this->apiTick();
                    $res = $this->client->getBalances();
                    if (($res['status'] ?? 0) !== 200 || !is_array($res['data'] ?? null) || isset($res['data']['error'])) {
                        $this->error('rules', '잔고 조회 실패: ' . $this->fmtError($res));
                        return;
                    }
                    $balances = [];
                    foreach ($res['data'] as $account) {
                        if (!isset($account['currency'])) {
                            continue;
                        }
                        $balances[(string) $account['currency']] = [
                            'available' => (float) ($account['balance'] ?? 0),
                            'locked' => (float) ($account['locked'] ?? 0),
                            'avg' => (float) ($account['avg_buy_price'] ?? 0),
                        ];
                    }
                }
                if (empty($balances[$currency])) {
                    continue;
                }
                $holding = $balances[$currency];
                $available = (float) $holding['available'];
                $avg = (float) $holding['avg'];
                if ($available <= 0 || $avg <= 0) {
                    if ($available <= 0 && $holding['locked'] > 0) {
                        $this->note($ruleId . ' 보유 수량이 주문에 잠겨 있어 이번 실행은 건너뜀');
                    }
                    continue;
                }

                $price = $this->callTicker($market);
                if ($price === null || $price <= 0) {
                    $this->error('rules', $ruleId . ' 시세 조회 실패: ' . $market);
                    continue;
                }

                $pnlPercent = ($price / $avg - 1) * 100;
                $takeProfit = isset($rule['take_profit_percent']) && is_numeric($rule['take_profit_percent']) ? (float) $rule['take_profit_percent'] : null;
                $stopLoss = isset($rule['stop_loss_percent']) && is_numeric($rule['stop_loss_percent']) ? (float) $rule['stop_loss_percent'] : null;

                $reason = null;
                if ($takeProfit !== null && $takeProfit > 0 && $pnlPercent >= $takeProfit) {
                    $reason = 'take_profit';
                } elseif ($stopLoss !== null && $stopLoss > 0 && $pnlPercent <= -$stopLoss) {
                    $reason = 'stop_loss';
                }
                if ($reason === null) {
                    continue;
                }

                // 매도 수량은 코인 수량 기준. 규칙에 수량이 없으면 보유 중 미잠금 수량 전부.
                $volume = isset($rule['volume']) && is_numeric($rule['volume']) && (float) $rule['volume'] > 0
                    ? (float) $rule['volume']
                    : $available;
                $volume = min($volume, $available);
                $volume = floor($volume * 100000000) / 100000000;
                if ($volume <= 0) {
                    continue;
                }
                $notional = $volume * $price;
                if ($notional < 5000) {
                    $this->note($ruleId . ' 매도 금액이 최소 주문 금액(5,000원)보다 작아 건너뜀');
                    continue;
                }
                $maxKrw = isset($rule['max_order_krw']) && is_numeric($rule['max_order_krw']) ? (float) $rule['max_order_krw'] : 0;
                if ($maxKrw > 0 && $notional > $maxKrw) {
                    $this->error('rules', $ruleId . ' 매도 금액 ' . (int) round($notional) . '원이 max_order_krw(' . (int) round($maxKrw) . '원)를 넘어 실행하지 않음');
                    continue;
                }

                $detail = sprintf('%s %s: 현재가 %s, 평단 %s, 손익 %+.2f%%', $market, $reason, auto_tick_price_str($price), auto_tick_price_str($avg), $pnlPercent);
                if ($dryRun) {
                    $this->note('모의 실행: ' . $detail . ' → ' . auto_tick_volume_str($volume) . ' 매도 예정');
                    continue;
                }
                if ($this->ordersPlaced >= $this->maxOrders) {
                    $this->note('이번 실행 주문 한도 도달: 남은 규칙은 다음 실행');
                    return;
                }

                $identifier = 'ar-' . substr(preg_replace('/[^A-Za-z0-9]/', '', $ruleId), 0, 20) . '-' . time();
                $this->ordersPlaced++;
                $this->apiTick();
                $res = $this->client->placeOrder([
                    'market' => $market,
                    'side' => 'ask',
                    'ord_type' => 'market',
                    'volume' => auto_tick_volume_str($volume),
                    'identifier' => $identifier,
                ]);
                $status = (int) ($res['status'] ?? 0);
                if (in_array($status, [200, 201], true) && !empty($res['data']['uuid'])) {
                    $this->counts['rule_sold']++;
                    $this->ruleState[$ruleId] = [
                        'last_fired_at' => auto_tick_iso(),
                        'last_reason' => $reason,
                        'order_uuid' => (string) $res['data']['uuid'],
                        'price' => $price,
                        'volume' => $volume,
                    ];
                    $this->note($detail . ' → ' . auto_tick_volume_str($volume) . ' 시장가 매도');
                    continue;
                }
                if ($this->isAmbiguous($res)) {
                    $this->ruleState[$ruleId] = [
                        'pending' => [
                            'identifier' => $identifier,
                            'reason' => $reason,
                            'price' => $price,
                            'volume' => $volume,
                            'attempts' => 0,
                            'at' => auto_tick_iso(),
                        ],
                        'last_fired_at' => $state['last_fired_at'] ?? null,
                    ];
                    $this->error('rules', $ruleId . ' 매도 결과 불명확(재전송 안 함): ' . $this->fmtError($res));
                    continue;
                }
                $this->error('rules', $ruleId . ' 매도 실패: ' . $this->fmtError($res));
            }
        }
    }
}

/** ------------------------------------------------
 *  실행 진입점
 *  ------------------------------------------------ */

if (!function_exists('auto_tick_secret_path')) {
    function auto_tick_secret_path($root)
    {
        // 웹루트 밖에 두고 싶으면 IPICK_AUTO_SECRET 환경변수에 파일 경로를 지정한다.
        $env = getenv('IPICK_AUTO_SECRET');
        if (is_string($env) && $env !== '' && is_file($env)) {
            return $env;
        }
        return rtrim($root, '/\\') . '/data/auto_secret.php';
    }
}

if (!function_exists('auto_tick_load_secret')) {
    /**
     * data/auto_secret.php 를 읽는다. 파일이 없으면 null.
     * 반환: ['token'=>string, 'passphrase'=>string, 'min_interval'=>int, ...]
     */
    function auto_tick_load_secret($root)
    {
        $path = auto_tick_secret_path($root);
        if (!is_file($path)) {
            return null;
        }
        $secret = include $path;
        if (!is_array($secret)) {
            return null;
        }
        return $secret;
    }
}

if (!function_exists('auto_tick_respond')) {
    function auto_tick_respond($status, $payload, $isCli)
    {
        $payload['httpStatus'] = $status;
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($isCli) {
            echo $json, PHP_EOL;
            return;
        }
        http_response_code(200); // 공유 호스팅의 ErrorDocument 가 본문을 바꾸지 않도록 200 + httpStatus
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo $json;
    }
}

if (!function_exists('auto_tick_init_secret')) {
    /** data/auto_secret.php 를 만든다. 기존 파일이 있으면 덮어쓰지 않는다. */
    function auto_tick_init_secret($root, $passphrase, $force = false)
    {
        $path = auto_tick_secret_path($root);
        if (is_file($path) && !$force) {
            return ['ok' => false, 'error' => '이미 data/auto_secret.php 가 있습니다. 토큰을 바꾸려면 파일을 지우고 다시 실행하세요.'];
        }
        if (!is_dir(dirname($path))) {
            return ['ok' => false, 'error' => 'data 디렉터리가 없습니다'];
        }
        $token = bin2hex(random_bytes(32));
        $php = "<?php\nif (!defined('IPICK_BRIDGE')) { http_response_code(403); exit('Forbidden'); }\nreturn " . var_export([
            'token' => $token,
            'passphrase' => (string) $passphrase,
            'min_interval' => 20,
            'max_orders_per_run' => 8,
            'max_cancels_per_run' => 10,
        ], true) . ";\n";
        if (@file_put_contents($path, $php, LOCK_EX) === false) {
            return ['ok' => false, 'error' => 'data/auto_secret.php 저장 실패(권한 확인)'];
        }
        @chmod($path, 0600);
        return ['ok' => true, 'token' => $token, 'path' => $path];
    }
}

if (!function_exists('auto_tick_main')) {
    /**
     * 실제 실행. CLI 이거나 HTTPS + 토큰이 맞을 때만 동작한다.
     */
    function auto_tick_main($argv = [])
    {
        $root = dirname(__DIR__);
        $isCli = (PHP_SAPI === 'cli');

        if (!$isCli && !bridge_request_is_https()) {
            http_response_code(403);
            exit('HTTPS required');
        }
        header('Strict-Transport-Security: max-age=31536000');

        $args = [];
        if ($isCli) {
            foreach (array_slice($argv, 1) as $arg) {
                $args[] = (string) $arg;
            }
        }
        $hasFlag = function ($flag) use ($args) {
            return in_array($flag, $args, true);
        };
        $flagValue = function ($flag) use ($args) {
            foreach ($args as $arg) {
                if (strpos($arg, $flag . '=') === 0) {
                    return substr($arg, strlen($flag) + 1);
                }
            }
            return null;
        };

        // --- 준비 명령 (CLI 전용) ---
        if ($isCli && $hasFlag('--init-secret')) {
            $passphrase = (string) (getenv('IPICK_AUTO_PASSPHRASE') ?: '');
            if ($passphrase === '' && function_exists('posix_isatty') && posix_isatty(STDIN)) {
                fwrite(STDOUT, '브릿지 복호화 패스프레이즈(입력값은 화면에 보이지 않습니다): ');
                @shell_exec('stty -echo');
                $passphrase = trim((string) fgets(STDIN));
                @shell_exec('stty echo');
                fwrite(STDOUT, PHP_EOL);
            }
            $created = auto_tick_init_secret($root, $passphrase);
            auto_tick_respond($created['ok'] ? 200 : 400, $created, true);
            exit($created['ok'] ? 0 : 1);
        }

        $secret = auto_tick_load_secret($root);
        if ($secret === null) {
            auto_tick_respond(503, [
                'success' => false,
                'error' => '자동 실행이 준비되지 않았습니다. data/auto_secret.php 가 필요합니다.',
                'hint' => 'CLI 에서 php utils/auto_tick.php --init-secret 을 실행하거나, 안내 문서의 파일 내용을 서버 data/ 에 올리세요.',
            ], $isCli);
            exit(1);
        }

        $expectedToken = trim((string) ($secret['token'] ?? ''));
        if ($expectedToken === '') {
            auto_tick_respond(503, ['success' => false, 'error' => 'data/auto_secret.php 에 token 값이 없습니다.'], $isCli);
            exit(1);
        }

        // --- 인증 ---
        if (!$isCli) {
            $given = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
            if ($given === '') {
                $given = bridge_request_header('X-Auto-Token');
            }
            if ($given === '') {
                $auth = bridge_request_header('Authorization');
                if (stripos($auth, 'Bearer ') === 0) {
                    $given = trim(substr($auth, 7));
                }
            }
            if ($given === '' || !hash_equals($expectedToken, $given)) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error' => 'Forbidden'], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        // --- 설정·자격증명 ---
        $config = bridge_load_config($root);
        if ($config === null) {
            auto_tick_respond(503, ['success' => false, 'error' => '브릿지가 설정되지 않았습니다(data/config.php 없음).'], $isCli);
            exit(1);
        }
        if (!$isCli) {
            $body = (string) file_get_contents('php://input');
            $headers = [
                'keyId' => bridge_request_header('X-Bridge-Key-Id'),
                'timestamp' => bridge_request_header('X-Bridge-Timestamp'),
                'nonce' => bridge_request_header('X-Bridge-Nonce'),
                'signature' => bridge_request_header('X-Bridge-Signature'),
            ];
            if (!bridge_verify_scheduled_request($root, $config['bridgeApiKey'] ?? '',
                $_SERVER['REQUEST_METHOD'] ?? '', $_SERVER['REQUEST_URI'] ?? '', $body, $headers)) {
                auto_tick_respond(401, ['success' => false, 'error' => '브릿지 API 키 서명이 없거나 올바르지 않습니다.'], false);
                exit;
            }
        }
        $passphrase = trim((string) ($secret['passphrase'] ?? ''));
        if ($passphrase === '') {
            auto_tick_respond(503, [
                'success' => false,
                'error' => 'data/auto_secret.php 에 passphrase 가 없어 거래소 키를 복호화할 수 없습니다.',
            ], $isCli);
            exit(1);
        }
        $made = bridge_make_upbit($config, $passphrase);
        if (empty($made['client'])) {
            auto_tick_respond(401, ['success' => false, 'error' => $made['error'] . ': data/auto_secret.php 의 passphrase 를 확인하세요.'], $isCli);
            exit(1);
        }

        // --- 동시 실행 방지 ---
        $lock = @fopen($root . '/data/auto_tick.lock', 'c+');
        if (!$lock || !flock($lock, $isCli ? LOCK_EX : (LOCK_EX | LOCK_NB))) {
            if ($lock) {
                fclose($lock);
            }
            auto_tick_respond(200, ['success' => true, 'skipped' => 'already_running'], $isCli);
            exit(0);
        }

        // 업데이트가 파일을 교체하는 중에는 실행하지 않는다(api.php 와 같은 공유 잠금).
        $updateLock = @fopen($root . '/data/update.lock', 'c+');
        if ($updateLock) {
            flock($updateLock, LOCK_SH);
        }

        try {
            // --- 명령 처리 ---
            $action = $isCli ? 'tick' : strtolower(trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'tick')));

            if ($isCli && $hasFlag('--status') || $action === 'status') {
                $state = auto_tick_read_json($root . '/data/auto_state.json');
                $secretSafe = ['min_interval' => isset($secret['min_interval']) ? (int) $secret['min_interval'] : 20];
                auto_tick_respond(200, ['success' => true, 'state' => $state, 'config' => $secretSafe], $isCli);
                exit(0);
            }
            if (($isCli && $hasFlag('--list-reserved')) || $action === 'list_reserved') {
                $ledger = auto_tick_read_json($root . '/data/reserved.json');
                auto_tick_respond(200, ['success' => true, 'ledger' => $ledger], $isCli);
                exit(0);
            }
            if ($isCli && $hasFlag('--add-reserved')) {
                $raw = $flagValue('--add-reserved');
                if ($raw === null || $raw === '') {
                    $raw = stream_get_contents(STDIN);
                }
                $result = auto_tick_add_reserved($root, $raw);
                auto_tick_respond($result['ok'] ? 200 : 400, $result, true);
                exit($result['ok'] ? 0 : 1);
            }
            if ($action === 'add_reserved') {
                $raw = file_get_contents('php://input');
                if ($_SERVER['REQUEST_METHOD'] === 'POST' && trim((string) $raw) !== '') {
                    $item = json_decode((string) $raw, true);
                } else {
                    $item = $_POST;
                }
                $result = auto_tick_add_reserved($root, is_array($item) ? json_encode($item, JSON_UNESCAPED_UNICODE) : (string) $raw);
                auto_tick_respond($result['ok'] ? 200 : 400, $result, false);
                exit;
            }
            if ($action !== 'tick') {
                auto_tick_respond(400, ['success' => false, 'error' => '알 수 없는 action: ' . $action], $isCli);
                exit(1);
            }

            // --- 최소 실행 간격 ---
            $minInterval = isset($secret['min_interval']) ? max(0, (int) $secret['min_interval']) : 20;
            $state = auto_tick_read_json($root . '/data/auto_state.json');
            if (!$hasFlag('--force') && !empty($state['last_run_ts']) && (time() - (int) $state['last_run_ts']) < $minInterval) {
                auto_tick_respond(200, [
                    'success' => true,
                    'skipped' => 'too_soon',
                    'last_run' => $state['last_run'] ?? null,
                    'min_interval' => $minInterval,
                ], $isCli);
                exit(0);
            }

            $engine = new AutoTickEngine($root, $config, $secret, $made['client'], [
                'trigger' => $isCli ? 'cli' : 'http',
                'dry_run' => $hasFlag('--dry-run') || (!empty($_GET['dry_run']) && !empty($secret['allow_http_dry_run'])),
                'deadline_seconds' => $isCli ? 120 : 20,
            ]);
            $summary = $engine->run();
            auto_tick_respond(200, ['success' => true] + $summary, $isCli);
            exit(0);
        } finally {
            if ($updateLock) {
                flock($updateLock, LOCK_UN);
                fclose($updateLock);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

if (!function_exists('auto_tick_add_reserved')) {
    /**
     * 예약/조건 주문을 대장에 추가한다. (CLI --add-reserved, HTTP action=add_reserved)
     * 입력은 JSON 문자열 하나 또는 객체.
     */
    function auto_tick_add_reserved($root, $raw)
    {
        $input = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (!is_array($input)) {
            return ['ok' => false, 'error' => 'JSON 형식이 아닙니다'];
        }
        $market = strtoupper(trim((string) ($input['market'] ?? $input['symbol'] ?? '')));
        if (!preg_match('/^KRW-[A-Z0-9]{2,20}$/', $market)) {
            return ['ok' => false, 'error' => 'market 은 KRW-XXX 형식이어야 합니다'];
        }
        $side = strtolower(trim((string) ($input['side'] ?? 'buy')));
        if (!in_array($side, ['buy', 'sell'], true)) {
            return ['ok' => false, 'error' => 'side 는 buy 또는 sell 입니다'];
        }
        $type = strtolower(trim((string) ($input['type'] ?? 'limit')));
        if (!in_array($type, ['limit', 'market'], true)) {
            return ['ok' => false, 'error' => 'type 은 limit 또는 market 입니다'];
        }
        $price = isset($input['price']) && is_numeric($input['price']) ? (float) $input['price'] : null;
        $volume = isset($input['volume']) && is_numeric($input['volume']) ? (float) $input['volume'] : null;
        $amount = isset($input['amount']) && is_numeric($input['amount']) ? (float) $input['amount'] : null;
        if ($type === 'limit' && (!$price || $price <= 0)) {
            return ['ok' => false, 'error' => '지정가 주문에는 price 가 필요합니다'];
        }
        if ($type === 'limit' && (!$volume || $volume <= 0)) {
            return ['ok' => false, 'error' => '지정가 주문에는 volume(코인 수량) 이 필요합니다'];
        }
        if ($type === 'market' && $side === 'buy' && (!$amount || $amount <= 0) && (!$price || $price <= 0)) {
            return ['ok' => false, 'error' => '시장가 매수에는 amount(원화 금액) 가 필요합니다'];
        }
        if ($type === 'market' && $side === 'sell' && (!$volume || $volume <= 0)) {
            return ['ok' => false, 'error' => '시장가 매도에는 volume(코인 수량) 이 필요합니다. 원화 금액으로 수량을 추측하지 않습니다'];
        }
        $condition = trim((string) ($input['condition'] ?? ''));
        if ($condition !== '' && !in_array($condition, ['price_at_or_below', 'price_at_or_above'], true)) {
            return ['ok' => false, 'error' => 'condition 은 price_at_or_below 또는 price_at_or_above 입니다'];
        }
        $conditionPrice = isset($input['condition_price']) && is_numeric($input['condition_price']) ? (float) $input['condition_price'] : null;
        if ($condition !== '' && ($conditionPrice === null || $conditionPrice <= 0)) {
            if ($type === 'limit' && $side === 'buy' && $price > 0) {
                $conditionPrice = $price;
            } else {
                return ['ok' => false, 'error' => '조건 주문에는 condition_price(기준가) 가 필요합니다'];
            }
        }
        $cancelAt = null;
        if (isset($input['cancel_at']) && trim((string) $input['cancel_at']) !== '') {
            $parsed = auto_tick_parse_time($input['cancel_at']);
            if ($parsed === false) {
                return ['ok' => false, 'error' => 'cancel_at 형식이 올바르지 않습니다 (예: 2026-12-14T09:00:00+09:00)'];
            }
            if ($parsed !== null && $parsed <= time()) {
                return ['ok' => false, 'error' => 'cancel_at 이 이미 지난 시각입니다'];
            }
            $cancelAt = $parsed === null ? null : auto_tick_iso($parsed);
        }

        $uuid = preg_replace('/[^a-f0-9]/', '', bin2hex(random_bytes(8)));
        $item = [
            'uuid' => $uuid,
            'market' => $market,
            'side' => $side,
            'type' => $type,
            'price' => $price,
            'volume' => $volume,
            'amount' => $amount,
            'label' => mb_substr_compat(trim((string) ($input['label'] ?? '')), 0, 60),
            'condition' => $condition,
            'condition_price' => $conditionPrice,
            'created_at' => auto_tick_iso(),
            'cancel_at' => $cancelAt,
            'status' => 'pending',
            'order_uuid' => null,
            'identifier' => 'auto-' . $uuid,
            'attempts' => 0,
            'history' => [['at' => auto_tick_iso(), 'event' => 'created', 'note' => '대장에 추가됨']],
        ];

        $path = rtrim($root, '/\\') . '/data/reserved.json';
        $ledger = auto_tick_read_json($path);
        if ($ledger === null) {
            $ledger = ['version' => 1, 'items' => []];
        }
        if (isset($ledger['items']) && is_array($ledger['items'])) {
            $ledger['items'][] = $item;
        } elseif (array_keys($ledger) === range(0, count($ledger) - 1)) {
            $ledger[] = $item;
        } else {
            // {uuid: 항목} 형태(구버전/미니앱 표시용) → items 배열로 옮기면서 uuid 를 채운다.
            $migrated = [];
            foreach ($ledger as $key => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                if (!isset($entry['uuid']) || $entry['uuid'] === '') {
                    $entry['uuid'] = (string) $key;
                }
                $migrated[] = $entry;
            }
            $ledger = ['version' => 1, 'items' => $migrated, 'migrated_at' => auto_tick_iso()];
            $ledger['items'][] = $item;
        }
        if (!auto_tick_write_json($path, $ledger)) {
            return ['ok' => false, 'error' => 'data/reserved.json 저장 실패(권한 확인)'];
        }
        return ['ok' => true, 'item' => $item];
    }
}

/** ------------------------------------------------
 *  직접 실행될 때만 main 을 돌린다 (테스트에서는 include 해서 엔진만 쓴다)
 *  ------------------------------------------------ */

if (!function_exists('auto_tick_is_direct_execution')) {
    function auto_tick_is_direct_execution()
    {
        if (PHP_SAPI === 'cli') {
            $script = isset($_SERVER['SCRIPT_FILENAME']) ? $_SERVER['SCRIPT_FILENAME'] : (isset($argv[0]) ? $argv[0] : '');
            return $script !== '' && realpath($script) === realpath(__FILE__);
        }
        return isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__);
    }
}

if (auto_tick_is_direct_execution()) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => '브릿지 자체 자동 실행이 중단되었습니다. 기존 예약은 크립토아이봇으로 이관하기 전까지 자동 처리되지 않습니다.'], JSON_UNESCAPED_UNICODE);
    exit(1);
}
?>
