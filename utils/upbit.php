<?php
/**
 * iPick Bridge - Upbit API Utility
 * Includes SSL verification, Remaining-Req parsing, 429/418/5xx retry backoff,
 * wait+watch open orders, cancel_and_new, closed orders, and ticker.
 */

class UpbitClient
{
    private $accessKey;
    private $secretKey;
    private $apiUrl = "https://api.upbit.com/v1";
    private $lastRateLimit = null;

    public function __construct($accessKey, $secretKey)
    {
        $this->accessKey = $accessKey;
        $this->secretKey = $secretKey;
    }

    public function getLastRateLimit()
    {
        return $this->lastRateLimit;
    }

    /**
     * Create JWT Token for Upbit
     */
    private function createJwt($query = null)
    {
        $nonce = function_exists('random_bytes') ? bin2hex(random_bytes(16)) : uniqid('', true);
        $payload = [
            'access_key' => $this->accessKey,
            'nonce' => $nonce,
        ];

        if ($query !== null && $query !== '') {
            $payload['query_hash'] = hash('sha512', $query);
            $payload['query_hash_alg'] = 'SHA512';
        }

        $header = json_encode(['alg' => 'HS256', 'typ' => 'JWT']);
        $base64UrlHeader = $this->base64UrlEncode($header);
        $base64UrlPayload = $this->base64UrlEncode(json_encode($payload));

        $signature = hash_hmac('sha256', $base64UrlHeader . "." . $base64UrlPayload, $this->secretKey, true);
        $base64UrlSignature = $this->base64UrlEncode($signature);

        return $base64UrlHeader . "." . $base64UrlPayload . "." . $base64UrlSignature;
    }

    private function base64UrlEncode($data)
    {
        return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($data));
    }

    /**
     * Parse Upbit Remaining-Req header (e.g. "group=order; min=299; sec=7")
     */
    private function parseRemainingReq($headerValue)
    {
        if (!$headerValue) {
            return null;
        }
        $parsed = [];
        $parts = explode(';', $headerValue);
        foreach ($parts as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) === 2) {
                $k = trim($kv[0]);
                $v = trim($kv[1]);
                $parsed[$k] = is_numeric($v) ? (int) $v : $v;
            }
        }
        return count($parsed) > 0 ? $parsed : null;
    }

    /**
     * Execute HTTP request to Upbit with optional idempotent 429/418/5xx retry
     */
    private function executeRequest($method, $endpoint, $queryString = null, $jsonBody = null, $jwtQuery = null, $allowRetry = false, $maxRetries = 2)
    {
        $attempt = 0;

        while (true) {
            $attempt++;
            $token = $this->createJwt($jwtQuery);
            $url = $this->apiUrl . $endpoint . ($queryString ? '?' . $queryString : '');

            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 12);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

            $headers = [
                "Authorization: Bearer " . $token,
                "Accept: application/json"
            ];

            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                if ($jsonBody !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
                    $headers[] = "Content-Type: application/json";
                }
            } elseif ($method === 'DELETE') {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "DELETE");
            }

            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

            $responseHeaders = [];
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($curl, $header) use (&$responseHeaders) {
                $len = strlen($header);
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            });

            $response = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            $curlErrno = curl_errno($ch);
            curl_close($ch);

            if (isset($responseHeaders['remaining-req'])) {
                $this->lastRateLimit = $this->parseRemainingReq($responseHeaders['remaining-req']);
            }

            // Network / cURL failure
            if ($response === false) {
                if ($allowRetry && $attempt <= $maxRetries) {
                    usleep(400000 * $attempt);
                    continue;
                }
                return [
                    'status' => 0,
                    'data' => ['error' => ['name' => 'cURL Error', 'message' => $curlError . ' (errno ' . $curlErrno . ')']],
                    'rateLimit' => $this->lastRateLimit
                ];
            }

            // 429 / 418 / 5xx retry for idempotent requests
            if ($allowRetry && $attempt <= $maxRetries && ($status === 429 || $status === 418 || ($status >= 500 && $status < 600))) {
                $delayMs = ($status === 418) ? (3000 * $attempt) : (($status === 429) ? (1100 * $attempt) : (800 * $attempt));
                error_log("[UpbitClient] HTTP {$status} on {$method} {$endpoint}, backing off {$delayMs}ms (attempt {$attempt}/{$maxRetries})");
                usleep($delayMs * 1000);
                continue;
            }

            $decoded = json_decode($response, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $safeResponse = (is_string($response) && strlen($response) > 0) ? $response : "(Empty Response)";
                return [
                    'status' => $status,
                    'data' => ['error' => [
                        'name' => 'JSON Parse Error',
                        'message' => 'HTTP ' . $status . ' | Raw: ' . substr($safeResponse, 0, 500)
                    ]],
                    'rateLimit' => $this->lastRateLimit
                ];
            }

            if ($status >= 400 && is_array($decoded) && !isset($decoded['error'])) {
                return [
                    'status' => $status,
                    'data' => ['error' => ['name' => 'HTTP Error', 'message' => 'HTTP ' . $status, 'details' => $decoded]],
                    'rateLimit' => $this->lastRateLimit
                ];
            }

            return [
                'status' => $status,
                'data' => $decoded,
                'rateLimit' => $this->lastRateLimit
            ];
        }
    }

    /**
     * Place Order (never blindly retried to prevent duplicate orders)
     */
    public function placeOrder($params)
    {
        $query = http_build_query($params);
        $jsonBody = json_encode($params);
        // Only allow retry on 429 if caller supplied a unique identifier (idempotent)
        $hasIdentifier = !empty($params['identifier']);
        return $this->executeRequest('POST', '/orders', null, $jsonBody, $query, $hasIdentifier, 1);
    }

    /**
     * Cancel and New Order (atomic replace)
     */
    public function cancelAndNewOrder($params)
    {
        $query = http_build_query($params);
        $jsonBody = json_encode($params);
        return $this->executeRequest('POST', '/orders/cancel_and_new', null, $jsonBody, $query, false, 0);
    }

    /**
     * Get Balances
     */
    public function getBalances()
    {
        return $this->executeRequest('GET', '/accounts', null, null, null, true, 2);
    }

    /**
     * Get Open Orders ('wait' + 'watch' states, matching UpbitService)
     */
    public function getOpenOrders($market = null)
    {
        $merged = [];
        foreach (['wait', 'watch'] as $state) {
            $params = ['state' => $state];
            if ($market) {
                $params['market'] = $market;
            }
            $query = http_build_query($params);
            $res = $this->executeRequest('GET', '/orders', $query, null, $query, true, 2);

            if ($res['status'] !== 200) {
                if ($state === 'watch') {
                    // Safe fallback if watch query is unavailable
                    continue;
                }
                return $res;
            }

            if (is_array($res['data'])) {
                foreach ($res['data'] as $order) {
                    if ($state === 'watch') {
                        $order['is_stop_order'] = true;
                    }
                    $merged[] = $order;
                }
            }
        }

        return [
            'status' => 200,
            'data' => $merged,
            'rateLimit' => $this->lastRateLimit
        ];
    }

    /**
     * Get Closed Orders (state=done)
     */
    public function getClosedOrders($market = null, $limit = 20)
    {
        $params = [
            'state' => 'done',
            'limit' => max(1, min(100, (int) $limit)),
            'order_by' => 'desc'
        ];
        if ($market) {
            $params['market'] = $market;
        }
        $query = http_build_query($params);
        return $this->executeRequest('GET', '/orders', $query, null, $query, true, 2);
    }

    /**
     * Cancel Order (idempotent if already cancelled)
     */
    public function cancelOrder($uuid)
    {
        $query = http_build_query(['uuid' => $uuid]);
        $res = $this->executeRequest('DELETE', '/order', $query, null, $query, true, 1);

        if ($res['status'] >= 400 && isset($res['data']['error'])) {
            $errName = strtolower((string) ($res['data']['error']['name'] ?? ''));
            $errMsg = strtolower((string) ($res['data']['error']['message'] ?? ''));
            if (
                strpos($errName, 'canceled_order') !== false ||
                strpos($errMsg, 'canceled_order') !== false ||
                strpos($errMsg, 'already canceled') !== false ||
                strpos($errMsg, '이미 취소된 주문') !== false
            ) {
                $res['status'] = 200;
                $res['alreadyCancelled'] = true;
            }
        }

        return $res;
    }

    /**
     * Get Single Order
     */
    public function getOrder($uuid)
    {
        $query = http_build_query(['uuid' => $uuid]);
        return $this->executeRequest('GET', '/order', $query, null, $query, true, 2);
    }

    /**
     * Get Ticker (Public endpoint, no JWT needed, still uses SSL & retry)
     */
    public function getTicker($market)
    {
        $query = http_build_query(['markets' => $market]);
        return $this->executeRequest('GET', '/ticker', $query, null, null, true, 2);
    }

    /**
     * Get Candles (Public endpoint, no JWT needed)
     * unit: 1,3,5,10,15,30,60,240 (minutes) | day | week | month
     */
    public function getCandles($market, $unit = '60', $count = 200)
    {
        $unit = strtolower(trim((string) $unit));
        $count = max(1, min(200, (int) $count));
        if (in_array($unit, ['day', 'days', 'd'], true)) {
            $path = '/candles/days';
        } elseif (in_array($unit, ['week', 'weeks', 'w'], true)) {
            $path = '/candles/weeks';
        } elseif (in_array($unit, ['month', 'months', 'mo'], true)) {
            $path = '/candles/months';
        } else {
            $mins = (int) preg_replace('/\D/', '', $unit);
            if (!in_array($mins, [1, 3, 5, 10, 15, 30, 60, 240], true)) {
                $mins = 60;
            }
            $path = '/candles/minutes/' . $mins;
        }
        $query = http_build_query(['market' => $market, 'count' => $count]);
        return $this->executeRequest('GET', $path, $query, null, null, true, 2);
    }
}
?>
