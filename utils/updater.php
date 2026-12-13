<?php
/** 고정된 Git 커밋에서 파일을 내려받고 검증한 뒤 실패 시 이전 파일을 복구한다. */
class BridgeUpdater
{
    private static $repo = 'sailormk2/crypto_bridge';
    private static $branch = 'main';
    private static $managedFiles = ['README.md', 'AGENT_INSTALL.md', 'api.php', 'index.php', 'dashboard.php', 'utils/crypto.php', 'utils/upbit.php', 'utils/journal.php', 'utils/bridge_core.php', 'utils/auto_tick.php', 'utils/auto_tick_cron.md', 'utils/feed.php', 'utils/order.php', 'utils/managed.php', 'utils/feed_setup.php', 'utils/updater.php', 'VERSION'];

    public static function getCurrentVersion() {
        $file = __DIR__ . '/../VERSION';
        return is_file($file) ? trim((string) file_get_contents($file)) : '2.0.0';
    }
    /** 현재 설치 버전과 일치하지 않는 이전 업데이트 알림은 표시하지 않는다. */
    public static function getValidNotice($state) {
        if (!is_array($state)) return null;
        $notice = $state['notice'] ?? null;
        if (!$notice && ($state['result'] ?? '') === 'updated' && !empty($state['version'])) {
            $notice = ['type' => 'updated', 'version' => $state['version']];
        }
        if (!is_array($notice) || !is_string($notice['version'] ?? null) || !preg_match('/^\d+\.\d+\.\d+$/', $notice['version'])) return null;
        $comparison = version_compare($notice['version'], self::getCurrentVersion());
        if (($notice['type'] ?? '') === 'updated' && $comparison === 0) return $notice;
        if (($notice['type'] ?? '') === 'available' && $comparison > 0) return $notice;
        return null;
    }
    private static function fetchUrl($url) {
        if (!function_exists('curl_init')) throw new RuntimeException('PHP curl 확장이 필요합니다.');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_USERAGENT => 'iPickBridge-Updater/3', CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json']]);
        $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $error = curl_error($ch); curl_close($ch);
        if ($code !== 200 || $body === false) throw new RuntimeException('다운로드 실패 (HTTP ' . $code . '): ' . $error);
        return $body;
    }
    private static function resolveCommit() {
        $data = json_decode(self::fetchUrl('https://api.github.com/repos/' . self::$repo . '/commits/' . self::$branch), true);
        $sha = $data['sha'] ?? '';
        if (!preg_match('/^[a-f0-9]{40}$/', $sha)) throw new RuntimeException('업데이트 커밋 확인 실패');
        return $sha;
    }
    private static function fileAt($sha, $file) {
        return self::fetchUrl('https://raw.githubusercontent.com/' . self::$repo . '/' . $sha . '/' . $file);
    }
    public static function checkLatestVersion() {
        try {
            $sha = self::resolveCommit(); $latest = trim(self::fileAt($sha, 'VERSION')); $current = self::getCurrentVersion();
            if (!preg_match('/^\d+\.\d+\.\d+$/', $latest)) throw new RuntimeException('잘못된 버전 형식');
            return ['success' => true, 'current' => $current, 'latest' => $latest, 'hasUpdate' => version_compare($latest, $current, '>')];
        } catch (Throwable $e) { return ['success' => false, 'error' => $e->getMessage()]; }
    }
    /** 방문으로 시작되는 검사. 중복 실행과 실패 시 반복 요청을 제한한다. */
    public static function checkAutomatically() {
        $path = __DIR__ . '/../data/auto_update_state.json';
        $fp = @fopen($path, 'c+');
        if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
            if ($fp) fclose($fp);
            return;
        }
        try {
            $state = json_decode(stream_get_contents($fp), true) ?: [];
            if (time() < (int) ($state['nextCheck'] ?? 0)) return;
            // 실행 중 프로세스가 중단되어도 짧은 간격으로 재시도하지 않는다.
            $notice = self::getValidNotice($state);
            $state = ['lastAttempt' => time(), 'nextCheck' => time() + 3600, 'result' => 'checking', 'notice' => $notice];
            ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($state)); fflush($fp);
            $check = self::checkLatestVersion();
            if (empty($check['success'])) {
                $state['result'] = 'error';
                $state['error'] = $check['error'] ?? '버전 확인 실패';
            } elseif (!empty($check['hasUpdate'])) {
                $state['notice'] = ['type' => 'available', 'version' => $check['latest']];
                ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($state, JSON_UNESCAPED_UNICODE)); fflush($fp);
                $update = self::performUpdate();
                $state['result'] = !empty($update['success']) ? 'updated' : 'error';
                if (!empty($update['success'])) {
                    $state['version'] = $update['newVersion'];
                    $state['notice'] = ['type' => 'updated', 'version' => $update['newVersion']];
                }
                else $state['error'] = $update['error'] ?? '업데이트 실패';
            } else {
                $state['result'] = 'current';
                $state['version'] = $check['current'];
            }
            if ($state['result'] !== 'error') $state['nextCheck'] = time() + 21600;
            ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($state, JSON_UNESCAPED_UNICODE)); fflush($fp);
        } catch (Throwable $e) {
            error_log('[Bridge Auto Update] ' . $e->getMessage());
        } finally {
            flock($fp, LOCK_UN); fclose($fp);
        }
    }
    public static function performUpdate() {
        $lock = @fopen(__DIR__ . '/../data/update.lock', 'c+');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return ['success' => false, 'error' => '업데이트가 진행 중이거나 잠금 파일을 열 수 없습니다.'];
        $staged = []; $backups = []; $applied = [];
        try {
            $sha = self::resolveCommit();
            $tree = json_decode(self::fetchUrl('https://api.github.com/repos/' . self::$repo . '/git/trees/' . $sha . '?recursive=1'), true);
            if (!empty($tree['truncated']) || empty($tree['tree'])) throw new RuntimeException('파일 목록 확인 실패');
            $hashes = [];
            foreach ($tree['tree'] as $item) if (($item['type'] ?? '') === 'blob') $hashes[$item['path']] = $item['sha'];
            $root = realpath(__DIR__ . '/..');
            $files = self::$managedFiles;
            // 관리자가 설치 완료 후 제거한 설치 페이지는 되살리지 않는다.
            if (!file_exists($root . '/index.php')) $files = array_values(array_diff($files, ['index.php']));
            foreach ($files as $rel) {
                $content = self::fileAt($sha, $rel);
                if (!isset($hashes[$rel]) || !hash_equals($hashes[$rel], sha1('blob ' . strlen($content) . "\0" . $content))) throw new RuntimeException('파일 무결성 검증 실패: ' . $rel);
                if (substr($rel, -4) === '.php' && strpos($content, '<?php') === false) throw new RuntimeException('잘못된 PHP 파일: ' . $rel);
                if ($rel === 'VERSION' && (!preg_match('/^\d+\.\d+\.\d+$/', trim($content)) || version_compare(trim($content), self::getCurrentVersion(), '<'))) throw new RuntimeException('이전 버전으로 업데이트할 수 없습니다.');
                $target = $root . '/' . $rel;
                $tmp = tempnam(dirname($target), '.bridge-stage-');
                if ($tmp === false || file_put_contents($tmp, $content, LOCK_EX) !== strlen($content)) throw new RuntimeException('임시 파일 저장 실패: ' . $rel);
                @chmod($tmp, file_exists($target) ? (fileperms($target) & 0777) : 0644);
                $staged[$rel] = $tmp;
                if (file_exists($target)) {
                    $backup = tempnam(dirname($target), '.bridge-backup-');
                    if ($backup === false || !copy($target, $backup)) throw new RuntimeException('백업 실패: ' . $rel);
                    $backups[$rel] = $backup;
                }
            }
            foreach ($files as $rel) {
                if (!rename($staged[$rel], $root . '/' . $rel)) throw new RuntimeException('파일 교체 실패: ' . $rel);
                unset($staged[$rel]); $applied[] = $rel;
                if (function_exists('opcache_invalidate') && substr($rel, -4) === '.php') @opcache_invalidate($root . '/' . $rel, true);
            }
            return ['success' => true, 'updatedCount' => count($applied), 'newVersion' => self::getCurrentVersion()];
        } catch (Throwable $e) {
            $rollbackFailed = [];
            foreach (array_reverse($applied) as $rel) {
                $target = $root . '/' . $rel;
                if (isset($backups[$rel])) {
                    if (!@rename($backups[$rel], $target)) { $rollbackFailed[] = $rel; unset($backups[$rel]); } else unset($backups[$rel]);
                } elseif (!@unlink($target)) $rollbackFailed[] = $rel;
                if (function_exists('opcache_invalidate')) @opcache_invalidate($target, true);
            }
            return ['success' => false, 'error' => $e->getMessage() . ($rollbackFailed ? ' 복구 실패: ' . implode(', ', $rollbackFailed) : '')];
        } finally {
            foreach ($staged as $tmp) @unlink($tmp);
            foreach ($backups as $tmp) @unlink($tmp);
            flock($lock, LOCK_UN); fclose($lock);
        }
    }
}
