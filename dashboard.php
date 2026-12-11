<?php
/**
 * iPick Bridge - Trading Journal & Live Market Dashboard (v2.2)
 * - Light / Dark Theme toggle (persisted in localStorage)
 * - Live BTC / ETH / XRP prices
 * - Interactive Cumulative & Daily PnL Chart (Canvas + Theme-aware Custom Tooltip)
 * - Real / Demo summary & daily journal board with Privacy/Blind controls
 * - 1-click Self-Updater & Upbit API Key Rotation
 */

define('IPICK_BRIDGE', true);
session_start();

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
    unset($_SESSION['ipick_dash_admin']);
    $isLoggedIn = false;
    $showSettings = false;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['dash_login'])) {
    $inputUser = trim((string) ($_POST['dash_user'] ?? ''));
    $inputPass = (string) ($_POST['dash_pass'] ?? '');

    $expectedUser = (string) ($config['dashboardUser'] ?? ($config['telegramId'] ?? ''));
    $passHash = (string) ($config['dashboardPassHash'] ?? '');

    $userOk = ($expectedUser !== '' && hash_equals($expectedUser, $inputUser));
    $passOk = false;
    if ($passHash !== '') {
        $passOk = password_verify($inputPass, $passHash);
    } else {
        $dec = Crypto::decrypt($config['upbitKey'] ?? '', $inputPass);
        $passOk = ($dec !== false && $dec !== '');
    }

    if ($userOk && $passOk) {
        $_SESSION['ipick_dash_admin'] = true;
        $isLoggedIn = true;
        if (isset($_POST['redirect_settings']) && $_POST['redirect_settings'] === '1') {
            $showSettings = true;
        }
    } else {
        $loginError = '아이디 또는 비밀번호가 올바르지 않습니다.';
        $showSettings = true;
    }
}

if ($isLoggedIn && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_privacy'])) {
    $nextPrivacy = [
        'siteTitle' => $_POST['siteTitle'] ?? 'Trading Journal & Market Board',
        'siteSubtitle' => $_POST['siteSubtitle'] ?? '',
        'hideTotalSummaryAmounts' => !empty($_POST['hideTotalSummaryAmounts']),
        'hideTradeAmounts' => !empty($_POST['hideTradeAmounts']),
        'hideDemoTrades' => !empty($_POST['hideDemoTrades']),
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
                @unlink(__DIR__ . '/data/rate_limit.json');
                $keyUpdateMessage = '새 Upbit API 키가 암호화되어 저장되었습니다! 이제 아이봇에서 연결 테스트를 누르세요.';
            } else {
                $keyUpdateError = 'config.php 저장에 실패했습니다.';
            }
        }
    }
    $showSettings = true;
}

$previewPublic = $isLoggedIn && isset($_GET['preview']) && $_GET['preview'] === 'public';
$applyPrivacy = !$isLoggedIn || $previewPublic;

$canViewJournal = !($applyPrivacy && !empty($privacy['requireLoginForAll']));
$hideSummaryAmt = $applyPrivacy && !empty($privacy['hideTotalSummaryAmounts']);
$hideTradeAmt = $applyPrivacy && !empty($privacy['hideTradeAmounts']);
$hideDemo = $applyPrivacy && !empty($privacy['hideDemoTrades']);

$modeFilter = $_GET['mode'] ?? 'all';
if (!in_array($modeFilter, ['all', 'real', 'demo'], true)) {
    $modeFilter = 'all';
}
if ($hideDemo && $modeFilter === 'demo') {
    $modeFilter = 'real';
}
$effectiveMode = $hideDemo ? 'real' : $modeFilter;

$journalStore = new JournalStore($config);
$data = $canViewJournal ? $journalStore->getSummaryAndJournals($effectiveMode) : ['summary' => [], 'journals' => [], 'storage' => ''];
$summary = $data['summary'] ?? [];
$journals = $data['journals'] ?? [];
$tickers = JournalStore::getPublicTickers();

// Build chronological chart series (oldest -> newest)
$chartSeries = [];
$revJournals = array_reverse($journals);
$cumAmt = 0.0;
$cumPct = 0.0;
foreach ($revJournals as $day) {
    $dAmt = (float) ($day['totalPnlAmount'] ?? 0);
    $dPct = 0.0;
    foreach (($day['trades'] ?? []) as $tr) {
        $dPct += (float) ($tr['pnl_percent'] ?? 0);
    }
    $cumAmt += $dAmt;
    $cumPct += $dPct;
    $chartSeries[] = [
        'date' => $day['date'],
        'tradeCount' => (int) ($day['tradeCount'] ?? 0),
        'winCount' => (int) ($day['winCount'] ?? 0),
        'lossCount' => (int) ($day['lossCount'] ?? 0),
        'winRate' => (float) ($day['winRate'] ?? 0),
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

function fmtPct($val) {
    $num = (float) $val;
    $sign = $num > 0 ? '+' : '';
    return $sign . number_format($num, 2) . '%';
}
?>
<!DOCTYPE html>
<html lang="ko" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($privacy['siteTitle'], ENT_QUOTES, 'UTF-8'); ?></title>
    <style>
        :root, [data-theme="dark"] {
            --bg: #0b1120;
            --bg-grad: radial-gradient(circle at top right, #172554 0%, #0b1120 48%);
            --card: #111827;
            --card-head: rgba(30, 41, 59, 0.6);
            --table-head: rgba(15, 23, 42, 0.6);
            --row-hover: rgba(59, 130, 246, 0.08);
            --border: #263248;
            --text: #f1f5f9;
            --muted: #94a3b8;
            --blue: #3b82f6;
            --green: #10b981;
            --red: #ef4444;
            --pos-text: #34d399;
            --neg-text: #f87171;
            --grid-line: rgba(148, 163, 184, 0.14);
            --tooltip-bg: rgba(15, 23, 42, 0.96);
            --tooltip-border: #334155;
            --tooltip-shadow: 0 12px 28px rgba(0, 0, 0, 0.45);
        }
        [data-theme="light"] {
            --bg: #f1f5f9;
            --bg-grad: radial-gradient(circle at top right, #dbeafe 0%, #f1f5f9 50%);
            --card: #ffffff;
            --card-head: #f8fafc;
            --table-head: #f1f5f9;
            --row-hover: rgba(37, 99, 235, 0.06);
            --border: #cbd5e1;
            --text: #0f172a;
            --muted: #475569;
            --blue: #2563eb;
            --green: #059669;
            --red: #dc2626;
            --pos-text: #059669;
            --neg-text: #dc2626;
            --grid-line: rgba(100, 116, 139, 0.16);
            --tooltip-bg: rgba(255, 255, 255, 0.98);
            --tooltip-border: #cbd5e1;
            --tooltip-shadow: 0 12px 28px rgba(15, 23, 42, 0.14);
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; padding: 1.5rem 1rem 3rem;
            background: var(--bg-grad);
            background-color: var(--bg);
            color: var(--text);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Noto Sans KR", sans-serif;
            transition: background-color 0.2s, color 0.2s;
        }
        .wrap { max-width: 1120px; margin: 0 auto; }
        .topbar { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 1rem; margin-bottom: 1.25rem; }
        .title h1 { margin: 0; font-size: 1.4rem; display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
        .title p { margin: 0.25rem 0 0; font-size: 0.85rem; color: var(--muted); }
        .tabs { display: flex; gap: 0.45rem; flex-wrap: wrap; align-items: center; }
        .tab {
            padding: 0.48rem 0.85rem; border-radius: 8px; border: 1px solid var(--border);
            background: var(--card); color: var(--muted); text-decoration: none; font-size: 0.84rem; font-weight: 600; cursor: pointer;
            transition: all 0.15s;
        }
        .tab:hover { border-color: var(--blue); color: var(--text); }
        .tab.active { background: var(--blue); border-color: var(--blue); color: #fff; }
        .admin-pill { font-size: 0.72rem; padding: 0.2rem 0.5rem; border-radius: 999px; background: rgba(16, 185, 129, 0.15); color: var(--pos-text); border: 1px solid rgba(16, 185, 129, 0.35); }
        .ticker-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 0.85rem; margin-bottom: 1.25rem; }
        .ticker-card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 0.95rem 1.1rem; display: flex; justify-content: space-between; align-items: center; }
        .ticker-name { font-size: 0.8rem; color: var(--muted); font-weight: 600; }
        .ticker-price { font-size: 1.2rem; font-weight: 700; margin-top: 0.2rem; }
        .ticker-chg { font-size: 0.85rem; font-weight: 700; padding: 0.25rem 0.55rem; border-radius: 6px; }
        .up { color: var(--pos-text); background: rgba(16, 185, 129, 0.12); }
        .down { color: var(--neg-text); background: rgba(239, 68, 68, 0.12); }
        .summary-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap: 0.85rem; margin-bottom: 1.25rem; }
        .stat-card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 1rem; }
        .stat-label { font-size: 0.78rem; color: var(--muted); }
        .stat-val { font-size: 1.2rem; font-weight: 700; margin-top: 0.35rem; }
        .stat-sub { font-size: 0.76rem; color: var(--muted); margin-top: 0.25rem; }
        .pos { color: var(--pos-text); }
        .neg { color: var(--neg-text); }
        .chart-card {
            background: var(--card); border: 1px solid var(--border); border-radius: 12px;
            padding: 1rem 1.2rem; margin-bottom: 1.25rem;
        }
        .chart-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 0.75rem; margin-bottom: 0.75rem; }
        .chart-title { font-size: 0.98rem; font-weight: 700; }
        .chart-sub { font-size: 0.78rem; color: var(--muted); margin-top: 0.15rem; }
        .chart-wrap { position: relative; width: 100%; height: 230px; }
        canvas#pnlChart { width: 100%; height: 100%; display: block; cursor: crosshair; }
        .journal-list { display: flex; flex-direction: column; gap: 1rem; }
        .journal-card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; overflow: hidden; }
        .journal-head { padding: 1rem 1.2rem; background: var(--card-head); display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 0.75rem; cursor: pointer; }
        .journal-date { font-size: 1.02rem; font-weight: 700; }
        .journal-meta { display: flex; gap: 0.9rem; align-items: center; font-size: 0.85rem; color: var(--muted); flex-wrap: wrap; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 0.84rem; }
        th, td { padding: 0.7rem 0.9rem; text-align: left; border-top: 1px solid var(--border); white-space: nowrap; }
        th { color: var(--muted); font-weight: 600; background: var(--table-head); }
        tbody tr { transition: background-color 0.12s; }
        tbody tr:hover { background: var(--row-hover); }
        .badge { display: inline-block; padding: 0.18rem 0.5rem; border-radius: 999px; font-size: 0.74rem; font-weight: 700; }
        .badge-real { background: rgba(59, 130, 246, 0.18); color: #60a5fa; }
        .badge-demo { background: rgba(245, 158, 11, 0.18); color: #d97706; }
        .panel-box { max-width: 560px; margin: 1.5rem auto; background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 1.5rem; }
        .form-row { margin-bottom: 0.9rem; }
        .form-row label.txt { display: block; font-size: 0.82rem; color: var(--muted); margin-bottom: 0.3rem; font-weight: 600; }
        .form-row input[type="text"], .form-row input[type="password"] {
            width: 100%; padding: 0.6rem 0.75rem; border-radius: 8px; border: 1px solid var(--border); background: var(--bg); color: var(--text);
        }
        .check-row { display: flex; align-items: flex-start; gap: 0.6rem; padding: 0.65rem 0.75rem; border: 1px solid var(--border); border-radius: 8px; margin-bottom: 0.6rem; background: var(--card-head); cursor: pointer; }
        .check-row input { margin-top: 0.2rem; }
        .btn-primary { width: 100%; padding: 0.7rem; border-radius: 8px; border: none; background: var(--blue); color: #fff; font-weight: 700; cursor: pointer; }
        .empty { background: var(--card); border: 1px dashed var(--border); border-radius: 12px; padding: 2.5rem 1rem; text-align: center; color: var(--muted); }
        /* Custom Theme-Aware Floating Tooltip */
        #customTooltip {
            position: fixed;
            pointer-events: none;
            z-index: 9999;
            display: none;
            min-width: 190px;
            max-width: 280px;
            padding: 0.65rem 0.8rem;
            border-radius: 10px;
            background: var(--tooltip-bg);
            border: 1px solid var(--tooltip-border);
            box-shadow: var(--tooltip-shadow);
            color: var(--text);
            font-size: 0.78rem;
            line-height: 1.45;
            backdrop-filter: blur(8px);
        }
        #customTooltip .tt-title { font-weight: 700; font-size: 0.84rem; margin-bottom: 0.3rem; border-bottom: 1px solid var(--border); padding-bottom: 0.25rem; }
        #customTooltip .tt-row { display: flex; justify-content: space-between; gap: 0.75rem; }
        #customTooltip .tt-lbl { color: var(--muted); }
    </style>
</head>
<body>
<div id="customTooltip"></div>
<div class="wrap">
    <div class="topbar">
        <div class="title">
            <h1>
                <?php echo htmlspecialchars($privacy['siteTitle'], ENT_QUOTES, 'UTF-8'); ?>
                <?php if ($isLoggedIn): ?>
                    <span class="admin-pill"><?php echo $previewPublic ? '공개 화면 미리보기' : '관리자 로그인됨'; ?></span>
                <?php endif; ?>
            </h1>
            <p><?php echo htmlspecialchars($privacy['siteSubtitle'], ENT_QUOTES, 'UTF-8'); ?></p>
        </div>
        <div class="tabs">
            <button type="button" id="themeToggleBtn" class="tab" title="라이트/다크 테마 전환">라이트 모드</button>
            <a href="?mode=all" class="tab <?php echo (!$showSettings && $modeFilter === 'all') ? 'active' : ''; ?>">전체 내역</a>
            <a href="?mode=real" class="tab <?php echo (!$showSettings && $modeFilter === 'real') ? 'active' : ''; ?>">실전매매</a>
            <?php if (!$hideDemo): ?>
                <a href="?mode=demo" class="tab <?php echo (!$showSettings && $modeFilter === 'demo') ? 'active' : ''; ?>">모의거래</a>
            <?php endif; ?>
            <?php if ($isLoggedIn): ?>
                <a href="?mode=<?php echo $modeFilter; ?><?php echo $previewPublic ? '' : '&preview=public'; ?>" class="tab">
                    <?php echo $previewPublic ? '내 금액 보기' : '공개화면 미리보기'; ?>
                </a>
                <a href="?settings=1" class="tab <?php echo $showSettings ? 'active' : ''; ?>">개인 설정</a>
                <form method="POST" style="margin:0;">
                    <button type="submit" name="logout" value="1" class="tab">로그아웃</button>
                </form>
            <?php else: ?>
                <a href="?settings=1" class="tab <?php echo $showSettings ? 'active' : ''; ?>">설정</a>
            <?php endif; ?>
        </div>
    </div>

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

    <?php if ($showSettings): ?>
        <?php if (!$isLoggedIn): ?>
            <div class="panel-box">
                <h3 style="margin-top:0;">대시보드 관리자 로그인</h3>
                <p style="font-size:0.84rem; color:var(--muted);">브릿지 설치 시 지정한 관리 아이디와 비밀번호를 입력하세요.</p>
                <?php if ($loginError): ?>
                    <div style="color:var(--neg-text); font-size:0.84rem; margin-bottom:0.75rem;"><?php echo htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <form method="POST">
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
            <div class="panel-box">
                <h3 style="margin-top:0;">개인 프라이버시 및 홈페이지 설정</h3>
                <p style="font-size:0.84rem; color:var(--muted);">외부 방문자에게 금액을 가리거나 수익률만 표시하도록 설정할 수 있습니다.</p>
                <?php if ($saveMessage): ?>
                    <div style="padding:0.65rem 0.8rem; border-radius:8px; background:rgba(16,185,129,0.15); color:var(--pos-text); font-size:0.84rem; margin-bottom:0.9rem;">
                        <?php echo htmlspecialchars($saveMessage, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>
                <form method="POST">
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
                            <div style="font-size:0.78rem; color:var(--muted);">로그인하지 않은 외부 방문자에게는 실전매매 기록만 표시합니다.</div>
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

                <div style="margin-top:1.5rem; padding-top:1.25rem; border-top:1px solid var(--border);">
                    <h4 style="margin:0 0 0.4rem;">브릿지 자동 업그레이드 (현재 v<?php echo htmlspecialchars(BridgeUpdater::getCurrentVersion(), ENT_QUOTES, 'UTF-8'); ?>)</h4>
                    <p style="font-size:0.8rem; color:var(--muted); margin:0 0 0.85rem;">
                        GitHub(<code>sailormk2/crypto_bridge</code>)에서 최신 브릿지 코드만 안전하게 내려받아 갱신합니다. (<code>data/</code> 설정·매매일지는 유지됩니다.)
                    </p>
                    <?php if ($updateMessage): ?>
                        <div style="padding:0.6rem 0.8rem; border-radius:8px; background:rgba(16,185,129,0.15); color:var(--pos-text); font-size:0.82rem; margin-bottom:0.75rem;">
                            <?php echo htmlspecialchars($updateMessage, ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($updateError): ?>
                        <div style="padding:0.6rem 0.8rem; border-radius:8px; background:rgba(239,68,68,0.15); color:var(--neg-text); font-size:0.82rem; margin-bottom:0.75rem;">
                            <?php echo htmlspecialchars($updateError, ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                    <?php endif; ?>
                    <form method="POST" style="display:flex; gap:0.6rem; flex-wrap:wrap;">
                        <button type="submit" name="check_update" value="1" class="tab" style="flex:1;">최신 버전 확인</button>
                        <button type="submit" name="run_update" value="1" class="btn-primary" style="flex:1;">최신 버전으로 자동 업데이트</button>
                    </form>
                </div>

                <div style="margin-top:1.5rem; padding-top:1.25rem; border-top:1px solid var(--border);">
                    <h4 style="margin:0 0 0.4rem;">Upbit API 키 갱신 (만료·재발급 시)</h4>
                    <p style="font-size:0.8rem; color:var(--muted); margin:0 0 0.85rem;">
                        기존 Bridge 연결키와 매매일지는 그대로 유지한 채 업비트 API 키만 새로 암호화해 교체합니다.
                    </p>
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
        <?php endif; ?>
    <?php elseif (!$canViewJournal): ?>
        <div class="panel-box">
            <h3 style="margin-top:0;">비공개 매매일지</h3>
            <p style="font-size:0.84rem; color:var(--muted);">소유자가 매매일지를 비공개로 설정했습니다. 로그인 후 열람할 수 있습니다.</p>
            <?php if ($loginError): ?>
                <div style="color:var(--neg-text); font-size:0.84rem; margin-bottom:0.75rem;"><?php echo htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>
            <form method="POST">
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
                    <div class="stat-sub">금액 비공개</div>
                <?php else: ?>
                    <div class="stat-val <?php echo ($summary['todayPnlAmount'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtKrw($summary['todayPnlAmount'] ?? 0); ?></div>
                    <div class="stat-sub">누적 수익률 <?php echo fmtPct($summary['todayPnlPercent'] ?? 0); ?></div>
                <?php endif; ?>
            </div>
            <div class="stat-card">
                <div class="stat-label">이번 주 성과</div>
                <?php if ($hideSummaryAmt): ?>
                    <div class="stat-val <?php echo ($summary['weekPnlPercent'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtPct($summary['weekPnlPercent'] ?? 0); ?></div>
                    <div class="stat-sub">금액 비공개</div>
                <?php else: ?>
                    <div class="stat-val <?php echo ($summary['weekPnlAmount'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtKrw($summary['weekPnlAmount'] ?? 0); ?></div>
                    <div class="stat-sub">누적 수익률 <?php echo fmtPct($summary['weekPnlPercent'] ?? 0); ?></div>
                <?php endif; ?>
            </div>
            <div class="stat-card">
                <div class="stat-label">이번 달 성과</div>
                <?php if ($hideSummaryAmt): ?>
                    <div class="stat-val <?php echo ($summary['monthPnlPercent'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtPct($summary['monthPnlPercent'] ?? 0); ?></div>
                    <div class="stat-sub">금액 비공개</div>
                <?php else: ?>
                    <div class="stat-val <?php echo ($summary['monthPnlAmount'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtKrw($summary['monthPnlAmount'] ?? 0); ?></div>
                    <div class="stat-sub">누적 수익률 <?php echo fmtPct($summary['monthPnlPercent'] ?? 0); ?></div>
                <?php endif; ?>
            </div>
            <div class="stat-card">
                <div class="stat-label">올해 누적 성과</div>
                <?php if ($hideSummaryAmt): ?>
                    <div class="stat-val <?php echo ($summary['yearPnlPercent'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtPct($summary['yearPnlPercent'] ?? 0); ?></div>
                    <div class="stat-sub">금액 비공개</div>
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
            <div class="journal-list">
                <?php foreach ($journals as $idx => $day): ?>
                    <div class="journal-card">
                        <div class="journal-head" onclick="const el = this.nextElementSibling; el.style.display = el.style.display === 'none' ? 'block' : 'none';">
                            <div class="journal-date"><?php echo htmlspecialchars($day['date'], ENT_QUOTES, 'UTF-8'); ?> 매매일지</div>
                            <div class="journal-meta">
                                <span>거래 <strong><?php echo $day['tradeCount']; ?>건</strong> (<?php echo $day['winCount']; ?>승 <?php echo $day['lossCount']; ?>패 · 승률 <?php echo $day['winRate']; ?>%)</span>
                                <?php if ($hideTradeAmt): ?>
                                    <span class="<?php echo $day['avgPnlPercent'] >= 0 ? 'pos' : 'neg'; ?>" style="font-weight:700;">평균 <?php echo fmtPct($day['avgPnlPercent']); ?></span>
                                <?php else: ?>
                                    <span class="<?php echo $day['totalPnlAmount'] >= 0 ? 'pos' : 'neg'; ?>" style="font-weight:700;"><?php echo fmtKrw($day['totalPnlAmount']); ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="table-wrap" style="<?php echo $idx > 2 ? 'display:none;' : ''; ?>">
                            <table>
                                <thead>
                                    <tr>
                                        <th>시각</th>
                                        <th>구분</th>
                                        <th>종목</th>
                                        <th>전략</th>
                                        <th>진입가 → 청산가</th>
                                        <th>수량</th>
                                        <th>손익금</th>
                                        <th>수익률</th>
                                        <th>사유</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($day['trades'] as $tr):
                                        $tz = new DateTimeZone('Asia/Seoul');
                                        $dt = new DateTime('@' . floor(((int) ($tr['exit_time'] ?? 0)) / 1000));
                                        $dt->setTimezone($tz);
                                        $isReal = ($tr['mode'] ?? 'real') === 'real';
                                        $pnlAmt = (float) ($tr['pnl_amount'] ?? 0);
                                        $pnlPct = (float) ($tr['pnl_percent'] ?? 0);
                                        $ttPayload = htmlspecialchars(json_encode([
                                            'title' => ($tr['symbol'] ?? '') . ' (' . ($isReal ? '실전' : '모의') . ')',
                                            'time' => $day['date'] . ' ' . $dt->format('H:i:s'),
                                            'strategy' => (string) ($tr['strategy_name'] ?? ''),
                                            'prices' => $hideTradeAmt ? '비공개' : (number_format((float) ($tr['entry_price'] ?? 0), 2) . ' → ' . number_format((float) ($tr['exit_price'] ?? 0), 2)),
                                            'qty' => $hideTradeAmt ? '비공개' : rtrim(rtrim(number_format((float) ($tr['quantity'] ?? 0), 6), '0'), '.'),
                                            'pnlAmt' => $hideTradeAmt ? '비공개' : fmtKrw($pnlAmt),
                                            'pnlPct' => fmtPct($pnlPct),
                                            'reason' => (string) ($tr['exit_reason'] ?? ''),
                                            'isPos' => $pnlPct >= 0
                                        ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                                    ?>
                                    <tr class="trade-hover-row" data-trade-tooltip="<?php echo $ttPayload; ?>">
                                        <td><?php echo $dt->format('H:i:s'); ?></td>
                                        <td><span class="badge <?php echo $isReal ? 'badge-real' : 'badge-demo'; ?>"><?php echo $isReal ? '실전' : '모의'; ?></span></td>
                                        <td><strong><?php echo htmlspecialchars((string) ($tr['symbol'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                        <td><?php echo htmlspecialchars((string) ($tr['strategy_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td><?php echo $hideTradeAmt ? '*** → ***' : (number_format((float) ($tr['entry_price'] ?? 0), 2) . ' → ' . number_format((float) ($tr['exit_price'] ?? 0), 2)); ?></td>
                                        <td><?php echo $hideTradeAmt ? '***' : rtrim(rtrim(number_format((float) ($tr['quantity'] ?? 0), 6), '0'), '.'); ?></td>
                                        <td class="<?php echo $pnlAmt >= 0 ? 'pos' : 'neg'; ?>"><?php echo $hideTradeAmt ? '***' : fmtKrw($pnlAmt); ?></td>
                                        <td class="<?php echo $pnlPct >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtPct($pnlPct); ?></td>
                                        <td style="color:var(--muted);"><?php echo htmlspecialchars((string) ($tr['exit_reason'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<script>
(function() {
    const root = document.documentElement;
    const themeBtn = document.getElementById('themeToggleBtn');
    const savedTheme = localStorage.getItem('ipick_bridge_theme') || 'dark';
    function applyTheme(t) {
        root.setAttribute('data-theme', t);
        localStorage.setItem('ipick_bridge_theme', t);
        if (themeBtn) themeBtn.textContent = t === 'dark' ? '라이트 모드' : '다크 모드';
        if (typeof drawPnlChart === 'function') drawPnlChart();
    }
    applyTheme(savedTheme);
    if (themeBtn) {
        themeBtn.addEventListener('click', () => {
            applyTheme(root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark');
        });
    }

    // Live ticker polling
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

    // Custom Theme-Aware Floating Tooltip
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

    // Row hover custom tooltips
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
                    `<div class="tt-row"><span class="tt-lbl">손익금</span><span class="${cls}">${d.pnlAmt}</span></div>` +
                    `<div class="tt-row"><span class="tt-lbl">수익률</span><span class="${cls}">${d.pnlPct}</span></div>` +
                    `<div class="tt-row"><span class="tt-lbl">사유</span><span>${d.reason}</span></div>`,
                    e.clientX, e.clientY
                );
            } catch {}
        });
        row.addEventListener('mouseleave', hideTooltip);
    });

    // Interactive PnL / Equity Curve Chart
    const canvas = document.getElementById('pnlChart');
    const chartData = <?php echo json_encode($chartSeries, JSON_UNESCAPED_UNICODE); ?>;
    const hideAmountOnChart = <?php echo $hideSummaryAmt ? 'true' : 'false'; ?>;
    let chartMode = 'cum';
    let hoverIdx = -1;

    document.querySelectorAll('[data-chart-mode]').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('[data-chart-mode]').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            chartMode = btn.getAttribute('data-chart-mode') || 'cum';
            drawPnlChart();
        });
    });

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
            ctx.fillStyle = getCssVar('--muted');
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

        // Grid lines + Y labels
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

        // Zero baseline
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
            // Area gradient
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

            // Line
            ctx.beginPath();
            chartData.forEach((d, i) => {
                const x = xFor(i), y = yFor(vals[i]);
                if (i === 0) ctx.moveTo(x, y);
                else ctx.lineTo(x, y);
            });
            ctx.strokeStyle = blueCol;
            ctx.lineWidth = 2.5;
            ctx.stroke();

            // Points
            chartData.forEach((d, i) => {
                const x = xFor(i), y = yFor(vals[i]);
                ctx.beginPath();
                ctx.arc(x, y, i === hoverIdx ? 5.5 : 3.2, 0, Math.PI * 2);
                ctx.fillStyle = vals[i] >= 0 ? posCol : negCol;
                ctx.fill();
            });
        }

        // X axis date labels (up to 5)
        ctx.fillStyle = getCssVar('--muted');
        ctx.font = '11px sans-serif';
        ctx.textAlign = 'center';
        const step = Math.max(1, Math.ceil(chartData.length / 5));
        for (let i = 0; i < chartData.length; i += step) {
            ctx.fillText(chartData[i].date.slice(5), xFor(i), H - 8);
        }

        // Hover crosshair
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

            showTooltip(
                `<div class="tt-title">${d.date}</div>` +
                `<div class="tt-row"><span class="tt-lbl">거래 / 승률</span><span>${d.tradeCount}건 (${d.winRate}%)</span></div>` +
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
        drawPnlChart();
    }
})();
</script>
</body>
</html>
