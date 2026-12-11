<?php
/**
 * iPick Bridge - Trading Journal & Live Market Dashboard
 * Displays live BTC / ETH / XRP prices, Real/Demo summary (Day/Week/Month/Year),
 * and daily trading journal board with expandable trade details.
 */

define('IPICK_BRIDGE', true);
session_start();

require_once __DIR__ . '/utils/crypto.php';
require_once __DIR__ . '/utils/journal.php';

$configPhpPath = __DIR__ . '/data/config.php';
$configJsonPath = __DIR__ . '/data/config.json';
$config = [];
if (file_exists($configPhpPath)) {
    $config = include $configPhpPath;
} elseif (file_exists($configJsonPath)) {
    $config = json_decode((string) file_get_contents($configJsonPath), true) ?: [];
}

// AJAX endpoint for live tickers (BTC, ETH, XRP)
if (isset($_GET['tickers'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['tickers' => JournalStore::getPublicTickers()]);
    exit;
}

$isLocked = !empty($config['dashboardPrivate']);
$unlocked = !$isLocked || !empty($_SESSION['ipick_dash_unlocked']);
$loginError = '';

if (isset($_POST['logout'])) {
    unset($_SESSION['ipick_dash_unlocked']);
    $unlocked = false;
}

if ($isLocked && !$unlocked && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['unlock_passphrase'])) {
    $pw = (string) ($_POST['unlock_passphrase'] ?? '');
    $test = Crypto::decrypt($config['upbitKey'] ?? '', $pw);
    if ($test !== false && $test !== '') {
        $_SESSION['ipick_dash_unlocked'] = true;
        $unlocked = true;
    } else {
        $loginError = '암호가 올바르지 않습니다.';
    }
}

$modeFilter = $_GET['mode'] ?? 'all';
if (!in_array($modeFilter, ['all', 'real', 'demo'], true)) {
    $modeFilter = 'all';
}

$journalStore = new JournalStore($config);
$data = $unlocked ? $journalStore->getSummaryAndJournals($modeFilter) : ['summary' => [], 'journals' => [], 'storage' => ''];
$summary = $data['summary'] ?? [];
$journals = $data['journals'] ?? [];
$tickers = JournalStore::getPublicTickers();

function fmtKrw($val) {
    $num = (float) $val;
    $sign = $num > 0 ? '+' : '';
    return $sign . number_format(round($num)) . '원';
}
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>iPick Bridge | 매매일지 &amp; 수익 대시보드</title>
    <style>
        :root {
            --bg: #0b1120;
            --card: #111827;
            --card-alt: #1e293b;
            --border: #263248;
            --text: #f1f5f9;
            --muted: #94a3b8;
            --blue: #3b82f6;
            --green: #10b981;
            --red: #ef4444;
            --amber: #f59e0b;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 1.5rem 1rem 3rem;
            background: radial-gradient(circle at top right, #172554 0%, var(--bg) 45%);
            color: var(--text);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Noto Sans KR", sans-serif;
        }
        .wrap { max-width: 1120px; margin: 0 auto; }
        .topbar {
            display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center;
            gap: 1rem; margin-bottom: 1.25rem;
        }
        .title h1 { margin: 0; font-size: 1.4rem; display: flex; align-items: center; gap: 0.5rem; }
        .title p { margin: 0.25rem 0 0; font-size: 0.85rem; color: var(--muted); }
        .tabs { display: flex; gap: 0.45rem; flex-wrap: wrap; }
        .tab {
            padding: 0.48rem 0.95rem; border-radius: 8px; border: 1px solid var(--border);
            background: var(--card); color: var(--muted); text-decoration: none; font-size: 0.85rem; font-weight: 600;
        }
        .tab.active { background: var(--blue); border-color: var(--blue); color: #fff; }
        .ticker-grid {
            display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 0.85rem; margin-bottom: 1.25rem;
        }
        .ticker-card {
            background: rgba(17, 24, 39, 0.92); border: 1px solid var(--border);
            border-radius: 12px; padding: 0.95rem 1.1rem;
            display: flex; justify-content: space-between; align-items: center;
        }
        .ticker-name { font-size: 0.8rem; color: var(--muted); font-weight: 600; }
        .ticker-price { font-size: 1.2rem; font-weight: 700; margin-top: 0.2rem; }
        .ticker-chg { font-size: 0.85rem; font-weight: 700; padding: 0.25rem 0.55rem; border-radius: 6px; }
        .up { color: #34d399; background: rgba(16, 185, 129, 0.12); }
        .down { color: #f87171; background: rgba(239, 68, 68, 0.12); }
        .summary-grid {
            display: grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
            gap: 0.85rem; margin-bottom: 1.5rem;
        }
        .stat-card {
            background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 1rem;
        }
        .stat-label { font-size: 0.78rem; color: var(--muted); }
        .stat-val { font-size: 1.25rem; font-weight: 700; margin-top: 0.35rem; }
        .pos { color: #34d399; }
        .neg { color: #f87171; }
        .journal-list { display: flex; flex-direction: column; gap: 1rem; }
        .journal-card {
            background: var(--card); border: 1px solid var(--border); border-radius: 12px; overflow: hidden;
        }
        .journal-head {
            padding: 1rem 1.2rem; background: rgba(30, 41, 59, 0.55);
            display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 0.75rem;
            cursor: pointer;
        }
        .journal-date { font-size: 1.02rem; font-weight: 700; }
        .journal-meta { display: flex; gap: 0.9rem; align-items: center; font-size: 0.85rem; color: var(--muted); flex-wrap: wrap; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 0.84rem; }
        th, td { padding: 0.7rem 0.9rem; text-align: left; border-top: 1px solid var(--border); white-space: nowrap; }
        th { color: var(--muted); font-weight: 600; background: rgba(15, 23, 42, 0.55); }
        .badge {
            display: inline-block; padding: 0.18rem 0.5rem; border-radius: 999px; font-size: 0.74rem; font-weight: 700;
        }
        .badge-real { background: rgba(59, 130, 246, 0.18); color: #60a5fa; }
        .badge-demo { background: rgba(245, 158, 11, 0.18); color: #fbbf24; }
        .empty {
            background: var(--card); border: 1px dashed var(--border); border-radius: 12px;
            padding: 2.5rem 1rem; text-align: center; color: var(--muted);
        }
        .lock-box {
            max-width: 400px; margin: 4rem auto; background: var(--card); border: 1px solid var(--border);
            border-radius: 12px; padding: 1.75rem; text-align: center;
        }
        .lock-box input {
            width: 100%; padding: 0.65rem 0.8rem; border-radius: 8px; border: 1px solid var(--border);
            background: var(--bg); color: var(--text); margin: 0.85rem 0;
        }
        .lock-box button {
            width: 100%; padding: 0.7rem; border-radius: 8px; border: none;
            background: var(--blue); color: #fff; font-weight: 700; cursor: pointer;
        }
    </style>
</head>
<body>
<div class="wrap">
    <div class="topbar">
        <div class="title">
            <h1>Trading Journal &amp; Market Board</h1>
            <p>실시간 주요 코인 시세와 개인 실전/모의 매매일지를 한눈에 확인합니다.</p>
        </div>
        <div class="tabs">
            <a href="?mode=all" class="tab <?php echo $modeFilter === 'all' ? 'active' : ''; ?>">전체 내역</a>
            <a href="?mode=real" class="tab <?php echo $modeFilter === 'real' ? 'active' : ''; ?>">실전매매</a>
            <a href="?mode=demo" class="tab <?php echo $modeFilter === 'demo' ? 'active' : ''; ?>">모의거래</a>
            <a href="index.php" class="tab">브릿지 설정</a>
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

    <?php if (!$unlocked): ?>
        <div class="lock-box">
            <h3 style="margin-top:0;">비공개 매매일지</h3>
            <p style="font-size:0.85rem; color:var(--muted);">브릿지 설치 시 설정한 Passphrase를 입력해 열람하세요.</p>
            <?php if ($loginError): ?>
                <div style="color:#f87171; font-size:0.84rem;"><?php echo htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>
            <form method="POST">
                <input type="password" name="unlock_passphrase" placeholder="Passphrase 입력" required>
                <button type="submit">열람하기</button>
            </form>
        </div>
    <?php else: ?>
        <!-- Summary Cards -->
        <div class="summary-grid">
            <div class="stat-card">
                <div class="stat-label">오늘 손익</div>
                <div class="stat-val <?php echo ($summary['todayPnlAmount'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtKrw($summary['todayPnlAmount'] ?? 0); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">이번 주 손익</div>
                <div class="stat-val <?php echo ($summary['weekPnlAmount'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtKrw($summary['weekPnlAmount'] ?? 0); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">이번 달 손익</div>
                <div class="stat-val <?php echo ($summary['monthPnlAmount'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtKrw($summary['monthPnlAmount'] ?? 0); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">올해 누적 손익</div>
                <div class="stat-val <?php echo ($summary['yearPnlAmount'] ?? 0) >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtKrw($summary['yearPnlAmount'] ?? 0); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">전체 승률 / 거래수</div>
                <div class="stat-val"><?php echo ($summary['winRate'] ?? 0); ?>% <span style="font-size:0.85rem; color:var(--muted);">(<?php echo ($summary['totalTrades'] ?? 0); ?>건)</span></div>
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
                                <span class="<?php echo $day['totalPnlAmount'] >= 0 ? 'pos' : 'neg'; ?>" style="font-weight:700;"><?php echo fmtKrw($day['totalPnlAmount']); ?></span>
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
                                    ?>
                                    <tr>
                                        <td><?php echo $dt->format('H:i:s'); ?></td>
                                        <td><span class="badge <?php echo $isReal ? 'badge-real' : 'badge-demo'; ?>"><?php echo $isReal ? '실전' : '모의'; ?></span></td>
                                        <td><strong><?php echo htmlspecialchars((string) ($tr['symbol'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                        <td><?php echo htmlspecialchars((string) ($tr['strategy_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td><?php echo number_format((float) ($tr['entry_price'] ?? 0), 2); ?> → <?php echo number_format((float) ($tr['exit_price'] ?? 0), 2); ?></td>
                                        <td><?php echo rtrim(rtrim(number_format((float) ($tr['quantity'] ?? 0), 6), '0'), '.'); ?></td>
                                        <td class="<?php echo $pnlAmt >= 0 ? 'pos' : 'neg'; ?>"><?php echo fmtKrw($pnlAmt); ?></td>
                                        <td class="<?php echo $pnlPct >= 0 ? 'pos' : 'neg'; ?>"><?php echo ($pnlPct > 0 ? '+' : '') . number_format($pnlPct, 2); ?>%</td>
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
</script>
</body>
</html>
