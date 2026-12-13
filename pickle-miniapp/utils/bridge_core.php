<?php
/**
 * iPick Bridge - 공용 자격증명/요청 처리
 *
 * api.php(외부 API 엔드포인트)와 utils/auto_tick.php(서버측 자동 실행)가
 * 설정 파일과 거래소 자격증명을 같은 경로·같은 방식으로 읽도록 모은 함수다.
 * 여기서는 응답을 출력하지 않는다. 액션·응답 형식은 각 진입점이 그대로 유지한다.
 */

if (!function_exists('bridge_request_is_https')) {
    /**
     * 리버스 프록시는 신뢰할 수 있는 프록시에서만 환경 변수를 설정한다.
     */
    function bridge_request_is_https()
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443);
        if (!$https && getenv('IPICK_TRUST_PROXY_HTTPS') === '1') {
            $https = strtolower(trim($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        }
        return $https;
    }
}

if (!function_exists('bridge_request_header')) {
    function bridge_request_header($name)
    {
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
}

if (!function_exists('bridge_load_config')) {
    /**
     * data/config.php(우선) 또는 data/config.json 에서 설정을 읽는다.
     * data/config.php 는 IPICK_BRIDGE 정의를 요구하므로 호출 전에 정의되어 있어야 한다.
     */
    function bridge_load_config($root)
    {
        $configPhpPath = rtrim($root, '/\\') . '/data/config.php';
        $configJsonPath = rtrim($root, '/\\') . '/data/config.json';
        $config = null;
        if (file_exists($configPhpPath)) {
            $config = include $configPhpPath;
        } elseif (file_exists($configJsonPath)) {
            $config = json_decode((string) @file_get_contents($configJsonPath), true);
        }
        return is_array($config) ? $config : null;
    }
}

if (!function_exists('bridge_make_upbit')) {
    /**
     * 패스프레이즈로 거래소 키를 복호화해 UpbitClient 를 만든다.
     * 실패 시 ['client' => null, 'error' => 문자열] 을 돌려주며 키 값은 어디에도 남기지 않는다.
     */
    function bridge_make_upbit($config, $passphrase)
    {
        if (!is_array($config) || (string) $passphrase === '') {
            return ['client' => null, 'error' => '자격증명이 없습니다'];
        }
        $accessKey = Crypto::decrypt($config['upbitKey'] ?? '', $passphrase);
        $secretKey = Crypto::decrypt($config['upbitSecret'] ?? '', $passphrase);
        if (!$accessKey || !$secretKey) {
            return ['client' => null, 'error' => '패스프레이즈 복호화 실패'];
        }
        return ['client' => new UpbitClient($accessKey, $secretKey), 'error' => null];
    }
}
?>
