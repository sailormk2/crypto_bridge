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
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

/**
 * iPick Bridge - Trading Journal & Live Market Dashboard (v2.2.0)
 * - Desktop Sidebar + Mobile Bottom Navigation Responsive Layout
 * - Crypto iBot Intro Hero Banner with Inline SVG Logo
 * - Emoji Light / Dark Theme Toggle (persisted in localStorage)
 * - Live BTC / ETH / XRP prices
 * - Interactive Cumulative & Daily PnL Chart + Theme-aware Custom Tooltips
 * - Privacy/Blind Controls, 1-click Self-Updater & Upbit API Key Rotation
 */

define('IPICK_BRIDGE', true);
session_set_cookie_params(['httponly' => true, 'secure' => true, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string) $_POST['csrf_token']))) { http_response_code(403); exit('Invalid request'); }

require_once __DIR__ . '/utils/crypto.php';
require_once __DIR__ . '/utils/journal.php';
require_once __DIR__ . '/utils/updater.php';

$configPhpPath = __DIR__ . '/data/config.php';
$configJsonPath = __DIR__ . '/data/config.json';
$config = [];
if (file_exists($configPhpPath)) {
    $config = include $configPhpPath;
} elseif (file_exists($configJsonPath)) {
    $config = json_decode((string) file_get_contents($configJsonPath), true) ?: [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['auto_update'])) {
    header('Cache-Control: no-store');
    if (!empty($config) && hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
        $mayViewNotice = !empty($_SESSION['ipick_dash_admin']);
        session_write_close();
        BridgeUpdater::checkAutomatically();
        if ($mayViewNotice) {
            $state = @json_decode((string) @file_get_contents(__DIR__ . '/data/auto_update_state.json'), true);
            $notice = BridgeUpdater::getValidNotice($state);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['notice' => $notice], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
    http_response_code(204);
    exit;
}

if (isset($_GET['tickers'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['tickers' => JournalStore::getPublicTickers()]);
    exit;
}

$privacy = JournalStore::getPrivacySettings();
if (!empty($config['dashboardPrivate']) && !file_exists(__DIR__ . '/data/privacy.php')) {
    $privacy['requireLoginForAll'] = true;
}

$isLoggedIn = !empty($_SESSION['ipick_dash_admin']);
$loginError = '';
$saveMessage = '';
$updateMessage = '';
$updateError = '';
$keyUpdateMessage = '';
$keyUpdateError = '';
$showSettings = isset($_GET['settings']);

if (isset($_POST['logout'])) {
    unset($_SESSION['ipick_dash_admin'], $_SESSION['wallet_keys'], $_SESSION['wallet_attempt']);
    $isLoggedIn = false;
    $showSettings = false;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['dash_login'])) {
    $inputUser = trim((string) ($_POST['dash_user'] ?? ''));
    $inputPass = (string) ($_POST['dash_pass'] ?? '');

    $expectedUser = (string) ($config['dashboardUser'] ?? ($config['telegramId'] ?? ''));
    $passHash = (string) ($config['dashboardPassHash'] ?? '');

    $loginFile = __DIR__ . '/data/dashboard_login_' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '') . '.json';
    $loginFp = @fopen($loginFile, 'c+');
    if (!$loginFp || !flock($loginFp, LOCK_EX)) { http_response_code(503); exit('Login protection unavailable'); }
    $loginState = json_decode(stream_get_contents($loginFp), true) ?: ['count' => 0, 'since' => time()];
    if (time() - $loginState['since'] > 300) $loginState = ['count' => 0, 'since' => time()];
    if ($loginState['count'] >= 10) { flock($loginFp, LOCK_UN); fclose($loginFp); http_response_code(429); exit('Too many login attempts'); }
    $userOk = ($expectedUser !== '' && hash_equals($expectedUser, $inputUser));
    $passOk = false;
    if ($passHash !== '') {
        $passOk = password_verify($inputPass, $passHash);
    } else {
        $dec = Crypto::decrypt($config['upbitKey'] ?? '', $inputPass);
        $passOk = ($dec !== false && $dec !== '');
    }

    if ($userOk && $passOk) {
        $loginState = ['count' => 0, 'since' => time()];
        session_regenerate_id(true);
        $_SESSION['ipick_dash_admin'] = true;
        unset($_SESSION['wallet_keys']);
        $loginAccess = Crypto::decrypt($config['upbitKey'] ?? '', $inputPass);
        $loginSecret = Crypto::decrypt($config['upbitSecret'] ?? '', $inputPass);
        if ($loginAccess && $loginSecret) {
            $_SESSION['wallet_keys'] = ['access' => $loginAccess, 'secret' => $loginSecret, 'configHash' => hash('sha256', ($config['upbitKey'] ?? '') . '|' . ($config['upbitSecret'] ?? ''))];
        }
        unset($loginAccess, $loginSecret, $inputPass, $_POST['dash_pass']);
        $isLoggedIn = true;
        if (isset($_POST['redirect_settings']) && $_POST['redirect_settings'] === '1') {
            $showSettings = true;
        }
    } else {
        $loginError = '아이디 또는 비밀번호가 올바르지 않습니다.';
        $showSettings = true;
        $loginState['count']++;
    }
    ftruncate($loginFp, 0); rewind($loginFp); fwrite($loginFp, json_encode($loginState)); fflush($loginFp); flock($loginFp, LOCK_UN); fclose($loginFp);
}

if ($isLoggedIn && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_privacy'])) {
    $nextPrivacy = [
        'siteTitle' => $_POST['siteTitle'] ?? '크립토트레이딩 일지',
        'siteSubtitle' => $_POST['siteSubtitle'] ?? '',
        'hideTotalSummaryAmounts' => !empty($_POST['hideTotalSummaryAmounts']),
        'hideTradeAmounts' => !empty($_POST['hideTradeAmounts']),
        'hideDemoTrades' => !empty($_POST['hideDemoTrades']),
        'hideRealTrades' => !empty($_POST['hideRealTrades']),
        'requireLoginForAll' => !empty($_POST['requireLoginForAll']),
    ];
    if (JournalStore::savePrivacySettings($nextPrivacy)) {
        $privacy = JournalStore::getPrivacySettings();
        $saveMessage = '개인 프라이버시 설정이 저장되었습니다.';
    }
    $showSettings = true;
}

if ($isLoggedIn && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['check_update'])) {
    $res = BridgeUpdater::checkLatestVersion();
    if (!empty($res['success'])) {
        $updateMessage = !empty($res['hasUpdate'])
            ? "새 버전(v{$res['latest']})이 있습니다! (현재: v{$res['current']})"
            : "현재 최신 버전(v{$res['current']})을 사용 중입니다.";
    } else {
        $updateError = $res['error'] ?? '버전 확인 실패';
    }
    $showSettings = true;
}

if ($isLoggedIn && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_update'])) {
    $res = BridgeUpdater::performUpdate();
    if (!empty($res['success'])) {
        $updateMessage = "업그레이드 완료! (v{$res['newVersion']}, {$res['updatedCount']}개 파일 갱신, 설정/데이터 보존됨)";
    } else {
        $updateError = $res['error'] ?? '업그레이드 실패';
    }
    $showSettings = true;
}

// 비동기 업데이트는 페이지 이동 없이 결과만 반환한다.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bridge_update_ajax']) && (isset($_POST['check_update']) || isset($_POST['run_update']))) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!$isLoggedIn) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => '관리자 로그인이 필요합니다.'], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['success' => $updateError === '', 'message' => $updateMessage, 'error' => $updateError, 'version' => BridgeUpdater::getCurrentVersion()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if ($isLoggedIn && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_upbit_keys'])) {
    $pass = trim((string) ($_POST['key_passphrase'] ?? ''));
    $newAccess = trim((string) ($_POST['new_upbit_key'] ?? ''));
    $newSecret = trim((string) ($_POST['new_upbit_secret'] ?? ''));

    if (!$pass || !$newAccess || !$newSecret) {
        $keyUpdateError = 'Passphrase와 새 Upbit Access/Secret Key를 모두 입력해주세요.';
    } elseif (!file_exists($configPhpPath)) {
        $keyUpdateError = 'config.php가 없습니다. index.php에서 먼저 설치를 완료해주세요.';
    } else {
        $existingDecrypt = Crypto::decrypt($config['upbitKey'] ?? '', $pass);
        if ($existingDecrypt === false || $existingDecrypt === '') {
            $keyUpdateError = '기존 Passphrase가 일치하지 않습니다.';
        } else {
            $config['upbitKey'] = Crypto::encrypt($newAccess, $pass);
            $config['upbitSecret'] = Crypto::encrypt($newSecret, $pass);
            $config['updatedAt'] = date('Y-m-d H:i:s');
            $phpExport = "<?php\nif (!defined('IPICK_BRIDGE')) { http_response_code(403); exit('Forbidden'); }\nreturn " . var_export($config, true) . ";\n";
            if (file_put_contents($configPhpPath, $phpExport, LOCK_EX) !== false) {
                @chmod($configPhpPath, 0600);
                unset($_SESSION['wallet_keys']);
                @unlink(__DIR__ . '/data/rate_limit.json');
                $keyUpdateMessage = '새 Upbit API 키가 암호화되어 저장되었습니다! 이제 아이봇에서 연결 테스트를 누르세요.';
            } else {
                $keyUpdateError = 'config.php 저장에 실패했습니다.';
            }
        }
    }
    $showSettings = true;
}

// 지갑 정보는 관리자 세션과 CSRF 검증을 통과한 요청에만 반환한다.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['wallet_balance'])) {
    header('Content-Type: application/json; charset=utf-8');
    if (!$isLoggedIn) { http_response_code(403); echo json_encode(['success' => false, 'error' => '로그인이 필요합니다.'], JSON_UNESCAPED_UNICODE); exit; }
    $configHash = hash('sha256', ($config['upbitKey'] ?? '') . '|' . ($config['upbitSecret'] ?? ''));
    $keys = $_SESSION['wallet_keys'] ?? null;
    if (!is_array($keys) || !hash_equals($configHash, (string) ($keys['configHash'] ?? ''))) {
        unset($_SESSION['wallet_keys']);
        $passphrase = (string) ($_POST['wallet_passphrase'] ?? '');
        unset($_POST['wallet_passphrase']);
        if ($passphrase === '') { http_response_code(428); echo json_encode(['success' => false, 'unlockRequired' => true, 'error' => '복호화 암호를 한 번 입력해 주세요.'], JSON_UNESCAPED_UNICODE); exit; }
        $attempt = $_SESSION['wallet_attempt'] ?? ['count' => 0, 'since' => time()];
        if (time() - (int) $attempt['since'] >= 300) $attempt = ['count' => 0, 'since' => time()];
        if ($attempt['count'] >= 5) { http_response_code(429); echo json_encode(['success' => false, 'error' => '암호 입력 횟수를 초과했습니다. 잠시 후 다시 시도해 주세요.'], JSON_UNESCAPED_UNICODE); exit; }
        $access = Crypto::decrypt($config['upbitKey'] ?? '', $passphrase);
        $secret = Crypto::decrypt($config['upbitSecret'] ?? '', $passphrase);
        unset($passphrase);
        if (!$access || !$secret) {
            $attempt['count']++; $_SESSION['wallet_attempt'] = $attempt;
            http_response_code(401); echo json_encode(['success' => false, 'unlockRequired' => true, 'error' => '복호화 암호가 올바르지 않습니다.'], JSON_UNESCAPED_UNICODE); exit;
        }
        $keys = ['access' => $access, 'secret' => $secret, 'configHash' => $configHash];
        $_SESSION['wallet_keys'] = $keys;
        unset($_SESSION['wallet_attempt'], $access, $secret);
    }
    $access = $keys['access']; $secret = $keys['secret']; unset($keys);
    require_once __DIR__ . '/utils/upbit.php';
    try {
        $upbit = new UpbitClient($access, $secret);
        unset($access, $secret);
        $result = $upbit->getBalances();
        if (($result['status'] ?? 0) !== 200 || !is_array($result['data'] ?? null) || isset($result['data']['error'])) {
            http_response_code(502); echo json_encode(['success' => false, 'error' => '업비트 잔고를 조회하지 못했습니다. API 권한과 연결 상태를 확인해 주세요.'], JSON_UNESCAPED_UNICODE); exit;
        }
        $accounts = [];
        foreach ($result['data'] as $row) {
            $currency = (string) ($row['currency'] ?? '');
            if (!preg_match('/^[A-Z0-9]{1,15}$/', $currency)) continue;
            $balance = (float) ($row['balance'] ?? 0); $locked = (float) ($row['locked'] ?? 0);
            if ($balance + $locked <= 0) continue;
            $accounts[] = ['currency' => $currency, 'balance' => $balance, 'locked' => $locked, 'avgBuyPrice' => (float) ($row['avg_buy_price'] ?? 0), 'unitCurrency' => (string) ($row['unit_currency'] ?? 'KRW')];
        }
        $marketNames = JournalStore::getMarketNames();
        $markets = [];
        foreach ($accounts as $account) if ($account['currency'] !== 'KRW' && isset($marketNames['KRW-' . $account['currency']])) $markets[] = 'KRW-' . $account['currency'];
        $prices = [];
        if ($markets) {
            $tickerResult = $upbit->getTicker(implode(',', $markets));
            if (($tickerResult['status'] ?? 0) === 200 && is_array($tickerResult['data'] ?? null)) {
                foreach ($tickerResult['data'] as $ticker) if (isset($ticker['market'], $ticker['trade_price'])) $prices[(string) $ticker['market']] = (float) $ticker['trade_price'];
            }
        }
        foreach ($accounts as &$account) $account['krwPrice'] = $account['currency'] === 'KRW' ? 1 : ($prices['KRW-' . $account['currency']] ?? null);
        unset($account);
        echo json_encode(['success' => true, 'accounts' => $accounts, 'asOf' => time()], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('[Bridge Wallet] 잔고 조회 실패');
        http_response_code(502); echo json_encode(['success' => false, 'error' => '지갑 조회에 실패했습니다. 잠시 후 다시 시도해 주세요.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
$walletKeys = $_SESSION['wallet_keys'] ?? null;
$walletUnlocked = is_array($walletKeys) && hash_equals(hash('sha256', ($config['upbitKey'] ?? '') . '|' . ($config['upbitSecret'] ?? '')), (string) ($walletKeys['configHash'] ?? ''));
unset($walletKeys);
$showWallet = isset($_GET['wallet']) && $isLoggedIn;
if (isset($_GET['wallet']) && !$isLoggedIn) $showSettings = true;

// 읽기 전용 피드 주소(미니앱 자동 갱신용). 로그인한 대시보드에서만 보여 준다.
$feedUrlDash = null;
$feedSecretPathDash = __DIR__ . '/data/auto_secret.php';
if (is_file($feedSecretPathDash)) {
    $feedSecretDash = include $feedSecretPathDash;
    $feedTokenDash = is_array($feedSecretDash) ? trim((string) ($feedSecretDash['token'] ?? '')) : '';
    if ($feedTokenDash !== '') {
        $feedBaseDash = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/dashboard.php')), '/');
        $feedUrlDash = 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . $feedBaseDash . '/utils/feed.php?token=' . $feedTokenDash;
    }
}

$previewPublic = $isLoggedIn && isset($_GET['preview']) && $_GET['preview'] === 'public';
$applyPrivacy = !$isLoggedIn || $previewPublic;

$canViewJournal = !($applyPrivacy && !empty($privacy['requireLoginForAll']));
$hideSummaryAmt = $applyPrivacy && !empty($privacy['hideTotalSummaryAmounts']);
$hideTradeAmt = $applyPrivacy && !empty($privacy['hideTradeAmounts']);
$hideDemo = $applyPrivacy && !empty($privacy['hideDemoTrades']);
$hideReal = $applyPrivacy && !empty($privacy['hideRealTrades']);
if ($hideDemo && $hideReal) {
    $canViewJournal = false;
}

$defaultMode = ($hideReal && !$hideDemo) ? 'demo' : 'real';
$modeFilter = $_GET['mode'] ?? $defaultMode;
if (!in_array($modeFilter, ['real', 'demo'], true)) {
    $modeFilter = $defaultMode;
}
if ($hideDemo && $modeFilter === 'demo') {
    $modeFilter = 'real';
}
if ($hideReal && $modeFilter === 'real') {
    $modeFilter = 'demo';
}
$effectiveMode = $modeFilter;

$journalStore = new JournalStore($config);
$data = $canViewJournal ? $journalStore->getSummaryAndJournals($effectiveMode) : ['summary' => [], 'journals' => [], 'storage' => ''];
$summary = $data['summary'] ?? [];
$journals = $data['journals'] ?? [];
$tickers = JournalStore::getPublicTickers();
$marketNames = $canViewJournal ? JournalStore::getMarketNames() : [];

$chartSeries = [];
$revJournals = array_reverse($journals);
$cumAmt = 0.0;
$cumPeakInvested = 0.0;
foreach ($revJournals as $day) {
    $dAmt = (float) ($day['totalPnlAmount'] ?? 0);
    $dPeak = (float) ($day['peakInvested'] ?? 0);
    $dPct = (float) ($day['roiPercent'] ?? 0);
    $cumAmt += $dAmt;
    if ($dPeak > $cumPeakInvested) {
        $cumPeakInvested = $dPeak;
    }
    $cumPct = $cumPeakInvested > 0 ? round(($cumAmt / $cumPeakInvested) * 100, 2) : 0.0;
    $chartSeries[] = [
        'date' => $day['date'],
        'tradeCount' => (int) ($day['tradeCount'] ?? 0),
        'winCount' => (int) ($day['winCount'] ?? 0),
        'lossCount' => (int) ($day['lossCount'] ?? 0),
        'winRate' => (float) ($day['winRate'] ?? 0),
        'peakInvested' => $hideSummaryAmt ? 0 : round($dPeak),
        'dailyPnlAmount' => round($dAmt),
        'cumPnlAmount' => round($cumAmt),
        'dailyPnlPercent' => round($dPct, 2),
        'cumPnlPercent' => round($cumPct, 2),
    ];
}

function fmtKrw($val) {
    $num = (float) $val;
    $sign = $num > 0 ? '+' : '';
    return $sign . number_format(round($num)) . '원';
}

function fmtSignedNum($val) {
    $num = (float) $val;
    $sign = $num > 0 ? '+' : '';
    return $sign . number_format(round($num));
}

function fmtReason($reason) {
    $raw = trim((string) $reason);
    if ($raw === '') return '-';
    $map = [
        'EXTERNAL_SELL' => '외부 매도 감지',
        'SAFE_TIME_STOP_LOSS' => '안전시간 손절',
        'STOP_LOSS' => '손절 (SL)',
        'TAKE_PROFIT' => '익절 (TP)',
        'TRAILING_STOP' => '트레일링 스탑 (TS)',
        'CONDITION_MATCH' => '조건 충족 청산',
        'MANUAL' => '수동 청산',
        'MANUAL_BRIDGE_CLOSE' => '수동 청산',
        'PARTIAL_MANUAL' => '부분 청산',
        'FILL_METADATA_RECOVERED' => '체결 복구 (원가 보정)',
        'PARTIAL_FILL_METADATA_RECOVERED' => '부분 체결 복구 (원가 보정)',
        'FILL_RECOVERY' => '체결 복구 대기',
        'PARTIAL_FILL_RECOVERY' => '부분 체결 복구 대기',
        'TIMEOUT' => '시간 초과',
        'FORCE_LIQUIDATION' => '8시간 강제청산',
        'SUBSCRIPTION_EXPIRED_LIQUIDATION' => '만료 24시간 강제청산',
        'USER_CANCEL' => '사용자 취소',
        'STRATEGY_DISABLED' => '전략 비활성화',
        'RISK_LIMIT' => '리스크 한도',
        'EMERGENCY_STOP' => '긴급 정지',
        'Order Filled (Verified By Sync)' => '주문 체결 완료 (동기화 확인)',
        'Verified By Sync' => '동기화 확인',
        'Verified by Sync' => '동기화 확인',
        'DEMO_INIT' => '초기 데이터',
    ];
    if (isset($map[$raw])) return $map[$raw];
    $upper = strtoupper($raw);
    if (isset($map[$upper])) return $map[$upper];
    if (preg_match('/stop[_\s]?loss/i', $raw)) return '손절 (SL)';
    if (preg_match('/take[_\s]?profit/i', $raw)) return '익절 (TP)';
    if (preg_match('/trailing/i', $raw)) return '트레일링 스탑 (TS)';
    if (preg_match('/manual/i', $raw)) return '수동 청산';
    if (preg_match('/timeout/i', $raw)) return '시간 초과';
    if (preg_match('/force[_\s]?liquidation/i', $raw)) return '8시간 강제청산';
    if (preg_match('/subscription[_\s]?expired/i', $raw)) return '만료 24시간 강제청산';
    if (preg_match('/condition/i', $raw)) return '조건 충족 청산';
    if (preg_match('/cancel/i', $raw)) return '취소';
    return $raw;
}

function fmtPct($val) {
    $num = (float) $val;
    $sign = $num > 0 ? '+' : '';
    return $sign . number_format($num, 2) . '%';
}

function getBridgeOutboundIp() {
    $cacheFile = __DIR__ . '/data/server_ip.json';
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 600) {
        $cached = json_decode((string) file_get_contents($cacheFile), true);
        if (!empty($cached['ip'])) return (string) $cached['ip'];
    }
    $ip = '';
    if (function_exists('curl_init')) {
        $ch = curl_init('https://api.ipify.org?format=json');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 3);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 200 && $resp) {
            $d = json_decode($resp, true);
            if (!empty($d['ip']) && filter_var($d['ip'], FILTER_VALIDATE_IP)) {
                $ip = (string) $d['ip'];
            }
        }
    }
    if ($ip === '' && !empty($_SERVER['SERVER_ADDR']) && filter_var($_SERVER['SERVER_ADDR'], FILTER_VALIDATE_IP)) {
        $ip = (string) $_SERVER['SERVER_ADDR'];
    }
    if ($ip === '' && !empty($_SERVER['HTTP_HOST'])) {
        $host = preg_replace('/:\d+$/', '', (string) $_SERVER['HTTP_HOST']);
        $resolved = @gethostbyname($host);
        if ($resolved && filter_var($resolved, FILTER_VALIDATE_IP)) {
            $ip = $resolved;
        }
    }
    if ($ip !== '') {
        @file_put_contents($cacheFile, json_encode(['ip' => $ip, 'updatedAt' => time()]), LOCK_EX);
    }
    return $ip;
}

function renderLogoSvg($suffix = 'main')
{
    $gradId = 'bgGradLogo_' . preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $suffix);
    return '<div style="position:relative;width:100%;height:100%;">
    <svg viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg" style="width:100%;height:100%;display:block;border-radius:inherit;background:linear-gradient(135deg,#10b981 0%,#059669 60%,#047857 100%);">
        <defs><linearGradient id="' . $gradId . '" x1="0" y1="0" x2="100" y2="100" gradientUnits="userSpaceOnUse">
            <stop offset="0%" stop-color="#10b981"/><stop offset="60%" stop-color="#059669"/><stop offset="100%" stop-color="#047857"/>
        </linearGradient></defs>
        <rect width="100" height="100" rx="22" fill="url(#' . $gradId . ')"/>
        <rect x="1" y="1" width="98" height="98" rx="21" stroke="rgba(255,255,255,0.22)" stroke-width="1.5"/>
        <path d="M50 4L92 26V74L50 96L8 74V26L50 4Z" stroke="#ffffff" stroke-width="6.5" stroke-linejoin="round"/>
        <path d="M22 62V70L32 75.5V56L22 62Z" fill="rgba(255,255,255,0.9)"/>
        <path d="M38 48V72L56 81.5V38L38 48Z" fill="#ffffff"/>
        <path d="M38 48L56 38L74 48L56 58L38 48Z" fill="#ffffff" opacity="0.95"/>
        <path d="M60 32V63L72 69V25.5L60 32Z" fill="#d1fae5"/>
        <circle cx="50" cy="18" r="6.5" fill="#ffffff"/>
    </svg>
    <span style="position:absolute;right:-5px;bottom:-5px;width:44%;height:44%;min-width:16px;min-height:16px;border-radius:7px;background:linear-gradient(135deg,#2563eb,#1d4ed8);border:2px solid var(--bg);display:flex;align-items:center;justify-content:center;box-shadow:0 3px 8px rgba(0,0,0,0.4);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#ffffff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="width:72%;height:72%;display:block;">
            <path d="M2 15h20"/>
            <path d="M5 15V8"/>
            <path d="M19 15V8"/>
            <path d="M5 10c3.5 3 10.5 3 14 0"/>
            <path d="M2 15c2.5 0 3.5 3 6 3"/>
            <path d="M22 15c-2.5 0-3.5 3-6 3"/>
            <path d="M9 15v3"/>
            <path d="M15 15v3"/>
        </svg>
    </span>
</div>';
}
?>
<!DOCTYPE html>
<html lang="ko" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?php echo htmlspecialchars($privacy['siteTitle'], ENT_QUOTES, 'UTF-8'); ?></title>
    <script>
        (function(){
            var t = localStorage.getItem('ipick_bridge_theme') || 'dark';
            document.documentElement.setAttribute('data-theme', t);
        })();
    </script>
    <style>
        :root, [data-theme="dark"] {
            --bg: #0b1120;
            --bg-grad: radial-gradient(circle at top right, #172554 0%, #0b1120 48%);
            --sidebar-bg: rgba(15, 23, 42, 0.94);
            --card: #111827;
            --card-head: rgba(30, 41, 59, 0.6);
            --table-head: rgba(15, 23, 42, 0.65);
            --row-hover: rgba(59, 130, 246, 0.08);
            --hero-bg: linear-gradient(135deg, rgba(16, 185, 129, 0.12) 0%, rgba(59, 130, 246, 0.12) 100%);
            --border: #263248;
            --text: #f1f5f9;
            --muted: #94a3b8;
            --blue: #3b82f6;
            --green: #10b981;
            --pos-text: #34d399;
            --neg-text: #f87171;
            --grid-line: rgba(148, 163, 184, 0.14);
            --tooltip-bg: rgba(15, 23, 42, 0.96);
            --tooltip-border: #334155;
            --tooltip-shadow: 0 12px 28px rgba(0, 0, 0, 0.45);
        }
        [data-theme="light"] {
            --bg: #f1f5f9;
            --bg-grad: radial-gradient(circle at top right, #dbeafe 0%, #f1f5f9 55%);
            --sidebar-bg: rgba(255, 255, 255, 0.96);
            --card: #ffffff;
            --card-head: #f8fafc;
            --table-head: #f1f5f9;
            --row-hover: rgba(37, 99, 235, 0.06);
            --hero-bg: linear-gradient(135deg, rgba(16, 185, 129, 0.1) 0%, rgba(37, 99, 235, 0.09) 100%);
            --border: #cbd5e1;
            --text: #0f172a;
            --muted: #475569;
            --blue: #2563eb;
            --green: #059669;
            --pos-text: #059669;
            --neg-text: #dc2626;
            --grid-line: rgba(100, 116, 139, 0.16);
            --tooltip-bg: rgba(255, 255, 255, 0.98);
            --tooltip-border: #cbd5e1;
            --tooltip-shadow: 0 12px 28px rgba(15, 23, 42, 0.14);
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: var(--bg-grad);
            background-color: var(--bg);
            color: var(--text);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Noto Sans KR", sans-serif;
            min-height: 100vh;
            transition: background-color 0.2s, color 0.2s;
        }
        .app-shell { display: flex; min-height: 100vh; }

        /* Desktop Sidebar */
        .sidebar {
            width: 248px;
            flex-shrink: 0;
            background: var(--sidebar-bg);
            border-right: 1px solid var(--border);
            padding: 1.25rem 1rem;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: sticky;
            top: 0;
            height: 100vh;
        }
        .brand-row { display: flex; align-items: center; justify-content: space-between; gap: 0.6rem; margin-bottom: 1.5rem; }
        .brand-left { display: flex; align-items: center; gap: 0.65rem; min-width: 0; }
        .logo-box { width: 38px; height: 38px; flex-shrink: 0; border-radius: 10px; overflow: visible; }
        .brand-name { font-weight: 800; font-size: 0.98rem; line-height: 1.2; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .brand-sub { font-size: 0.72rem; color: var(--muted); }
        .theme-emoji-btn {
            width: 36px; height: 36px; border-radius: 10px; border: 1px solid var(--border);
            background: var(--card); color: var(--text); font-size: 1.1rem; cursor: pointer;
            display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;
            transition: transform 0.15s, border-color 0.15s;
        }
        .theme-emoji-btn:hover { transform: scale(1.06); border-color: var(--blue); }
        .nav-list { display: flex; flex-direction: column; gap: 0.35rem; }
        .nav-item {
            display: flex; align-items: center; gap: 0.65rem;
            padding: 0.65rem 0.85rem; border-radius: 10px;
            border: 1px solid transparent; background: transparent;
            color: var(--muted); text-decoration: none; font-size: 0.88rem; font-weight: 600; cursor: pointer;
            width: 100%; text-align: left; transition: all 0.15s;
        }
        .nav-item:hover { background: var(--row-hover); color: var(--text); }
        .nav-item.active { background: var(--blue); color: #fff; }
        .sidebar-foot { font-size: 0.75rem; color: var(--muted); border-top: 1px solid var(--border); padding-top: 0.85rem; }

        /* Mobile Topbar & Bottom Nav */
        .mobile-topbar { display: none; }
        .mobile-bottom-nav { display: none; }

        /* Main Content */
        .main-content { flex: 1; min-width: 0; padding: 1.5rem 1.75rem 3rem; max-width: 1180px; margin: 0 auto; width: 100%; }

        /* Intro Hero Banner */
        .hero-card {
            background: var(--hero-bg);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 1.35rem 1.5rem;
            margin-bottom: 1.25rem;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
        }
        .hero-left { display: flex; align-items: center; gap: 1rem; min-width: 0; }
        .hero-logo { width: 54px; height: 54px; flex-shrink: 0; border-radius: 14px; overflow: visible; box-shadow: 0 8px 20px rgba(16, 185, 129, 0.25); }
        .hero-badge { display: inline-flex; align-items: center; gap: 0.35rem; font-size: 0.72rem; font-weight: 700; padding: 0.2rem 0.55rem; border-radius: 999px; background: rgba(16, 185, 129, 0.15); color: var(--pos-text); margin-bottom: 0.3rem; }
        .hero-title { margin: 0; font-size: 1.32rem; font-weight: 800; display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
        .hero-desc { margin: 0.25rem 0 0; font-size: 0.85rem; color: var(--muted); }
        .hero-pills { display: flex; gap: 0.5rem; flex-wrap: wrap; }
        .hero-pill { font-size: 0.76rem; padding: 0.35rem 0.65rem; border-radius: 8px; background: var(--card); border: 1px solid var(--border); color: var(--muted); font-weight: 600; }

        .admin-pill { font-size: 0.72rem; padding: 0.18rem 0.5rem; border-radius: 999px; background: rgba(16, 185, 129, 0.15); color: var(--pos-text); border: 1px solid rgba(16, 185, 129, 0.35); }
        .ticker-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 0.85rem; margin-bottom: 1.25rem; }
        .ticker-card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 0.95rem 1.1rem; display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; }
        .ticker-name { font-size: 0.8rem; color: var(--muted); font-weight: 600; }
        .ticker-price { font-size: 1.18rem; font-weight: 700; margin-top: 0.2rem; }
        .ticker-chg { font-size: 0.82rem; font-weight: 700; padding: 0.25rem 0.55rem; border-radius: 6px; white-space: nowrap; }
        .up { color: var(--pos-text); background: rgba(16, 185, 129, 0.12); }
        .down { color: var(--neg-text); background: rgba(239, 68, 68, 0.12); }

        .summary-grid { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 0.85rem; margin-bottom: 1.25rem; }
        .stat-card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 1rem; }
        .stat-label { font-size: 0.78rem; color: var(--muted); }
        .stat-val { font-size: 1.15rem; font-weight: 700; margin-top: 0.35rem; }
        .stat-sub { font-size: 0.75rem; color: var(--muted); margin-top: 0.25rem; }
        .pos { color: var(--pos-text); }
        .neg { color: var(--neg-text); }
        .blind-mask { display: inline-block; filter: blur(4px); opacity: 0.55; user-select: none; letter-spacing: 1px; }

        .chart-card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 1rem 1.2rem; margin-bottom: 1.25rem; }
        .chart-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 0.75rem; margin-bottom: 0.75rem; }
        .chart-title { font-size: 0.98rem; font-weight: 700; }
        .chart-sub { font-size: 0.78rem; color: var(--muted); margin-top: 0.15rem; }
        .tabs { display: flex; gap: 0.4rem; flex-wrap: wrap; }
        .tab {
            padding: 0.42rem 0.85rem; border-radius: 8px; border: 1px solid var(--border);
            background: var(--card); color: var(--muted); text-decoration: none; font-size: 0.82rem; font-weight: 600; cursor: pointer;
        }
        .tab.active { background: var(--blue); border-color: var(--blue); color: #fff; }
        .chart-wrap { position: relative; width: 100%; height: 230px; }
        canvas#pnlChart { width: 100%; height: 100%; display: block; cursor: crosshair; }

        .journal-toolbar {
            display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center;
            gap: 0.75rem; background: var(--card); border: 1px solid var(--border);
            border-radius: 12px; padding: 0.85rem 1rem; margin-bottom: 1rem;
        }
        .toolbar-group { display: flex; flex-wrap: wrap; align-items: center; gap: 0.4rem; }
        .date-range-wrap { display: inline-flex; align-items: center; gap: 0.35rem; flex-wrap: wrap; }
        .date-input {
            padding: 0.36rem 0.55rem; border-radius: 8px; border: 1px solid var(--border);
            background: var(--bg); color: var(--text); font-size: 0.78rem; font-family: inherit;
        }
        .sort-btn {
            display: inline-flex; align-items: center; gap: 0.25rem;
            padding: 0.38rem 0.68rem; border-radius: 8px; border: 1px solid var(--border);
            background: var(--card-head); color: var(--muted); font-size: 0.78rem; font-weight: 600; cursor: pointer;
            transition: all 0.14s ease;
        }
        .sort-btn.active { background: rgba(59, 130, 246, 0.16); border-color: var(--blue); color: var(--blue); }
        .journal-list { display: flex; flex-direction: column; gap: 0.85rem; }
        .journal-card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; overflow: hidden; }
        .journal-head { padding: 0.95rem 1.2rem; background: var(--card-head); display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 0.75rem; cursor: pointer; user-select: none; }
        .journal-date { font-size: 1rem; font-weight: 700; display: flex; align-items: center; gap: 0.45rem; }
        .journal-chevron { font-size: 0.72rem; color: var(--muted); transition: transform 0.15s ease; display: inline-block; }
        .journal-card.is-open .journal-chevron { transform: rotate(90deg); color: var(--blue); }
        .journal-meta { display: flex; gap: 0.85rem; align-items: center; font-size: 0.84rem; color: var(--muted); flex-wrap: wrap; }
        .journal-load-wrap { display: flex; justify-content: center; align-items: center; padding: 0.85rem 0 0.25rem; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 0.83rem; }
        th, td { padding: 0.68rem 0.85rem; text-align: left; border-top: 1px solid var(--border); white-space: nowrap; }
        th { color: var(--muted); font-weight: 600; background: var(--table-head); }
        th.sortable-th { cursor: pointer; user-select: none; transition: color 0.12s ease; }
        th.sortable-th:hover { color: var(--text); }
        th.sortable-th.active { color: var(--blue); }
        th.sortable-th .th-dir { font-size: 0.68rem; margin-left: 0.25rem; }
        tbody tr { transition: background-color 0.12s; }
        tbody tr:hover { background: var(--row-hover); }
        .badge { display: inline-block; padding: 0.18rem 0.5rem; border-radius: 999px; font-size: 0.72rem; font-weight: 700; }
        .badge-real { background: rgba(59, 130, 246, 0.18); color: #60a5fa; }
        .badge-demo { background: rgba(245, 158, 11, 0.18); color: #d97706; }
        .sym-ko { font-weight: 700; font-size: 0.88rem; color: var(--text); line-height: 1.25; }
        .sym-code { font-size: 0.72rem; color: var(--muted); line-height: 1.2; margin-top: 0.1rem; }
        .eval-main { font-weight: 400; font-size: 0.86rem; color: var(--text); line-height: 1.25; }
        .eval-pnl { font-weight: 600; font-size: 0.78rem; line-height: 1.2; margin-top: 0.1rem; }

        .wallet-panel { margin:1rem 0; }
        .wallet-auth[hidden] { display:none; }
        .wallet-heading { display:flex; justify-content:space-between; align-items:center; gap:1rem; margin-bottom:1.2rem; }
        .wallet-heading h2 { margin:.3rem 0; font-size:1.5rem; } .wallet-heading p,.wallet-auth p,.wallet-list-head p { margin:.35rem 0 0; color:var(--muted); font-size:.84rem; }
        .wallet-eyebrow { color:#10b981; font-size:.72rem; font-weight:800; letter-spacing:.08em; } .wallet-badge { border:1px solid var(--border); padding:.45rem .7rem; border-radius:999px; font-size:.75rem; color:var(--muted); white-space:nowrap; }
        .wallet-auth { display:flex; justify-content:space-between; align-items:center; gap:1rem; padding:1.2rem; border:1px solid var(--border); border-radius:14px; background:var(--card); }
        #wallet-form { display:flex; gap:.5rem; align-items:stretch; } #wallet-form input[type=password] { min-width:0; padding:.65rem .75rem; color:var(--text); background:var(--card-head); border:1px solid var(--border); border-radius:8px; }
        .wallet-status { color:var(--muted); font-size:.83rem; margin:1rem 0; } .wallet-overview { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:.8rem; }
        .wallet-summary { display:flex; flex-direction:column; gap:.45rem; padding:1.1rem; border:1px solid var(--border); border-radius:14px; background:var(--card); } .wallet-summary span,.wallet-summary small { color:var(--muted); font-size:.78rem; } .wallet-summary strong { font-size:1.25rem; overflow-wrap:anywhere; }
        .wallet-list-head { margin:1.5rem 0 .8rem; } .wallet-list-head h3 { margin:0; } .wallet-assets { display:grid; gap:.6rem; } .wallet-asset { display:grid; grid-template-columns:1.2fr repeat(5,1fr); align-items:center; gap:.7rem; padding:1rem; border:1px solid var(--border); border-radius:12px; background:var(--card); }
        .wallet-asset strong,.wallet-asset span { display:block; overflow-wrap:anywhere; } .wallet-asset span { color:var(--muted); font-size:.74rem; margin-bottom:.25rem; } .wallet-asset strong { font-size:.88rem; } .wallet-sr-only { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0,0,0,0); }
        @media(max-width:700px) { .wallet-heading { align-items:flex-start; } .wallet-auth { flex-direction:column; align-items:stretch; } #wallet-form input[type=password] { flex:1; width:1px; } .wallet-overview { grid-template-columns:1fr 1fr; } .wallet-summary:last-child { grid-column:1 / -1; } .wallet-asset { grid-template-columns:1fr 1fr; } }
        .settings-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:1rem; align-items:start; margin:1rem 0; }
        .settings-grid .settings-card { width:100%; min-width:0; max-width:none; margin:0; overflow-wrap:anywhere; }
        .settings-card .check-row > div { min-width:0; }
        #bridge-update-form button { min-height:42px; min-width:0; }
        .wallet-asset > div, .wallet-summary, .ticker-card > div, .hero-left > div { min-width:0; }
        .stat-card, .ticker-card, .journal-toolbar, .chart-card, .wallet-asset { min-width:0; overflow-wrap:anywhere; }
        .table-wrap { max-width:100%; overscroll-behavior-x:contain; }
        #bridge-update-notice { width:min(340px, calc(100vw - 2rem)); overflow-wrap:anywhere; }
        @media (max-width: 980px) { .settings-grid { grid-template-columns:minmax(0,1fr); } }
        @media (max-width: 480px) { .wallet-overview, .wallet-asset { grid-template-columns:repeat(2,minmax(0,1fr)); } #bridge-update-form button { flex:1 1 100% !important; } }
        .panel-box { max-width: 560px; margin: 1rem auto; background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 1.5rem; }
        @media (max-width: 480px) { .panel-box { padding:1rem; } }
        .form-row { margin-bottom: 0.9rem; }
        .form-row label.txt { display: block; font-size: 0.82rem; color: var(--muted); margin-bottom: 0.3rem; font-weight: 600; }
        .form-row input[type="text"], .form-row input[type="password"] {
            width: 100%; padding: 0.6rem 0.75rem; border-radius: 8px; border: 1px solid var(--border); background: var(--bg); color: var(--text);
        }
        .check-row { display: flex; align-items: flex-start; gap: 0.6rem; padding: 0.65rem 0.75rem; border: 1px solid var(--border); border-radius: 8px; margin-bottom: 0.6rem; background: var(--card-head); cursor: pointer; }
        .check-row input { margin-top: 0.2rem; }
        .btn-primary { width: 100%; padding: 0.7rem; border-radius: 8px; border: none; background: var(--blue); color: #fff; font-weight: 700; cursor: pointer; }
        .empty { background: var(--card); border: 1px dashed var(--border); border-radius: 12px; padding: 2.5rem 1rem; text-align: center; color: var(--muted); }

        #customTooltip {
            position: fixed; pointer-events: none; z-index: 9999; display: none;
            min-width: 190px; max-width: 280px; padding: 0.65rem 0.8rem; border-radius: 10px;
            background: var(--tooltip-bg); border: 1px solid var(--tooltip-border); box-shadow: var(--tooltip-shadow);
            color: var(--text); font-size: 0.78rem; line-height: 1.45; backdrop-filter: blur(8px);
        }
        #customTooltip .tt-title { font-weight: 700; font-size: 0.84rem; margin-bottom: 0.3rem; border-bottom: 1px solid var(--border); padding-bottom: 0.25rem; }
        #customTooltip .tt-row { display: flex; justify-content: space-between; gap: 0.75rem; }
        #customTooltip .tt-lbl { color: var(--muted); }

        @media (max-width: 1024px) {
            .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 768px) {
            .sidebar { display: none; }
            .app-shell { flex-direction: column; }
            .mobile-topbar {
                display: flex; align-items: center; justify-content: space-between;
                padding: 0.75rem 1rem; background: var(--sidebar-bg);
                border-bottom: 1px solid var(--border); position: sticky; top: 0; z-index: 40;
                backdrop-filter: blur(10px);
            }
            .main-content { padding: 1rem 0.85rem 5.5rem; }
            .ticker-grid { grid-template-columns: 1fr; gap: 0.65rem; }
            .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.65rem; }
            .hero-card { padding: 1rem; }
            .hero-title { font-size: 1.1rem; }
            .chart-wrap { height: 195px; }
            .mobile-bottom-nav {
                display: grid;
                grid-template-columns: repeat(4, 1fr);
                position: fixed; left: 0; right: 0; bottom: 0; z-index: 50;
                background: var(--sidebar-bg);
                border-top: 1px solid var(--border);
                padding: 0.4rem 0.35rem calc(0.45rem + env(safe-area-inset-bottom));
                backdrop-filter: blur(12px);
            }
            .m-nav-btn {
                display: flex; flex-direction: column; align-items: center; justify-content: center;
                gap: 0.15rem; padding: 0.35rem 0.2rem; border-radius: 8px;
                color: var(--muted); text-decoration: none; font-size: 0.72rem; font-weight: 600;
            }
            .m-nav-btn.active { color: var(--blue); background: rgba(59, 130, 246, 0.12); }
            .m-nav-icon { font-size: 1.05rem; line-height: 1; }
        }
    </style>
</head>
<body>
<div id="customTooltip"></div>
<?php if ($showSettings && $isLoggedIn):
    $savedAutoState = @json_decode((string) @file_get_contents(__DIR__ . '/data/auto_update_state.json'), true);
    $savedAutoNotice = BridgeUpdater::getValidNotice($savedAutoState);
?>
<div id="bridge-update-notice" role="status" aria-live="polite" hidden style="position:fixed; top:1rem; right:1rem; z-index:1000; max-width:min(340px, calc(100vw - 2rem)); padding:0.9rem 1rem; border:1px solid var(--border); border-radius:12px; background:var(--card-head); color:var(--text); box-shadow:0 8px 24px rgba(0,0,0,.2);">
    <button type="button" id="bridge-update-notice-close" aria-label="알림 닫기" style="float:right; margin-left:1rem; background:none; border:0; color:inherit; font-size:1.1rem; cursor:pointer;">×</button>
    <strong id="bridge-update-notice-message"></strong>
    <div id="bridge-update-notice-version" style="font-size:0.8rem; color:var(--muted); margin-top:0.3rem;"></div>
</div>
<script>window.bridgeInitialUpdateNotice = <?php echo json_encode($savedAutoNotice, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>
<?php endif; ?>

<div class="app-shell">
    <!-- Desktop Left Sidebar -->
    <aside class="sidebar">
        <div>
            <div class="brand-row">
                <div class="brand-left">
                    <div class="logo-box"><?php echo renderLogoSvg('sidebar'); ?></div>
                    <div style="min-width:0;">
                        <div class="brand-name">크립토아이봇</div>
                        <div class="brand-sub">Trading Bridge</div>
                    </div>
                </div>
                <button type="button" class="theme-emoji-btn js-theme-toggle" title="라이트/다크 테마 전환">☀️</button>
            </div>

            <nav class="nav-list">
                <?php if (!$hideDemo && !$hideReal): ?>
                    <a href="?mode=real" class="nav-item <?php echo (!$showSettings && !$showWallet && $modeFilter === 'real') ? 'active' : ''; ?>">💎 실전매매</a>
                    <a href="?mode=demo" class="nav-item <?php echo (!$showSettings && !$showWallet && $modeFilter === 'demo') ? 'active' : ''; ?>">🧪 모의거래</a>
                <?php elseif (!$hideDemo || !$hideReal): ?>
                    <a href="?mode=<?php echo $effectiveMode; ?>" class="nav-item <?php echo (!$showSettings && !$showWallet) ? 'active' : ''; ?>">📊 거래내역</a>
                <?php endif; ?>
                <?php if ($isLoggedIn): ?>
                    <a href="?wallet=1" class="nav-item <?php echo $showWallet ? 'active' : ''; ?>">👛 내 지갑</a>
                    <a href="?settings=1" class="nav-item <?php echo $showSettings ? 'active' : ''; ?>">⚙️ 개인 설정</a>
                    <form method="POST" class="bridge-logout-form" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <button type="submit" name="logout" value="1" class="nav-item">🚪 로그아웃</button>
                    </form>
                <?php else: ?>
                    <a href="?settings=1" class="nav-item <?php echo $showSettings ? 'active' : ''; ?>">⚙️ 설정</a>
                <?php endif; ?>
            </nav>
        </div>
        <div class="sidebar-foot">
            Crypto iBot Bridge v<?php echo htmlspecialchars(BridgeUpdater::getCurrentVersion(), ENT_QUOTES, 'UTF-8'); ?>
        </div>
    </aside>

    <!-- Mobile Sticky Topbar -->
    <header class="mobile-topbar">
        <div class="brand-left">
            <div class="logo-box" style="width:32px;height:32px;"><?php echo renderLogoSvg('mobile'); ?></div>
            <div>
                <div class="brand-name" style="font-size:0.92rem;">크립토아이봇 일지</div>
                <div class="brand-sub" style="font-size:0.68rem;">Trading History</div>
            </div>
        </div>
        <div style="display:flex; align-items:center; gap:0.45rem;">
            <button type="button" class="theme-emoji-btn js-theme-toggle" style="width:34px;height:34px;" title="라이트/다크 테마 전환">☀️</button>
        </div>
    </header>

    <!-- Main Content -->
    <main class="main-content">
        <!-- Intro Hero Banner -->
        <section class="hero-card">
            <div class="hero-left">
                <div class="hero-logo"><?php echo renderLogoSvg('hero'); ?></div>
                <div style="min-width:0;">
                    <div class="hero-badge">CRYPTO iBOT · TRADING HISTORY</div>
                    <h1 class="hero-title">
                        <?php echo htmlspecialchars($privacy['siteTitle'], ENT_QUOTES, 'UTF-8'); ?>
                        <?php if ($isLoggedIn): ?>
                            <span class="admin-pill"><?php echo $previewPublic ? '공개 미리보기' : '관리자'; ?></span>
                        <?php endif; ?>
                    </h1>
                    <p class="hero-desc"><?php echo htmlspecialchars($privacy['siteSubtitle'], ENT_QUOTES, 'UTF-8'); ?></p>
                </div>
            </div>
            <div class="hero-pills">
                <span class="hero-pill">📈 실시간 시세 연동</span>
                <span class="hero-pill">📒 실전·모의 통합 일지</span>
            </div>
        </section>

        <!-- Live BTC / ETH / XRP Ticker -->
        <div class="ticker-grid" id="tickerGrid">
            <?php
            $names = ['KRW-BTC' => '비트코인 (BTC)', 'KRW-ETH' => '이더리움 (ETH)', 'KRW-XRP' => '리플 (XRP)'];
            $tickerMap = [];
            foreach ($tickers as $tk) { $tickerMap[$tk['market']] = $tk; }
            foreach ($names as $mkt => $label):
                $tk = $tickerMap[$mkt] ?? null;
                $price = $tk ? number_format((float) $tk['trade_price']) . '원' : '-';
                $rate = $tk ? round(((float) $tk['signed_change_rate']) * 100, 2) : 0;
                $cls = $rate >= 0 ? 'up' : 'down';
                $sign = $rate > 0 ? '+' : '';
            ?>
            <div class="ticker-card" data-market="<?php echo $mkt; ?>">
                <div>
                    <div class="ticker-name"><?php echo $label; ?></div>
                    <div class="ticker-price"><?php echo $price; ?></div>
                </div>
                <div class="ticker-chg <?php echo $cls; ?>"><?php echo $sign . number_format($rate, 2); ?>%</div>
            </div>
            <?php endforeach; ?>
        </div>

        <?php if ($showWallet): ?>
            <section class="wallet-panel" aria-labelledby="wallet-title">
                <div class="wallet-heading"><div><span class="wallet-eyebrow">UPBIT WALLET</span><h2 id="wallet-title">내 지갑</h2><p>브릿지에 연결된 업비트 실전 자산을 확인합니다.</p></div><span class="wallet-badge">🔒 로그인 전용</span></div>
                <div class="wallet-auth" id="wallet-unlock" <?php echo $walletUnlocked ? 'hidden' : ''; ?>>
                    <div><strong>지갑 잔고 조회</strong><p>기존 로그인 세션이거나 로그인 암호와 복호화 암호가 다르면 로그인 중 한 번 입력해 주세요.</p></div>
                    <form id="wallet-form" autocomplete="off"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="wallet_balance" value="1"><label class="wallet-sr-only" for="wallet-passphrase">복호화 암호</label><input id="wallet-passphrase" name="wallet_passphrase" type="password" autocomplete="off" placeholder="복호화 암호" required><button type="submit" class="btn-primary">잔고 조회</button></form>
                </div>
                <div style="margin:1rem 0 1.2rem;padding:1rem 1.1rem;border:1px solid var(--border);border-radius:12px;background:var(--card-head);">
                    <strong style="font-size:.92rem;">미니앱 자동 갱신 주소</strong>
                    <?php if ($feedUrlDash !== null): ?>
                        <p style="margin:.35rem 0 .6rem;color:var(--muted);font-size:.82rem;">이 주소를 아는 사람은 잔고를 볼 수 있으니 공유하지 마세요.</p>
                        <div style="display:flex;gap:.5rem;align-items:stretch;">
                            <input id="feed-url-field" type="text" readonly value="<?php echo htmlspecialchars($feedUrlDash, ENT_QUOTES, 'UTF-8'); ?>" style="flex:1;min-width:0;padding:.55rem .7rem;border-radius:8px;border:1px solid var(--border);background:var(--bg);color:var(--text);font-size:.8rem;">
                            <button type="button" class="btn-primary" style="width:auto;padding:.55rem .9rem;font-size:.85rem;" onclick="var f=document.getElementById('feed-url-field');f.select();if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(f.value);this.textContent='복사됨';}">복사</button>
                        </div>
                    <?php else: ?>
                        <p style="margin:.35rem 0 0;color:var(--muted);font-size:.82rem;">아직 만들어지지 않았습니다. utils/feed_setup.php 를 열어 복호화 암호를 한 번 넣으면 자동으로 만들어집니다.</p>
                    <?php endif; ?>
                </div>
                <p id="wallet-status" role="status" aria-live="polite" class="wallet-status"><?php echo $walletUnlocked ? '지갑을 불러오는 중입니다.' : '복호화 암호를 입력하면 보유 자산을 확인할 수 있습니다.'; ?></p>
                <div id="wallet-content" hidden>
                    <div class="wallet-overview"><div class="wallet-summary"><span>보유 원화</span><strong id="wallet-krw">—</strong><small>주문 중인 금액 포함</small></div><div class="wallet-summary"><span>추정 총자산</span><strong id="wallet-total">—</strong><small id="wallet-total-note">원화 및 원화 환산 가능 자산 기준</small></div><div class="wallet-summary"><span>조회 시각</span><strong id="wallet-time">—</strong><small>업비트 응답 기준</small></div></div>
                    <div class="wallet-list-head"><div><h3>보유 자산</h3><p>사용 가능 수량과 주문 중인 수량을 함께 표시합니다.</p></div></div>
                    <div id="wallet-assets" class="wallet-assets"></div>
                </div>
            </section>
        <?php elseif ($showSettings): ?>
            <?php if (!$isLoggedIn): ?>
                <div class="panel-box">
                    <h3 style="margin-top:0;">대시보드 관리자 로그인</h3>
                    <p style="font-size:0.84rem; color:var(--muted);">브릿지 설치 시 지정한 관리 아이디와 비밀번호를 입력하세요.</p>
                    <?php if ($loginError): ?>
                        <div style="color:var(--neg-text); font-size:0.84rem; margin-bottom:0.75rem;"><?php echo htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8'); ?></div>
                    <?php endif; ?>
                    <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="redirect_settings" value="1">
                        <div class="form-row">
                            <label class="txt">관리 아이디</label>
                            <input type="text" name="dash_user" required>
                        </div>
                        <div class="form-row">
                            <label class="txt">비밀번호</label>
                            <input type="password" name="dash_pass" required>
                        </div>
                        <button type="submit" name="dash_login" class="btn-primary">로그인</button>
                    </form>
                </div>
            <?php else: ?>
                <div class="settings-grid">
                <div class="panel-box settings-card">
                    <h3 style="margin-top:0;">개인 프라이버시 및 홈페이지 설정</h3>
                    <p style="font-size:0.84rem; color:var(--muted);">외부 방문자에게 금액을 가리거나 수익률만 표시하도록 설정할 수 있습니다.</p>
                    <?php if ($saveMessage): ?>
                        <div style="padding:0.65rem 0.8rem; border-radius:8px; background:rgba(16,185,129,0.15); color:var(--pos-text); font-size:0.84rem; margin-bottom:0.9rem;">
                            <?php echo htmlspecialchars($saveMessage, ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                    <?php endif; ?>
                    <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <div class="form-row">
                            <label class="txt">홈페이지 제목</label>
                            <input type="text" name="siteTitle" value="<?php echo htmlspecialchars($privacy['siteTitle'], ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                        <div class="form-row">
                            <label class="txt">소개 문구</label>
                            <input type="text" name="siteSubtitle" value="<?php echo htmlspecialchars($privacy['siteSubtitle'], ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                        <label class="check-row">
                            <input type="checkbox" name="hideTotalSummaryAmounts" value="1" <?php echo !empty($privacy['hideTotalSummaryAmounts']) ? 'checked' : ''; ?>>
                            <div>
                                <strong>누적/기간별 총 손익 금액 블라인드 (수익률만 표기)</strong>
                                <div style="font-size:0.78rem; color:var(--muted);">오늘·이번주·이번달·올해 손익에서 원(KRW) 금액을 가리고 수익률(%)만 공개합니다.</div>
                            </div>
                        </label>
                        <label class="check-row">
                            <input type="checkbox" name="hideTradeAmounts" value="1" <?php echo !empty($privacy['hideTradeAmounts']) ? 'checked' : ''; ?>>
                            <div>
                                <strong>개별 매매일지 금액·수량 블라인드</strong>
                                <div style="font-size:0.78rem; color:var(--muted);">종목과 수익률(%)만 공개하고 진입가·수량·수익금은 *** 처리합니다.</div>
                            </div>
                        </label>
                        <label class="check-row">
                            <input type="checkbox" name="hideDemoTrades" value="1" <?php echo !empty($privacy['hideDemoTrades']) ? 'checked' : ''; ?>>
                            <div>
                                <strong>공개 화면에서 모의거래 내역 숨김</strong>
                                <div style="font-size:0.78rem; color:var(--muted);">로그인하지 않은 외부 방문자에게는 모의거래 기록을 표시하지 않습니다.</div>
                            </div>
                        </label>
                        <label class="check-row">
                            <input type="checkbox" name="hideRealTrades" value="1" <?php echo !empty($privacy['hideRealTrades']) ? 'checked' : ''; ?>>
                            <div>
                                <strong>공개 화면에서 실전매매 내역 숨김</strong>
                                <div style="font-size:0.78rem; color:var(--muted);">로그인하지 않은 외부 방문자에게는 실전매매 기록을 표시하지 않습니다.</div>
                            </div>
                        </label>
                        <label class="check-row">
                            <input type="checkbox" name="requireLoginForAll" value="1" <?php echo !empty($privacy['requireLoginForAll']) ? 'checked' : ''; ?>>
                            <div>
                                <strong>매매일지 전체 비공개 (로그인 시에만 열람)</strong>
                                <div style="font-size:0.78rem; color:var(--muted);">외부 방문자에게는 시세만 보이고 매매일지는 로그인 후에만 표시됩니다.</div>
                            </div>
                        </label>
                        <button type="submit" name="save_privacy" class="btn-primary" style="margin-top:0.5rem;">프라이버시 설정 저장</button>
                    </form>

                </div>
                <div class="panel-box settings-card">
                    <div>
                        <?php
                        $autoUpdateState = @json_decode((string) @file_get_contents(__DIR__ . '/data/auto_update_state.json'), true);
                        if (is_array($autoUpdateState) && !empty($autoUpdateState['lastAttempt'])):
                            $autoLabels = ['updated' => '업데이트 완료', 'current' => '최신 버전', 'error' => '확인 실패', 'checking' => '확인 중'];
                        ?>
                        <p style="font-size:0.82rem; color:var(--muted);">자동 확인: <?php echo htmlspecialchars($autoLabels[$autoUpdateState['result'] ?? ''] ?? '확인 중', ENT_QUOTES, 'UTF-8'); ?> (<?php echo htmlspecialchars(date('Y-m-d H:i', (int) $autoUpdateState['lastAttempt']), ENT_QUOTES, 'UTF-8'); ?>)
                        <?php if (!empty($autoUpdateState['error'])): ?> — <?php echo htmlspecialchars($autoUpdateState['error'], ENT_QUOTES, 'UTF-8'); ?><?php endif; ?></p>
                        <?php endif; ?>
                        <h4 style="margin:0 0 0.4rem;">브릿지 자동 업그레이드 (현재 v<span id="bridge-current-version"><?php echo htmlspecialchars(BridgeUpdater::getCurrentVersion(), ENT_QUOTES, 'UTF-8'); ?></span>)</h4>
                        <p style="font-size:0.8rem; color:var(--muted); margin:0 0 0.85rem;">
                            GitHub(<code>sailormk2/crypto_bridge</code>)에서 최신 브릿지 코드만 안전하게 내려받아 갱신합니다. (<code>data/</code> 설정·매매일지는 유지됩니다.)
                        </p>
                        <div id="bridge-update-result" role="status" aria-live="polite" <?php echo ($updateMessage || $updateError) ? '' : 'hidden'; ?> style="padding:0.6rem 0.8rem; border-radius:8px; background:<?php echo $updateError ? 'rgba(239,68,68,0.15)' : 'rgba(16,185,129,0.15)'; ?>; color:var(<?php echo $updateError ? '--neg-text' : '--pos-text'; ?>); font-size:0.82rem; margin-bottom:0.75rem;">
                            <?php echo htmlspecialchars($updateError ?: $updateMessage, ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                        <form id="bridge-update-form" method="POST" style="display:flex; gap:0.6rem; flex-wrap:wrap;">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" name="check_update" value="1" class="tab" style="flex:1;">최신 버전 확인</button>
                            <button type="submit" name="run_update" value="1" class="btn-primary" style="flex:1;">최신 버전으로 자동 업데이트</button>
                        </form>
                    </div>

                    <div style="margin-top:1.5rem; padding-top:1.25rem; border-top:1px solid var(--border);">
                        <h4 style="margin:0 0 0.4rem;">Upbit API 키 갱신 (만료·재발급 시)</h4>
                        <p style="font-size:0.8rem; color:var(--muted); margin:0 0 0.85rem;">
                            기존 Bridge 연결키와 매매일지는 그대로 유지한 채 업비트 API 키만 새로 암호화해 교체합니다.
                        </p>
                        <?php $bridgeOutboundIp = getBridgeOutboundIp(); ?>
                        <div style="padding:0.75rem 0.85rem; border-radius:8px; border:1px solid var(--border); background:var(--card-head); margin-bottom:0.9rem;">
                            <div style="font-size:0.76rem; color:var(--muted); margin-bottom:0.3rem;">업비트 Open API 허용 IP 등록 주소 (현재 브릿지 서버 IP)</div>
                            <div style="display:flex; align-items:center; justify-content:space-between; gap:0.5rem; flex-wrap:wrap;">
                                <code id="bridgeServerIpCode" style="font-size:0.95rem; font-weight:700; color:var(--blue); letter-spacing:0.02em;"><?php echo htmlspecialchars($bridgeOutboundIp ?: '조회 실패', ENT_QUOTES, 'UTF-8'); ?></code>
                                <?php if ($bridgeOutboundIp !== ''): ?>
                                    <button type="button" class="tab" style="padding:0.3rem 0.65rem; font-size:0.76rem;" onclick="const ip=document.getElementById('bridgeServerIpCode').textContent.trim(); navigator.clipboard && navigator.clipboard.writeText(ip).then(()=>{this.textContent='복사됨!'; setTimeout(()=>{this.textContent='IP 복사';},1500);});">IP 복사</button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($keyUpdateMessage): ?>
                            <div style="padding:0.6rem 0.8rem; border-radius:8px; background:rgba(16,185,129,0.15); color:var(--pos-text); font-size:0.82rem; margin-bottom:0.75rem;">
                                <?php echo htmlspecialchars($keyUpdateMessage, ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($keyUpdateError): ?>
                            <div style="padding:0.6rem 0.8rem; border-radius:8px; background:rgba(239,68,68,0.15); color:var(--neg-text); font-size:0.82rem; margin-bottom:0.75rem;">
                                <?php echo htmlspecialchars($keyUpdateError, ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                        <?php endif; ?>
                        <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                            <div class="form-row">
                                <label class="txt">기존 복호화 암호 (Passphrase)</label>
                                <input type="password" name="key_passphrase" placeholder="설치 시 지정한 Passphrase" required>
                            </div>
                            <div class="form-row">
                                <label class="txt">새 Upbit Access Key</label>
                                <input type="text" name="new_upbit_key" placeholder="새 Access Key" required>
                            </div>
                            <div class="form-row">
                                <label class="txt">새 Upbit Secret Key</label>
                                <input type="password" name="new_upbit_secret" placeholder="새 Secret Key" required>
                            </div>
                            <button type="submit" name="update_upbit_keys" value="1" class="btn-primary">Upbit API 키 교체 저장</button>
                        </form>
                    </div>
                </div>
                </div>
            <?php endif; ?>
        <?php elseif (!$canViewJournal): ?>
            <div class="panel-box">
                <h3 style="margin-top:0;">비공개 매매일지</h3>
                <p style="font-size:0.84rem; color:var(--muted);">소유자가 매매일지를 비공개로 설정했습니다. 로그인 후 열람할 수 있습니다.</p>
                <?php if ($loginError): ?>
                    <div style="color:var(--neg-text); font-size:0.84rem; margin-bottom:0.75rem;"><?php echo htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="form-row">
                        <label class="txt">관리 아이디</label>
                        <input type="text" name="dash_user" required>
                    </div>
                    <div class="form-row">
                        <label class="txt">비밀번호</label>
                        <input type="password" name="dash_pass" required>
                    </div>
                    <button type="submit" name="dash_login" class="btn-primary">열람하기</button>
                </form>
            </div>
        <?php else: ?>
            <!-- Summary Cards -->
            <div class="summary-grid">
                <div class="stat-card">
                    <div class="stat-label">오늘 성과</div>
                    <?php if ($hideSummaryAmt): ?>
                        <div class="stat-val <?php echo ($summary['todayPnlPercent'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtPct($summary['todayPnlPercent'] ?? 0); ?></div>
                        <div class="stat-sub"><span class="blind-mask">••••••원</span></div>
                    <?php else: ?>
                        <div class="stat-val <?php echo ($summary['todayPnlAmount'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtKrw($summary['todayPnlAmount'] ?? 0); ?></div>
                        <div class="stat-sub">누적 수익률 <?php echo fmtPct($summary['todayPnlPercent'] ?? 0); ?></div>
                    <?php endif; ?>
                </div>
                <div class="stat-card">
                    <div class="stat-label">이번 주 성과</div>
                    <?php if ($hideSummaryAmt): ?>
                        <div class="stat-val <?php echo ($summary['weekPnlPercent'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtPct($summary['weekPnlPercent'] ?? 0); ?></div>
                        <div class="stat-sub"><span class="blind-mask">••••••원</span></div>
                    <?php else: ?>
                        <div class="stat-val <?php echo ($summary['weekPnlAmount'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtKrw($summary['weekPnlAmount'] ?? 0); ?></div>
                        <div class="stat-sub">누적 수익률 <?php echo fmtPct($summary['weekPnlPercent'] ?? 0); ?></div>
                    <?php endif; ?>
                </div>
                <div class="stat-card">
                    <div class="stat-label">이번 달 성과</div>
                    <?php if ($hideSummaryAmt): ?>
                        <div class="stat-val <?php echo ($summary['monthPnlPercent'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtPct($summary['monthPnlPercent'] ?? 0); ?></div>
                        <div class="stat-sub"><span class="blind-mask">••••••원</span></div>
                    <?php else: ?>
                        <div class="stat-val <?php echo ($summary['monthPnlAmount'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtKrw($summary['monthPnlAmount'] ?? 0); ?></div>
                        <div class="stat-sub">누적 수익률 <?php echo fmtPct($summary['monthPnlPercent'] ?? 0); ?></div>
                    <?php endif; ?>
                </div>
                <div class="stat-card">
                    <div class="stat-label">올해 누적 성과</div>
                    <?php if ($hideSummaryAmt): ?>
                        <div class="stat-val <?php echo ($summary['yearPnlPercent'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtPct($summary['yearPnlPercent'] ?? 0); ?></div>
                        <div class="stat-sub"><span class="blind-mask">••••••원</span></div>
                    <?php else: ?>
                        <div class="stat-val <?php echo ($summary['yearPnlAmount'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtKrw($summary['yearPnlAmount'] ?? 0); ?></div>
                        <div class="stat-sub">누적 수익률 <?php echo fmtPct($summary['yearPnlPercent'] ?? 0); ?></div>
                    <?php endif; ?>
                </div>
                <div class="stat-card">
                    <div class="stat-label">전체 승률 / 거래수</div>
                    <div class="stat-val"><?php echo ($summary['winRate'] ?? 0); ?>% <span style="font-size:0.85rem; color:var(--muted);">(<?php echo ($summary['totalTrades'] ?? 0); ?>건)</span></div>
                    <div class="stat-sub">총 수익률 <?php echo fmtPct($summary['totalPnlPercent'] ?? 0); ?></div>
                </div>
            </div>

            <!-- Visual PnL / Equity Curve Chart -->
            <div class="chart-card">
                <div class="chart-head">
                    <div>
                        <div class="chart-title">수익률 · 자산 변화 그래프</div>
                        <div class="chart-sub">그래프 위에 마우스를 올리면 일자별 상세 수치와 승률을 확인할 수 있습니다.</div>
                    </div>
                    <div class="tabs">
                        <button type="button" class="tab active" data-chart-mode="cum">누적 추이</button>
                        <button type="button" class="tab" data-chart-mode="daily">일별 손익</button>
                    </div>
                </div>
                <div class="chart-wrap">
                    <canvas id="pnlChart"></canvas>
                </div>
            </div>

            <!-- Daily Journal Board -->
            <?php if (empty($journals)): ?>
                <div class="empty">
                    <h3 style="margin:0 0 0.4rem;">아직 기록된 매매일지가 없습니다.</h3>
                    <p style="margin:0; font-size:0.86rem;">아이봇에서 실전매매 또는 모의거래가 체결·청산되면 이 게시판에 일별 리포트와 상세 내역이 자동 기록됩니다.</p>
                </div>
            <?php else: ?>
                <!-- Period Filter & Sort Toolbar -->
                <div class="journal-toolbar">
                    <div class="toolbar-group">
                        <button type="button" class="tab active" data-period="all">전체</button>
                        <button type="button" class="tab" data-period="today">오늘</button>
                        <button type="button" class="tab" data-period="week">일주일</button>
                        <button type="button" class="tab" data-period="month">한달</button>
                        <button type="button" class="tab" data-period="year">1년</button>
                        <div class="date-range-wrap">
                            <input type="date" id="dateStart" class="date-input" aria-label="시작 날짜">
                            <span style="color:var(--muted); font-size:0.78rem;">~</span>
                            <input type="date" id="dateEnd" class="date-input" aria-label="종료 날짜">
                        </div>
                    </div>
                    <div class="toolbar-group">
                        <span id="journalCountBadge" style="font-size:0.76rem; color:var(--muted); margin-right:0.25rem;"></span>
                        <button type="button" class="sort-btn active" data-sort="date">날짜순 <span class="sort-dir">▼</span></button>
                        <button type="button" class="sort-btn" data-sort="trades">거래 <span class="sort-dir"></span></button>
                        <button type="button" class="sort-btn" data-sort="winrate">승률 <span class="sort-dir"></span></button>
                        <button type="button" class="sort-btn" data-sort="pnl"><?php echo $hideTradeAmt ? '수익률' : '손익금'; ?> <span class="sort-dir"></span></button>
                    </div>
                </div>

                <div class="journal-list" id="journalList">
                    <?php foreach ($journals as $idx => $day): ?>
                        <div class="journal-card <?php echo $idx === 0 ? 'is-open' : ''; ?>"
                             data-date="<?php echo htmlspecialchars($day['date'], ENT_QUOTES, 'UTF-8'); ?>"
                             data-trades="<?php echo (int) $day['tradeCount']; ?>"
                             data-winrate="<?php echo (float) $day['winRate']; ?>"
                             data-pnl="<?php echo $hideTradeAmt ? (float) ($day['roiPercent'] ?? 0) : (float) $day['totalPnlAmount']; ?>">
                            <div class="journal-head" onclick="window.__toggleJournalCard && window.__toggleJournalCard(this.parentElement)">
                                <div class="journal-date"><span class="journal-chevron">▶</span><?php echo htmlspecialchars($day['date'], ENT_QUOTES, 'UTF-8'); ?> 매매일지</div>
                                <div class="journal-meta">
                                    <span>거래 <strong><?php echo $day['tradeCount']; ?>건</strong> (<?php echo $day['winCount']; ?>승 <?php echo $day['lossCount']; ?>패 · 승률 <?php echo $day['winRate']; ?>%)</span>
                                    <?php if ($hideTradeAmt): ?>
                                        <span class="blind-mask">••••••원</span>
                                        <span class="<?php echo ($day['roiPercent'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>" style="font-weight:700;"><?php echo fmtPct($day['roiPercent'] ?? 0); ?></span>
                                    <?php else: ?>
                                        <span>투입 <strong><?php echo number_format((float) ($day['peakInvested'] ?? 0)); ?>원</strong></span>
                                        <span class="<?php echo $day['totalPnlAmount'] >= 0 ? 'pos' : 'neg'; ?>" style="font-weight:700;"><?php echo fmtKrw($day['totalPnlAmount']); ?> (<?php echo fmtPct($day['roiPercent'] ?? 0); ?>)</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="table-wrap" style="<?php echo $idx === 0 ? '' : 'display:none;'; ?>">
                                <table>
                                    <thead>
                                        <tr>
                                            <th class="sortable-th active" data-col="time" data-type="num">시각<span class="th-dir">▼</span></th>
                                            <th class="sortable-th" data-col="symbol" data-type="str">종목<span class="th-dir"></span></th>
                                            <th class="sortable-th" data-col="strategy" data-type="str">전략<span class="th-dir"></span></th>
                                            <th class="<?php echo $hideTradeAmt ? '' : 'sortable-th'; ?>" data-col="price" data-type="num">진입가 → 청산가<span class="th-dir"></span></th>
                                            <th class="<?php echo $hideTradeAmt ? '' : 'sortable-th'; ?>" data-col="qty" data-type="num">수량<span class="th-dir"></span></th>
                                            <th class="sortable-th" data-col="pnlAmt" data-type="num">손익금<span class="th-dir"></span></th>
                                            <th class="sortable-th" data-col="pnlPct" data-type="num">수익률<span class="th-dir"></span></th>
                                            <th class="sortable-th" data-col="reason" data-type="str">사유<span class="th-dir"></span></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($day['trades'] as $tr):
                                            $tz = new DateTimeZone('Asia/Seoul');
                                            $dt = new DateTime('@' . floor(((int) ($tr['exit_time'] ?? 0)) / 1000));
                                            $dt->setTimezone($tz);
                                            $sym = (string) ($tr['symbol'] ?? '');
                                            $korName = $marketNames[$sym] ?? $marketNames['KRW-' . $sym] ?? '';
                                            $pnlAmt = (float) ($tr['pnl_amount'] ?? 0);
                                            $pnlPct = (float) ($tr['pnl_percent'] ?? 0);
                                            $entryP = (float) ($tr['entry_price'] ?? 0);
                                            $exitP = (float) ($tr['exit_price'] ?? 0);
                                            $qtyVal = (float) ($tr['quantity'] ?? 0);
                                            $evalAmt = ($exitP * $qtyVal) > 0 ? ($exitP * $qtyVal) : (($entryP * $qtyVal) + $pnlAmt);
                                            $reasonKor = fmtReason($tr['exit_reason'] ?? '');
                                            $ttPayload = htmlspecialchars(json_encode([
                                                'title' => $korName !== '' ? ($korName . ' (' . $sym . ')') : $sym,
                                                'time' => $day['date'] . ' ' . $dt->format('H:i:s'),
                                                'strategy' => (string) ($tr['strategy_name'] ?? ''),
                                                'prices' => $hideTradeAmt ? '비공개' : (number_format($entryP, 2) . ' → ' . number_format($exitP, 2)),
                                                'qty' => $hideTradeAmt ? '비공개' : rtrim(rtrim(number_format($qtyVal, 6), '0'), '.'),
                                                'evalAmt' => $hideTradeAmt ? '비공개' : number_format(round($evalAmt)),
                                                'pnlAmt' => $hideTradeAmt ? '비공개' : fmtSignedNum($pnlAmt),
                                                'pnlPct' => fmtPct($pnlPct),
                                                'reason' => $reasonKor,
                                                'isPos' => $pnlPct >= 0
                                            ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                                        ?>
                                        <tr class="trade-hover-row"
                                            data-trade-tooltip="<?php echo $ttPayload; ?>"
                                            data-time="<?php echo (int) ($tr['exit_time'] ?? 0); ?>"
                                            data-symbol="<?php echo htmlspecialchars($korName !== '' ? $korName : $sym, ENT_QUOTES, 'UTF-8'); ?>"
                                            data-strategy="<?php echo htmlspecialchars((string) ($tr['strategy_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                            data-price="<?php echo $hideTradeAmt ? 0 : $exitP; ?>"
                                            data-qty="<?php echo $hideTradeAmt ? 0 : $qtyVal; ?>"
                                            data-pnl-amt="<?php echo $hideTradeAmt ? $pnlPct : $pnlAmt; ?>"
                                            data-pnl-pct="<?php echo $pnlPct; ?>"
                                            data-reason="<?php echo htmlspecialchars($reasonKor, ENT_QUOTES, 'UTF-8'); ?>">
                                            <td><?php echo $dt->format('H:i:s'); ?></td>
                                            <td>
                                                <?php if ($korName !== ''): ?>
                                                    <div class="sym-ko"><?php echo htmlspecialchars($korName, ENT_QUOTES, 'UTF-8'); ?></div>
                                                    <div class="sym-code"><?php echo htmlspecialchars($sym, ENT_QUOTES, 'UTF-8'); ?></div>
                                                <?php else: ?>
                                                    <div class="sym-ko"><?php echo htmlspecialchars($sym, ENT_QUOTES, 'UTF-8'); ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo htmlspecialchars((string) ($tr['strategy_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><?php echo $hideTradeAmt ? '<span class="blind-mask">•••• → ••••</span>' : (number_format((float) ($tr['entry_price'] ?? 0), 2) . ' → ' . number_format((float) ($tr['exit_price'] ?? 0), 2)); ?></td>
                                            <td><?php echo $hideTradeAmt ? '<span class="blind-mask">••••</span>' : rtrim(rtrim(number_format((float) ($tr['quantity'] ?? 0), 6), '0'), '.'); ?></td>
                                            <td>
                                                <?php if ($hideTradeAmt): ?>
                                                    <div class="eval-main"><span class="blind-mask">••••••</span></div>
                                                    <div class="eval-pnl"><span class="blind-mask">••••</span></div>
                                                <?php else: ?>
                                                    <div class="eval-main"><?php echo number_format(round($evalAmt)); ?></div>
                                                    <div class="eval-pnl <?php echo $pnlAmt >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtSignedNum($pnlAmt); ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="<?php echo $pnlPct >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtPct($pnlPct); ?></td>
                                            <td style="color:var(--muted);"><?php echo htmlspecialchars($reasonKor, ENT_QUOTES, 'UTF-8'); ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div id="journalEmptyFilter" class="empty" style="display:none; margin-top:0.5rem;">
                    <h3 style="margin:0 0 0.35rem;">선택한 기간에 해당하는 매매일지가 없습니다.</h3>
                    <p style="margin:0; font-size:0.84rem;">기간 프리셋이나 시작·종료 날짜를 조정해 보세요.</p>
                </div>
                <div id="journalSentinel" class="journal-load-wrap" style="display:none;">
                    <button type="button" id="journalLoadMoreBtn" class="tab">더 보기</button>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </main>
</div>

<!-- Mobile Fixed Bottom Navigation -->
<nav class="mobile-bottom-nav" style="grid-template-columns:none; grid-auto-flow:column; grid-auto-columns:1fr;">
    <?php if (!$hideDemo && !$hideReal): ?>
        <a href="?mode=real" class="m-nav-btn <?php echo (!$showSettings && !$showWallet && $modeFilter === 'real') ? 'active' : ''; ?>">
            <span class="m-nav-icon">💎</span><span>실전매매</span>
        </a>
        <a href="?mode=demo" class="m-nav-btn <?php echo (!$showSettings && !$showWallet && $modeFilter === 'demo') ? 'active' : ''; ?>">
            <span class="m-nav-icon">🧪</span><span>모의거래</span>
        </a>
    <?php elseif (!$hideDemo || !$hideReal): ?>
        <a href="?mode=<?php echo $effectiveMode; ?>" class="m-nav-btn <?php echo (!$showSettings && !$showWallet) ? 'active' : ''; ?>">
            <span class="m-nav-icon">📊</span><span>거래내역</span>
        </a>
    <?php endif; ?>
    <?php if ($isLoggedIn): ?><a href="?wallet=1" class="m-nav-btn <?php echo $showWallet ? 'active' : ''; ?>"><span class="m-nav-icon">👛</span><span>내 지갑</span></a><?php endif; ?>
    <a href="?settings=1" class="m-nav-btn <?php echo $showSettings ? 'active' : ''; ?>">
        <span class="m-nav-icon">⚙️</span><span>설정</span>
    </a>
</nav>

<script>
(function() {
    const root = document.documentElement;
    const themeBtns = document.querySelectorAll('.js-theme-toggle');
    const canvas = document.getElementById('pnlChart');
    const chartData = <?php echo json_encode($chartSeries, JSON_UNESCAPED_UNICODE); ?>;
    const hideAmountOnChart = <?php echo $hideSummaryAmt ? 'true' : 'false'; ?>;
    let chartMode = 'cum';
    let hoverIdx = -1;

    function getCssVar(name) {
        return getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    }

    function drawPnlChart() {
        if (!canvas) return;
        const rect = canvas.getBoundingClientRect();
        if (rect.width <= 0 || rect.height <= 0) return;
        const dpr = window.devicePixelRatio || 1;
        canvas.width = Math.floor(rect.width * dpr);
        canvas.height = Math.floor(rect.height * dpr);
        const ctx = canvas.getContext('2d');
        ctx.scale(dpr, dpr);

        const W = rect.width;
        const H = rect.height;
        const pad = { top: 18, right: 20, bottom: 28, left: 60 };
        const plotW = W - pad.left - pad.right;
        const plotH = H - pad.top - pad.bottom;

        ctx.clearRect(0, 0, W, H);

        if (!chartData || chartData.length === 0) {
            ctx.fillStyle = getCssVar('--muted') || '#94a3b8';
            ctx.font = '13px sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText('거래가 기록되면 이곳에 누적 수익·자산 변화 그래프가 표시됩니다.', W / 2, H / 2);
            return;
        }

        const vals = chartData.map(d => {
            if (hideAmountOnChart) return chartMode === 'cum' ? d.cumPnlPercent : d.dailyPnlPercent;
            return chartMode === 'cum' ? d.cumPnlAmount : d.dailyPnlAmount;
        });

        let minV = Math.min(0, ...vals);
        let maxV = Math.max(0, ...vals);
        if (minV === maxV) { minV -= 1; maxV += 1; }
        const span = maxV - minV;

        const yFor = (v) => pad.top + ((maxV - v) / span) * plotH;
        const xFor = (i) => chartData.length === 1
            ? pad.left + plotW / 2
            : pad.left + (i / (chartData.length - 1)) * plotW;

        ctx.strokeStyle = getCssVar('--grid-line');
        ctx.fillStyle = getCssVar('--muted');
        ctx.font = '11px sans-serif';
        ctx.textAlign = 'right';
        for (let g = 0; g <= 4; g++) {
            const v = minV + (span * g) / 4;
            const y = yFor(v);
            ctx.beginPath();
            ctx.moveTo(pad.left, y);
            ctx.lineTo(W - pad.right, y);
            ctx.stroke();
            const lbl = hideAmountOnChart ? v.toFixed(1) + '%' : Math.round(v).toLocaleString();
            ctx.fillText(lbl, pad.left - 8, y + 4);
        }

        const zeroY = yFor(0);
        ctx.strokeStyle = getCssVar('--muted');
        ctx.globalAlpha = 0.45;
        ctx.beginPath();
        ctx.moveTo(pad.left, zeroY);
        ctx.lineTo(W - pad.right, zeroY);
        ctx.stroke();
        ctx.globalAlpha = 1;

        const posCol = getCssVar('--pos-text');
        const negCol = getCssVar('--neg-text');
        const blueCol = getCssVar('--blue');

        if (chartMode === 'daily') {
            const barW = Math.max(6, Math.min(34, (plotW / chartData.length) * 0.6));
            chartData.forEach((d, i) => {
                const v = vals[i];
                const x = xFor(i) - barW / 2;
                const y = yFor(v);
                const h = Math.abs(zeroY - y);
                ctx.fillStyle = v >= 0 ? posCol : negCol;
                ctx.globalAlpha = (i === hoverIdx) ? 1 : 0.82;
                ctx.fillRect(x, Math.min(y, zeroY), barW, Math.max(2, h));
            });
            ctx.globalAlpha = 1;
        } else {
            const grad = ctx.createLinearGradient(0, pad.top, 0, H - pad.bottom);
            grad.addColorStop(0, 'rgba(59, 130, 246, 0.28)');
            grad.addColorStop(1, 'rgba(59, 130, 246, 0.0)');
            ctx.beginPath();
            chartData.forEach((d, i) => {
                const x = xFor(i), y = yFor(vals[i]);
                if (i === 0) ctx.moveTo(x, y);
                else ctx.lineTo(x, y);
            });
            ctx.lineTo(xFor(chartData.length - 1), zeroY);
            ctx.lineTo(xFor(0), zeroY);
            ctx.closePath();
            ctx.fillStyle = grad;
            ctx.fill();

            ctx.beginPath();
            chartData.forEach((d, i) => {
                const x = xFor(i), y = yFor(vals[i]);
                if (i === 0) ctx.moveTo(x, y);
                else ctx.lineTo(x, y);
            });
            ctx.strokeStyle = blueCol;
            ctx.lineWidth = 2.5;
            ctx.stroke();

            chartData.forEach((d, i) => {
                const x = xFor(i), y = yFor(vals[i]);
                ctx.beginPath();
                ctx.arc(x, y, i === hoverIdx ? 5.5 : 3.2, 0, Math.PI * 2);
                ctx.fillStyle = vals[i] >= 0 ? posCol : negCol;
                ctx.fill();
            });
        }

        ctx.fillStyle = getCssVar('--muted');
        ctx.font = '11px sans-serif';
        ctx.textAlign = 'center';
        const step = Math.max(1, Math.ceil(chartData.length / 5));
        for (let i = 0; i < chartData.length; i += step) {
            ctx.fillText(chartData[i].date.slice(5), xFor(i), H - 8);
        }

        if (hoverIdx >= 0 && hoverIdx < chartData.length) {
            const hx = xFor(hoverIdx);
            ctx.strokeStyle = blueCol;
            ctx.setLineDash([4, 4]);
            ctx.beginPath();
            ctx.moveTo(hx, pad.top);
            ctx.lineTo(hx, H - pad.bottom);
            ctx.stroke();
            ctx.setLineDash([]);
        }
    }

    function applyTheme(t) {
        root.setAttribute('data-theme', t);
        localStorage.setItem('ipick_bridge_theme', t);
        themeBtns.forEach(btn => {
            btn.textContent = t === 'dark' ? '☀️' : '🌙';
            btn.setAttribute('title', t === 'dark' ? '라이트 모드로 전환' : '다크 모드로 전환');
        });
        try { drawPnlChart(); } catch {}
    }

    const savedTheme = localStorage.getItem('ipick_bridge_theme') || 'dark';
    applyTheme(savedTheme);
    themeBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            applyTheme(root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark');
        });
    });

    setInterval(async () => {
        try {
            const res = await fetch('?tickers=1');
            const json = await res.json();
            if (!Array.isArray(json.tickers)) return;
            json.tickers.forEach(tk => {
                const card = document.querySelector(`.ticker-card[data-market="${tk.market}"]`);
                if (!card) return;
                const priceEl = card.querySelector('.ticker-price');
                const chgEl = card.querySelector('.ticker-chg');
                if (priceEl) priceEl.textContent = Math.round(tk.trade_price).toLocaleString() + '원';
                if (chgEl) {
                    const r = (tk.signed_change_rate * 100);
                    chgEl.textContent = (r > 0 ? '+' : '') + r.toFixed(2) + '%';
                    chgEl.className = 'ticker-chg ' + (r >= 0 ? 'up' : 'down');
                }
            });
        } catch {}
    }, 15000);

    const tooltipEl = document.getElementById('customTooltip');
    function showTooltip(html, clientX, clientY) {
        if (!tooltipEl) return;
        tooltipEl.innerHTML = html;
        tooltipEl.style.display = 'block';
        const pad = 14;
        const w = tooltipEl.offsetWidth || 220;
        const h = tooltipEl.offsetHeight || 110;
        let left = clientX + pad;
        let top = clientY + pad;
        if (left + w > window.innerWidth - 10) left = clientX - w - pad;
        if (top + h > window.innerHeight - 10) top = clientY - h - pad;
        tooltipEl.style.left = Math.max(8, left) + 'px';
        tooltipEl.style.top = Math.max(8, top) + 'px';
    }
    function hideTooltip() {
        if (tooltipEl) tooltipEl.style.display = 'none';
    }

    document.querySelectorAll('.trade-hover-row').forEach(row => {
        row.addEventListener('mousemove', (e) => {
            try {
                const d = JSON.parse(row.getAttribute('data-trade-tooltip') || '{}');
                const cls = d.isPos ? 'pos' : 'neg';
                showTooltip(
                    `<div class="tt-title">${d.title}</div>` +
                    `<div class="tt-row"><span class="tt-lbl">시각</span><span>${d.time}</span></div>` +
                    `<div class="tt-row"><span class="tt-lbl">전략</span><span>${d.strategy}</span></div>` +
                    `<div class="tt-row"><span class="tt-lbl">가격</span><span>${d.prices}</span></div>` +
                    `<div class="tt-row"><span class="tt-lbl">수량</span><span>${d.qty}</span></div>` +
                    `<div class="tt-row"><span class="tt-lbl">평가금액</span><span>${d.evalAmt || '-'}</span></div>` +
                    `<div class="tt-row"><span class="tt-lbl">손익금</span><span class="${cls}">${d.pnlAmt}</span></div>` +
                    `<div class="tt-row"><span class="tt-lbl">수익률</span><span class="${cls}">${d.pnlPct}</span></div>` +
                    `<div class="tt-row"><span class="tt-lbl">사유</span><span>${d.reason}</span></div>`,
                    e.clientX, e.clientY
                );
            } catch {}
        });
        row.addEventListener('mouseleave', hideTooltip);
    });

    document.querySelectorAll('[data-chart-mode]').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('[data-chart-mode]').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            chartMode = btn.getAttribute('data-chart-mode') || 'cum';
            drawPnlChart();
        });
    });

    if (canvas) {
        canvas.addEventListener('mousemove', (e) => {
            if (!chartData || chartData.length === 0) return;
            const rect = canvas.getBoundingClientRect();
            const padLeft = 60, padRight = 20;
            const plotW = rect.width - padLeft - padRight;
            const relX = Math.max(0, Math.min(plotW, e.clientX - rect.left - padLeft));
            hoverIdx = chartData.length === 1 ? 0 : Math.round((relX / plotW) * (chartData.length - 1));
            drawPnlChart();

            const d = chartData[hoverIdx];
            const cumCls = (hideAmountOnChart ? d.cumPnlPercent : d.cumPnlAmount) >= 0 ? 'pos' : 'neg';
            const dayCls = (hideAmountOnChart ? d.dailyPnlPercent : d.dailyPnlAmount) >= 0 ? 'pos' : 'neg';
            const fmtVal = (amt, pct) => hideAmountOnChart
                ? ((pct > 0 ? '+' : '') + pct.toFixed(2) + '%')
                : ((amt > 0 ? '+' : '') + Math.round(amt).toLocaleString() + '원 (' + (pct > 0 ? '+' : '') + pct.toFixed(2) + '%)');

            const investedRow = (!hideAmountOnChart && d.peakInvested > 0)
                ? `<div class="tt-row"><span class="tt-lbl">최대 투입금</span><span>${Math.round(d.peakInvested).toLocaleString()}원</span></div>`
                : '';

            showTooltip(
                `<div class="tt-title">${d.date}</div>` +
                `<div class="tt-row"><span class="tt-lbl">거래 / 승률</span><span>${d.tradeCount}건 (${d.winRate}%)</span></div>` +
                investedRow +
                `<div class="tt-row"><span class="tt-lbl">당일 손익</span><span class="${dayCls}">${fmtVal(d.dailyPnlAmount, d.dailyPnlPercent)}</span></div>` +
                `<div class="tt-row"><span class="tt-lbl">누적 손익</span><span class="${cumCls}">${fmtVal(d.cumPnlAmount, d.cumPnlPercent)}</span></div>`,
                e.clientX, e.clientY
            );
        });
        canvas.addEventListener('mouseleave', () => {
            hoverIdx = -1;
            drawPnlChart();
            hideTooltip();
        });
        window.addEventListener('resize', drawPnlChart);
    }

    // --- Accordion (1 card open at a time), Period Filter, Sort & Infinite Scroll ---
    const journalListEl = document.getElementById('journalList');
    if (journalListEl) {
        const PAGE_SIZE = 5;
        let visibleLimit = PAGE_SIZE;
        let sortKey = 'date';
        let sortDir = 'desc';

        const cards = Array.from(journalListEl.querySelectorAll('.journal-card'));
        const dateStartEl = document.getElementById('dateStart');
        const dateEndEl = document.getElementById('dateEnd');
        const countBadgeEl = document.getElementById('journalCountBadge');
        const emptyFilterEl = document.getElementById('journalEmptyFilter');
        const sentinelEl = document.getElementById('journalSentinel');
        const loadMoreBtn = document.getElementById('journalLoadMoreBtn');
        const periodBtns = Array.from(document.querySelectorAll('[data-period]'));
        const sortBtns = Array.from(document.querySelectorAll('[data-sort]'));

        function setCardOpen(card, shouldOpen) {
            const body = card.querySelector('.table-wrap');
            if (!body) return;
            if (shouldOpen) {
                card.classList.add('is-open');
                body.style.display = 'block';
            } else {
                card.classList.remove('is-open');
                body.style.display = 'none';
            }
        }

        window.__toggleJournalCard = function (targetCard) {
            const willOpen = !targetCard.classList.contains('is-open');
            cards.forEach(c => setCardOpen(c, false));
            if (willOpen) {
                setCardOpen(targetCard, true);
            }
        };

        function getKstDateStr(offsetDays = 0, offsetMonths = 0, offsetYears = 0) {
            const now = new Date();
            const kstMs = now.getTime() + (9 * 60 + now.getTimezoneOffset()) * 60000;
            const d = new Date(kstMs);
            if (offsetYears) d.setFullYear(d.getFullYear() + offsetYears);
            if (offsetMonths) d.setMonth(d.getMonth() + offsetMonths);
            if (offsetDays) d.setDate(d.getDate() + offsetDays);
            const y = d.getFullYear();
            const m = String(d.getMonth() + 1).padStart(2, '0');
            const day = String(d.getDate()).padStart(2, '0');
            return `${y}-${m}-${day}`;
        }

        function applyFilterAndSort(resetLimit = false) {
            if (resetLimit) visibleLimit = PAGE_SIZE;

            const startVal = dateStartEl ? dateStartEl.value : '';
            const endVal = dateEndEl ? dateEndEl.value : '';

            // Sort cards in DOM order
            cards.sort((a, b) => {
                let va, vb;
                if (sortKey === 'date') {
                    va = a.getAttribute('data-date') || '';
                    vb = b.getAttribute('data-date') || '';
                    return sortDir === 'asc' ? va.localeCompare(vb) : vb.localeCompare(va);
                }
                const attr = sortKey === 'trades' ? 'data-trades' : (sortKey === 'winrate' ? 'data-winrate' : 'data-pnl');
                va = parseFloat(a.getAttribute(attr) || '0');
                vb = parseFloat(b.getAttribute(attr) || '0');
                return sortDir === 'asc' ? (va - vb) : (vb - va);
            });
            cards.forEach(c => journalListEl.appendChild(c));

            const matched = cards.filter(c => {
                const d = c.getAttribute('data-date') || '';
                if (startVal && d < startVal) return false;
                if (endVal && d > endVal) return false;
                return true;
            });

            cards.forEach(c => { c.style.display = 'none'; });

            const shown = matched.slice(0, visibleLimit);
            shown.forEach(c => { c.style.display = ''; });

            // Ensure at most 1 open card among visible ones
            const openVisible = shown.filter(c => c.classList.contains('is-open'));
            if (openVisible.length > 1) {
                openVisible.slice(1).forEach(c => setCardOpen(c, false));
            } else if (resetLimit && shown.length > 0 && openVisible.length === 0) {
                cards.forEach(c => setCardOpen(c, false));
                setCardOpen(shown[0], true);
            }

            if (countBadgeEl) {
                countBadgeEl.textContent = `${matched.length}일치 일지`;
            }
            if (emptyFilterEl) {
                emptyFilterEl.style.display = matched.length === 0 ? '' : 'none';
            }
            const remaining = matched.length - shown.length;
            if (sentinelEl && loadMoreBtn) {
                if (remaining > 0) {
                    sentinelEl.style.display = 'flex';
                    loadMoreBtn.textContent = `더 보기 (${remaining}일 남음)`;
                } else {
                    sentinelEl.style.display = 'none';
                }
            }
        }

        function loadMore() {
            visibleLimit += PAGE_SIZE;
            applyFilterAndSort(false);
        }

        periodBtns.forEach(btn => {
            btn.addEventListener('click', () => {
                periodBtns.forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                const p = btn.getAttribute('data-period') || 'all';
                const todayStr = getKstDateStr();
                if (p === 'today') {
                    dateStartEl.value = todayStr;
                    dateEndEl.value = todayStr;
                } else if (p === 'week') {
                    dateStartEl.value = getKstDateStr(-6);
                    dateEndEl.value = todayStr;
                } else if (p === 'month') {
                    dateStartEl.value = getKstDateStr(0, -1);
                    dateEndEl.value = todayStr;
                } else if (p === 'year') {
                    dateStartEl.value = getKstDateStr(0, 0, -1);
                    dateEndEl.value = todayStr;
                } else {
                    dateStartEl.value = '';
                    dateEndEl.value = '';
                }
                applyFilterAndSort(true);
            });
        });

        [dateStartEl, dateEndEl].forEach(inp => {
            if (!inp) return;
            inp.addEventListener('change', () => {
                periodBtns.forEach(b => b.classList.remove('active'));
                applyFilterAndSort(true);
            });
        });

        sortBtns.forEach(btn => {
            btn.addEventListener('click', () => {
                const key = btn.getAttribute('data-sort') || 'date';
                if (sortKey === key) {
                    sortDir = sortDir === 'desc' ? 'asc' : 'desc';
                } else {
                    sortKey = key;
                    sortDir = 'desc';
                }
                sortBtns.forEach(b => {
                    b.classList.remove('active');
                    const dirEl = b.querySelector('.sort-dir');
                    if (dirEl) dirEl.textContent = '';
                });
                btn.classList.add('active');
                const activeDirEl = btn.querySelector('.sort-dir');
                if (activeDirEl) activeDirEl.textContent = sortDir === 'desc' ? '▼' : '▲';
                applyFilterAndSort(true);
            });
        });

        if (loadMoreBtn) {
            loadMoreBtn.addEventListener('click', loadMore);
        }
        if ('IntersectionObserver' in window && sentinelEl) {
            const observer = new IntersectionObserver((entries) => {
                if (entries.some(e => e.isIntersecting) && sentinelEl.style.display !== 'none') {
                    loadMore();
                }
            }, { rootMargin: '160px' });
            observer.observe(sentinelEl);
        }

        applyFilterAndSort(true);
    }

    // --- Inner Table Column Sorting (시각, 종목, 전략, 진입가→청산가, 수량, 손익금, 수익률, 사유) ---
    document.querySelectorAll('.journal-card table').forEach(table => {
        const headers = Array.from(table.querySelectorAll('th.sortable-th'));
        const tbody = table.querySelector('tbody');
        if (!tbody || headers.length === 0) return;

        let activeCol = 'time';
        let activeDir = 'desc';

        const attrMap = {
            time: 'data-time',
            symbol: 'data-symbol',
            strategy: 'data-strategy',
            price: 'data-price',
            qty: 'data-qty',
            pnlAmt: 'data-pnl-amt',
            pnlPct: 'data-pnl-pct',
            reason: 'data-reason'
        };

        headers.forEach(th => {
            th.addEventListener('click', () => {
                const col = th.getAttribute('data-col');
                const type = th.getAttribute('data-type') || 'str';
                if (!col || !attrMap[col]) return;

                if (activeCol === col) {
                    activeDir = activeDir === 'desc' ? 'asc' : 'desc';
                } else {
                    activeCol = col;
                    activeDir = type === 'str' ? 'asc' : 'desc';
                }

                headers.forEach(h => {
                    h.classList.remove('active');
                    const dirEl = h.querySelector('.th-dir');
                    if (dirEl) dirEl.textContent = '';
                });
                th.classList.add('active');
                const curDirEl = th.querySelector('.th-dir');
                if (curDirEl) curDirEl.textContent = activeDir === 'desc' ? '▼' : '▲';

                const attr = attrMap[col];
                const rows = Array.from(tbody.querySelectorAll('tr'));
                rows.sort((a, b) => {
                    const ra = a.getAttribute(attr) || '';
                    const rb = b.getAttribute(attr) || '';
                    if (type === 'num') {
                        const na = parseFloat(ra) || 0;
                        const nb = parseFloat(rb) || 0;
                        return activeDir === 'asc' ? (na - nb) : (nb - na);
                    }
                    return activeDir === 'asc' ? ra.localeCompare(rb) : rb.localeCompare(ra);
                });
                rows.forEach(r => tbody.appendChild(r));
            });
        });
    });
})();
</script>
<script>
document.querySelectorAll('.bridge-logout-form').forEach(function (form) { form.addEventListener('submit', function () { try { localStorage.setItem('bridge-session-logout', String(Date.now())); } catch (_) {} }); });
</script>
<script>
(function () {
    var form = document.getElementById('wallet-form');
    if (!form) return;
    var controller = null, socket = null, reconnectTimer = null, refreshTimer = null, stopped = false, walletAccounts = [];
    var unlocked = <?php echo $walletUnlocked ? 'true' : 'false'; ?>;
    var format = function (value, digits) { return Number(value || 0).toLocaleString('ko-KR', {maximumFractionDigits: digits}); };
    function renderWallet() {
        var accounts = walletAccounts, krw = accounts.find(function (x) { return x.currency === 'KRW'; });
            document.getElementById('wallet-krw').textContent = format(krw ? krw.balance + krw.locked : 0, 0) + '원';
            var total = accounts.reduce(function (sum, x) { return sum + (x.krwPrice === null ? 0 : (x.balance + x.locked) * x.krwPrice); }, 0);
            var missing = accounts.filter(function (x) { return x.krwPrice === null; }).length;
            document.getElementById('wallet-total').textContent = format(total, 0) + '원';
            document.getElementById('wallet-total-note').textContent = missing ? '시세 미확인 ' + missing + '개 자산 제외' : '원화 및 보유 코인 평가금액';
            var list = document.getElementById('wallet-assets');
            var signature = accounts.map(function (item) { return item.currency; }).join('|');
            if (list.dataset.signature !== signature || list.children.length !== accounts.length) {
                list.replaceChildren();
                list.dataset.signature = signature;
                if (!accounts.length) { var empty = document.createElement('p'); empty.textContent = '보유 자산이 없습니다.'; list.appendChild(empty); }
                accounts.forEach(function () {
                    var card = document.createElement('div'); card.className = 'wallet-asset';
                    for (var i = 0; i < 6; i++) { var cell = document.createElement('div'); cell.append(document.createElement('span'), document.createElement('strong')); card.appendChild(cell); }
                    list.appendChild(card);
                });
            }
            accounts.forEach(function (item, index) {
                var fields = [[item.currency === 'KRW' ? '원화' : '자산', item.currency], ['보유 수량', format(item.balance + item.locked, 8)], ['사용 가능', format(item.balance, 8)], ['주문 중', format(item.locked, 8)], ['평균 매수가 (' + item.unitCurrency + ')', item.currency === 'KRW' || item.avgBuyPrice <= 0 ? '—' : format(item.avgBuyPrice, 8)], ['평가금액', item.krwPrice === null ? '시세 없음' : format((item.balance + item.locked) * item.krwPrice, 0) + '원']];
                fields.forEach(function (field, i) {
                    var cell = list.children[index].children[i];
                    if (cell.firstElementChild.textContent !== field[0]) cell.firstElementChild.textContent = field[0];
                    if (cell.lastElementChild.textContent !== field[1]) cell.lastElementChild.textContent = field[1];
                });
            });
    }
    function connectPrices() {
        if (socket || stopped || !('WebSocket' in window)) return;
        var codes = walletAccounts.filter(function (x) { return x.currency !== 'KRW' && x.krwPrice !== null; }).map(function (x) { return 'KRW-' + x.currency; });
        if (!codes.length) return;
        socket = new WebSocket('wss://api.upbit.com/websocket/v1');
        socket.onopen = function () { socket.send(JSON.stringify([{ticket:'bridge-wallet'}, {type:'ticker', codes:codes}])); document.getElementById('wallet-status').textContent = '시세는 실시간으로, 잔고는 30초마다 갱신됩니다.'; };
        socket.onmessage = async function (event) {
            try {
                var text = typeof event.data === 'string' ? event.data : await event.data.text();
                var tick = JSON.parse(text);
                var item = walletAccounts.find(function (x) { return 'KRW-' + x.currency === tick.code; });
                if (item && Number.isFinite(tick.trade_price) && tick.trade_price > 0) { item.krwPrice = tick.trade_price; renderWallet(); }
            } catch (_) {}
        };
        socket.onclose = function () { socket = null; if (!stopped) { document.getElementById('wallet-status').textContent = '실시간 시세 연결이 끊겨 다시 연결하고 있습니다.'; reconnectTimer = setTimeout(connectPrices, 5000); } };
        socket.onerror = function () { if (socket) socket.close(); };
    }
    var clearWallet = function () { stopped = true; clearTimeout(reconnectTimer); clearTimeout(refreshTimer); if (socket) socket.close(); walletAccounts = []; if (controller) controller.abort(); document.getElementById('wallet-content').hidden = true; document.getElementById('wallet-assets').replaceChildren(); };
    window.addEventListener('storage', function (event) { if (event.key === 'bridge-session-logout') { clearWallet(); location.reload(); } });
    window.addEventListener('pagehide', clearWallet);
    window.addEventListener('pageshow', function (event) { if (event.persisted) location.reload(); });
    async function refreshWallet(event) {
        if (event) event.preventDefault();
        if (controller || stopped) return;
        clearTimeout(refreshTimer);
        var status = document.getElementById('wallet-status'), content = document.getElementById('wallet-content'), button = form.querySelector('button');
        var data = new FormData(form); form.elements.wallet_passphrase.value = '';
        button.disabled = true;
        if (!unlocked) { content.hidden = true; document.getElementById('wallet-assets').replaceChildren(); }
        status.textContent = '잔고를 조회하고 있습니다…';
        controller = new AbortController();
        try {
            var response = await fetch(location.pathname + '?wallet=1', {method:'POST', body:data, credentials:'same-origin', cache:'no-store', signal:controller.signal});
            var payload = await response.json();
            if (payload.unlockRequired) { unlocked = false; document.getElementById('wallet-unlock').hidden = false; content.hidden = true; }
            if (response.status === 403) { unlocked = false; clearWallet(); }
            if (!response.ok || !payload.success) throw new Error(payload.error || '지갑 조회에 실패했습니다.');
            unlocked = true; document.getElementById('wallet-unlock').hidden = true;
            var oldCodes = walletAccounts.filter(function (x) { return x.currency !== 'KRW' && x.krwPrice !== null; }).map(function (x) { return x.currency; }).sort().join(',');
            var newCodes = payload.accounts.filter(function (x) { return x.currency !== 'KRW' && x.krwPrice !== null; }).map(function (x) { return x.currency; }).sort().join(',');
            if (oldCodes !== newCodes && socket) { socket.onclose = null; socket.close(); socket = null; }
            clearTimeout(reconnectTimer);
            walletAccounts = payload.accounts;
            document.getElementById('wallet-time').textContent = new Date(payload.asOf * 1000).toLocaleString('ko-KR');
            renderWallet();
            connectPrices();
            status.textContent = !newCodes ? '잔고는 30초마다 갱신됩니다.' : (socket && socket.readyState === WebSocket.OPEN ? '시세는 실시간으로, 잔고는 30초마다 갱신됩니다.' : '잔고가 갱신되었습니다. 시세 연결을 확인하고 있습니다.'); content.hidden = false;
        } catch (error) { if (error.name !== 'AbortError') status.textContent = (error.message || '지갑 조회에 실패했습니다.') + (unlocked ? ' · 잠시 후 다시 시도합니다.' : ''); }
        finally { button.disabled = false; controller = null; if (unlocked && !stopped) refreshTimer = setTimeout(refreshWallet, 30000); }
    }
    form.addEventListener('submit', refreshWallet);
    if (unlocked) refreshWallet();
})();
</script>
<script>
(function () {
    var form = document.getElementById('bridge-update-form');
    if (!form || !window.fetch) return;
    form.addEventListener('submit', async function (event) {
        var button = event.submitter;
        if (!button || !button.name) return;
        event.preventDefault();
        var result = document.getElementById('bridge-update-result');
        var buttons = form.querySelectorAll('button');
        var data = new FormData(form);
        data.append(button.name, button.value);
        data.append('bridge_update_ajax', '1');
        buttons.forEach(function (item) { item.disabled = true; });
        result.hidden = false;
        result.style.background = 'rgba(16,185,129,0.15)';
        result.style.color = 'var(--pos-text)';
        result.textContent = button.name === 'run_update' ? '업데이트 중입니다…' : '최신 버전을 확인하고 있습니다…';
        try {
            var response = await fetch(window.location.href, {method: 'POST', body: data, credentials: 'same-origin', cache: 'no-store'});
            var payload = await response.json();
            if (!response.ok || !payload.success) throw new Error(payload.error || '요청을 처리하지 못했습니다.');
            result.textContent = payload.message;
            document.getElementById('bridge-current-version').textContent = payload.version;
        } catch (error) {
            result.style.background = 'rgba(239,68,68,0.15)';
            result.style.color = 'var(--neg-text)';
            result.textContent = error.message || '요청을 처리하지 못했습니다.';
        } finally {
            buttons.forEach(function (item) { item.disabled = false; });
        }
    });
})();
</script>
<script>
(function () {
    var box = document.getElementById('bridge-update-notice');
    if (!box) return;
    var currentKey = '';
    window.showBridgeUpdateNotice = function (notice) {
        if (!notice || !notice.version || (notice.type !== 'available' && notice.type !== 'updated')) return;
        var key = notice.type + ':' + notice.version;
        try { if (localStorage.getItem('bridge-dismissed-update-notice') === key) return; } catch (_) {}
        currentKey = key;
        document.getElementById('bridge-update-notice-message').textContent = notice.type === 'updated' ? '새로운 업데이트가 적용되었습니다.' : '새로운 업데이트가 있습니다.';
        document.getElementById('bridge-update-notice-version').textContent = '버전 ' + notice.version + (notice.type === 'available' ? ' · 자동 적용을 다시 시도합니다.' : '');
        box.hidden = false;
    };
    document.getElementById('bridge-update-notice-close').addEventListener('click', function () {
        try { localStorage.setItem('bridge-dismissed-update-notice', currentKey); } catch (_) {}
        box.hidden = true;
    });
    window.showBridgeUpdateNotice(window.bridgeInitialUpdateNotice);
})();
</script>
<script>
window.addEventListener('load', function () {
    var params = new URLSearchParams();
    params.set('csrf_token', <?php echo json_encode($_SESSION['csrf_token']); ?>);
    fetch('?auto_update=1', {method: 'POST', body: params, credentials: 'same-origin', cache: 'no-store'})
        .then(function (response) { return response.status === 200 ? response.json() : null; })
        .then(function (data) { if (data && window.showBridgeUpdateNotice) window.showBridgeUpdateNotice(data.notice); })
        .catch(function () {});
});
</script>
</body>
</html>
