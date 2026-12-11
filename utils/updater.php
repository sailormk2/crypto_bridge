<?php
/**
 * iPick Bridge - Self-Updater (pulls latest code files from GitHub main branch)
 * Never touches data/ (config.php, privacy.php, trades.json, etc.)
 */

class BridgeUpdater
{
    private static $repo = 'sailormk2/crypto_bridge';
    private static $branch = 'main';

    private static $managedFiles = [
        'VERSION',
        'README.md',
        'AGENT_INSTALL.md',
        'api.php',
        'index.php',
        'dashboard.php',
        'utils/crypto.php',
        'utils/upbit.php',
        'utils/journal.php',
        'utils/updater.php',
    ];

    public static function getCurrentVersion()
    {
        $vFile = __DIR__ . '/../VERSION';
        if (file_exists($vFile)) {
            return trim((string) file_get_contents($vFile));
        }
        return '2.0.0';
    }

    private static function fetchUrl($url)
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_USERAGENT, 'iPickBridge-Updater/2.1');
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return ['code' => $code, 'body' => $body, 'error' => $err];
    }

    public static function checkLatestVersion()
    {
        $url = 'https://raw.githubusercontent.com/' . self::$repo . '/' . self::$branch . '/VERSION?t=' . time();
        $res = self::fetchUrl($url);
        if ($res['code'] === 404) {
            return ['success' => false, 'error' => 'GitHub 리포지토리가 비공개(Private) 상태이거나 VERSION 파일이 없습니다. (Public 전환 시 자동 업데이트 가능)'];
        }
        if ($res['code'] !== 200 || !$res['body']) {
            return ['success' => false, 'error' => '버전 확인 실패 (HTTP ' . $res['code'] . ' ' . $res['error'] . ')'];
        }
        $latest = trim((string) $res['body']);
        $current = self::getCurrentVersion();
        return [
            'success' => true,
            'current' => $current,
            'latest' => $latest,
            'hasUpdate' => version_compare($latest, $current, '>'),
        ];
    }

    public static function performUpdate()
    {
        $root = realpath(__DIR__ . '/..');
        $downloaded = [];

        // Stage all files in memory first so partial failures never corrupt the bridge
        foreach (self::$managedFiles as $rel) {
            $url = 'https://raw.githubusercontent.com/' . self::$repo . '/' . self::$branch . '/' . $rel . '?t=' . time();
            $res = self::fetchUrl($url);
            if ($res['code'] !== 200 || $res['body'] === false || strlen($res['body']) === 0) {
                if ($res['code'] === 404) {
                    return ['success' => false, 'error' => "파일을 가져올 수 없습니다 ({$rel}, HTTP 404). GitHub 리포지토리가 Public인지 확인하세요."];
                }
                return ['success' => false, 'error' => "다운로드 실패 ({$rel}, HTTP {$res['code']})"];
            }
            // Basic sanity check for PHP files
            if (substr($rel, -4) === '.php' && strpos($res['body'], '<?php') === false) {
                return ['success' => false, 'error' => "유효하지 않은 PHP 파일 응답 ({$rel})"];
            }
            $downloaded[$rel] = $res['body'];
        }

        // Write staged files (data/ is never touched)
        $updatedCount = 0;
        foreach ($downloaded as $rel => $content) {
            $target = $root . '/' . $rel;
            $dir = dirname($target);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            if (@file_put_contents($target, $content, LOCK_EX) === false) {
                return ['success' => false, 'error' => "파일 쓰기 권한 부족: {$rel}"];
            }
            $updatedCount++;
        }

        return [
            'success' => true,
            'updatedCount' => $updatedCount,
            'newVersion' => trim((string) ($downloaded['VERSION'] ?? self::getCurrentVersion())),
        ];
    }
}
?>
