<?php
/**
 * iPick Bridge - Trading Journal & Report Storage
 * Supports MySQL (PDO) when configured, with automatic JSON file fallback.
 */

class JournalStore
{
    private $pdo = null;
    private $jsonPath;

    public function __construct($config = [])
    {
        $this->jsonPath = __DIR__ . '/../data/trades.json';

        $dbHost = trim((string) ($config['dbHost'] ?? ''));
        $dbName = trim((string) ($config['dbName'] ?? ''));
        $dbUser = trim((string) ($config['dbUser'] ?? ''));
        $dbPass = (string) ($config['dbPass'] ?? '');

        if ($dbHost !== '' && $dbName !== '' && $dbUser !== '' && class_exists('PDO')) {
            try {
                $dsn = "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4";
                $this->pdo = new PDO($dsn, $dbUser, $dbPass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_TIMEOUT => 5,
                ]);
                $this->ensureTable();
            } catch (Exception $e) {
                error_log('[JournalStore] MySQL connection failed, falling back to JSON: ' . $e->getMessage());
                $this->pdo = null;
            }
        }
    }

    public function isUsingMysql()
    {
        return $this->pdo !== null;
    }

    private function ensureTable()
    {
        if (!$this->pdo) return;
        $sql = "CREATE TABLE IF NOT EXISTS ipick_trades (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            order_id VARCHAR(128) NOT NULL DEFAULT '',
            symbol VARCHAR(32) NOT NULL,
            mode VARCHAR(16) NOT NULL DEFAULT 'real',
            side VARCHAR(16) NOT NULL DEFAULT 'LONG',
            strategy_id VARCHAR(64) NOT NULL DEFAULT '',
            strategy_name VARCHAR(128) NOT NULL DEFAULT '',
            entry_price DOUBLE NOT NULL DEFAULT 0,
            exit_price DOUBLE NOT NULL DEFAULT 0,
            quantity DOUBLE NOT NULL DEFAULT 0,
            pnl_percent DOUBLE NOT NULL DEFAULT 0,
            pnl_amount DOUBLE NOT NULL DEFAULT 0,
            exit_reason VARCHAR(64) NOT NULL DEFAULT '',
            entry_time BIGINT NOT NULL DEFAULT 0,
            exit_time BIGINT NOT NULL DEFAULT 0,
            trade_date DATE NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_trade (order_id, exit_time, symbol),
            KEY idx_trade_date (trade_date),
            KEY idx_mode (mode)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $this->pdo->exec($sql);
    }

    private function normalizeMs($ts)
    {
        $n = (float) $ts;
        if ($n <= 0) return (int) round(microtime(true) * 1000);
        if ($n < 1000000000000) return (int) round($n * 1000);
        return (int) round($n);
    }

    public function recordTrade($trade)
    {
        if (!is_array($trade) || empty($trade['symbol'])) {
            return false;
        }

        $orderId = substr((string) ($trade['orderId'] ?? $trade['order_id'] ?? ''), 0, 128);
        $symbol = substr((string) $trade['symbol'], 0, 32);
        $isDemoFlag = !empty($trade['isDemo']) || strtolower((string) ($trade['mode'] ?? $trade['tradingMode'] ?? 'real')) === 'demo';
        $mode = $isDemoFlag ? 'demo' : 'real';
        $side = substr((string) ($trade['type'] ?? $trade['side'] ?? 'LONG'), 0, 16);
        $strategyId = substr((string) ($trade['strategyId'] ?? ''), 0, 64);
        $strategyName = substr((string) ($trade['strategyName'] ?? $strategyId ?: 'Manual'), 0, 128);
        $entryPrice = (float) ($trade['entryPrice'] ?? $trade['price'] ?? 0);
        $exitPrice = (float) ($trade['exitPrice'] ?? $trade['price'] ?? 0);
        $quantity = (float) ($trade['quantity'] ?? 0);
        $pnlPercent = (float) ($trade['pnl'] ?? $trade['pnlPercent'] ?? 0);
        $pnlAmount = (float) ($trade['pnlAmount'] ?? 0);
        $exitReason = substr((string) ($trade['exitReason'] ?? ''), 0, 64);
        $entryTime = $this->normalizeMs($trade['entryTime'] ?? 0);
        $exitTime = $this->normalizeMs($trade['exitTime'] ?? ($trade['timestamp'] ?? 0));

        $tz = new DateTimeZone('Asia/Seoul');
        $dt = new DateTime('@' . floor($exitTime / 1000));
        $dt->setTimezone($tz);
        $tradeDate = $dt->format('Y-m-d');

        if ($this->pdo) {
            try {
                $stmt = $this->pdo->prepare(
                    "INSERT IGNORE INTO ipick_trades
                    (order_id, symbol, mode, side, strategy_id, strategy_name, entry_price, exit_price, quantity, pnl_percent, pnl_amount, exit_reason, entry_time, exit_time, trade_date)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $orderId, $symbol, $mode, $side, $strategyId, $strategyName,
                    $entryPrice, $exitPrice, $quantity, $pnlPercent, $pnlAmount,
                    $exitReason, $entryTime, $exitTime, $tradeDate
                ]);
                return true;
            } catch (Exception $e) {
                error_log('[JournalStore] MySQL insert failed: ' . $e->getMessage());
            }
        }

        // JSON fallback
        $fp = @fopen($this->jsonPath, 'c+');
        if (!$fp) return false;
        flock($fp, LOCK_EX);
        $raw = stream_get_contents($fp);
        $list = $raw ? json_decode($raw, true) : [];
        if (!is_array($list)) $list = [];

        $dupKey = $orderId . '|' . $exitTime . '|' . $symbol;
        foreach ($list as $item) {
            $k = ($item['order_id'] ?? '') . '|' . ($item['exit_time'] ?? 0) . '|' . ($item['symbol'] ?? '');
            if ($k === $dupKey) {
                flock($fp, LOCK_UN);
                fclose($fp);
                return true;
            }
        }

        array_unshift($list, [
            'order_id' => $orderId,
            'symbol' => $symbol,
            'mode' => $mode,
            'side' => $side,
            'strategy_id' => $strategyId,
            'strategy_name' => $strategyName,
            'entry_price' => $entryPrice,
            'exit_price' => $exitPrice,
            'quantity' => $quantity,
            'pnl_percent' => $pnlPercent,
            'pnl_amount' => $pnlAmount,
            'exit_reason' => $exitReason,
            'entry_time' => $entryTime,
            'exit_time' => $exitTime,
            'trade_date' => $tradeDate,
        ]);

        if (count($list) > 5000) {
            $list = array_slice($list, 0, 5000);
        }

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($list, JSON_UNESCAPED_UNICODE));
        flock($fp, LOCK_UN);
        fclose($fp);
        return true;
    }

    public function recordTradesBatch($trades)
    {
        if (!is_array($trades)) return 0;
        $saved = 0;
        foreach ($trades as $trade) {
            if (is_array($trade) && !empty($trade['symbol']) && $this->recordTrade($trade)) {
                $saved++;
            }
        }
        return $saved;
    }

    public function getTrades($modeFilter = 'all', $limit = 1000)
    {
        $mode = in_array($modeFilter, ['real', 'demo'], true) ? $modeFilter : 'all';

        if ($this->pdo) {
            if ($mode === 'all') {
                $stmt = $this->pdo->prepare("SELECT * FROM ipick_trades ORDER BY exit_time DESC LIMIT ?");
                $stmt->bindValue(1, (int) $limit, PDO::PARAM_INT);
            } else {
                $stmt = $this->pdo->prepare("SELECT * FROM ipick_trades WHERE mode = ? ORDER BY exit_time DESC LIMIT ?");
                $stmt->bindValue(1, $mode, PDO::PARAM_STR);
                $stmt->bindValue(2, (int) $limit, PDO::PARAM_INT);
            }
            $stmt->execute();
            return $stmt->fetchAll();
        }

        if (!file_exists($this->jsonPath)) return [];
        $list = json_decode((string) file_get_contents($this->jsonPath), true);
        if (!is_array($list)) return [];

        if ($mode !== 'all') {
            $list = array_values(array_filter($list, function ($t) use ($mode) {
                return ($t['mode'] ?? 'real') === $mode;
            }));
        }

        usort($list, function ($a, $b) {
            return ($b['exit_time'] ?? 0) <=> ($a['exit_time'] ?? 0);
        });

        return array_slice($list, 0, $limit);
    }

    /**
     * Compute peak concurrent invested capital (sweep-line over entry_time..exit_time)
     * and capital-based ROI (%) = totalPnlAmount / peakConcurrentCapital * 100.
     */
    private function computeCapitalMetrics($trades)
    {
        $events = [];
        $singleMax = 0.0;
        $totalPnl = 0.0;

        foreach ($trades as $t) {
            $pnlAmt = (float) ($t['pnl_amount'] ?? 0);
            $pnlPct = (float) ($t['pnl_percent'] ?? 0);
            $totalPnl += $pnlAmt;

            $cost = (float) ($t['entry_price'] ?? 0) * (float) ($t['quantity'] ?? 0);
            if ($cost <= 0 && $pnlAmt != 0 && $pnlPct != 0) {
                $cost = abs($pnlAmt / ($pnlPct / 100.0));
            }
            if ($cost <= 0) continue;

            if ($cost > $singleMax) $singleMax = $cost;

            $entryTs = (int) ($t['entry_time'] ?? 0);
            $exitTs = (int) ($t['exit_time'] ?? 0);
            if ($entryTs > 0 && $exitTs >= $entryTs) {
                $events[] = ['ts' => $entryTs, 'type' => 1, 'delta' => $cost];
                $events[] = ['ts' => $exitTs, 'type' => -1, 'delta' => -$cost];
            }
        }

        usort($events, function ($a, $b) {
            if ($a['ts'] !== $b['ts']) return $a['ts'] <=> $b['ts'];
            return $a['type'] <=> $b['type']; // close (-1) before open (1) on identical timestamps
        });

        $running = 0.0;
        $peak = $singleMax;
        foreach ($events as $ev) {
            $running += $ev['delta'];
            if ($running > $peak) $peak = $running;
            if ($running < 0) $running = 0.0;
        }

        $roi = $peak > 0 ? round(($totalPnl / $peak) * 100, 2) : 0.0;
        return [
            'peakInvested' => round($peak),
            'totalPnl' => $totalPnl,
            'roiPercent' => $roi,
        ];
    }

    public function getSummaryAndJournals($modeFilter = 'all')
    {
        $trades = $this->getTrades($modeFilter, 2000);
        $tz = new DateTimeZone('Asia/Seoul');
        $now = new DateTime('now', $tz);
        $todayStr = $now->format('Y-m-d');
        $weekStartStr = (clone $now)->modify('monday this week')->format('Y-m-d');
        $monthPrefix = $now->format('Y-m-');
        $yearPrefix = $now->format('Y-');

        $summary = [
            'totalTrades' => 0,
            'winCount' => 0,
            'lossCount' => 0,
            'winRate' => 0,
            'totalPnlAmount' => 0,
            'todayPnlAmount' => 0,
            'weekPnlAmount' => 0,
            'monthPnlAmount' => 0,
            'yearPnlAmount' => 0,
            'todayPnlPercent' => 0,
            'weekPnlPercent' => 0,
            'monthPnlPercent' => 0,
            'yearPnlPercent' => 0,
            'totalPnlPercent' => 0,
            'todayInvested' => 0,
            'weekInvested' => 0,
            'monthInvested' => 0,
            'yearInvested' => 0,
            'totalInvested' => 0,
        ];
        $buckets = ['today' => [], 'week' => [], 'month' => [], 'year' => []];
        $byDate = [];

        foreach ($trades as $t) {
            $pnlAmt = (float) ($t['pnl_amount'] ?? 0);
            $pnlPct = (float) ($t['pnl_percent'] ?? 0);
            $date = (string) ($t['trade_date'] ?? $todayStr);
            $isWin = ($pnlAmt > 0 || ($pnlAmt == 0 && $pnlPct > 0));

            $summary['totalTrades']++;
            if ($isWin) $summary['winCount']++;
            else $summary['lossCount']++;
            $summary['totalPnlAmount'] += $pnlAmt;

            if ($date === $todayStr) { $summary['todayPnlAmount'] += $pnlAmt; $buckets['today'][] = $t; }
            if ($date >= $weekStartStr) { $summary['weekPnlAmount'] += $pnlAmt; $buckets['week'][] = $t; }
            if (strpos($date, $monthPrefix) === 0) { $summary['monthPnlAmount'] += $pnlAmt; $buckets['month'][] = $t; }
            if (strpos($date, $yearPrefix) === 0) { $summary['yearPnlAmount'] += $pnlAmt; $buckets['year'][] = $t; }

            if (!isset($byDate[$date])) {
                $byDate[$date] = [
                    'date' => $date,
                    'tradeCount' => 0,
                    'winCount' => 0,
                    'lossCount' => 0,
                    'winRate' => 0,
                    'totalPnlAmount' => 0,
                    'sumPnlPercent' => 0,
                    'avgPnlPercent' => 0,
                    'peakInvested' => 0,
                    'roiPercent' => 0,
                    'trades' => [],
                ];
            }
            $byDate[$date]['tradeCount']++;
            if ($isWin) $byDate[$date]['winCount']++;
            else $byDate[$date]['lossCount']++;
            $byDate[$date]['totalPnlAmount'] += $pnlAmt;
            $byDate[$date]['sumPnlPercent'] += $pnlPct;
            $byDate[$date]['trades'][] = $t;
        }

        $totalCap = $this->computeCapitalMetrics($trades);
        $todayCap = $this->computeCapitalMetrics($buckets['today']);
        $weekCap = $this->computeCapitalMetrics($buckets['week']);
        $monthCap = $this->computeCapitalMetrics($buckets['month']);
        $yearCap = $this->computeCapitalMetrics($buckets['year']);

        if ($summary['totalTrades'] > 0) {
            $summary['winRate'] = round(($summary['winCount'] / $summary['totalTrades']) * 100, 1);
        }
        $summary['totalInvested'] = $totalCap['peakInvested'];
        $summary['totalPnlPercent'] = $totalCap['roiPercent'];
        $summary['todayInvested'] = $todayCap['peakInvested'];
        $summary['todayPnlPercent'] = $todayCap['roiPercent'];
        $summary['weekInvested'] = $weekCap['peakInvested'];
        $summary['weekPnlPercent'] = $weekCap['roiPercent'];
        $summary['monthInvested'] = $monthCap['peakInvested'];
        $summary['monthPnlPercent'] = $monthCap['roiPercent'];
        $summary['yearInvested'] = $yearCap['peakInvested'];
        $summary['yearPnlPercent'] = $yearCap['roiPercent'];

        krsort($byDate);
        $journals = [];
        foreach ($byDate as $d) {
            $d['winRate'] = $d['tradeCount'] > 0 ? round(($d['winCount'] / $d['tradeCount']) * 100, 1) : 0;
            $d['avgPnlPercent'] = $d['tradeCount'] > 0 ? round($d['sumPnlPercent'] / $d['tradeCount'], 2) : 0;
            $dayCap = $this->computeCapitalMetrics($d['trades']);
            $d['peakInvested'] = $dayCap['peakInvested'];
            $d['roiPercent'] = $dayCap['roiPercent'];
            unset($d['sumPnlPercent']);
            $journals[] = $d;
        }

        return [
            'summary' => $summary,
            'journals' => $journals,
            'storage' => $this->isUsingMysql() ? 'mysql' : 'json',
        ];
    }

    /**
     * Fetch live Upbit public tickers for BTC, ETH, XRP (5-second file cache)
     */
    public static function getPublicTickers()
    {
        $cacheFile = __DIR__ . '/../data/ticker_cache.json';
        if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 5) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && count($cached) > 0) {
                return $cached;
            }
        }

        $url = 'https://api.upbit.com/v1/ticker?markets=KRW-BTC,KRW-ETH,KRW-XRP';
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code === 200 && $resp) {
            $decoded = json_decode($resp, true);
            if (is_array($decoded) && count($decoded) > 0) {
                @file_put_contents($cacheFile, json_encode($decoded), LOCK_EX);
                return $decoded;
            }
        }

        return [];
    }

    /**
     * Fetch Upbit market Korean names (cached for 1 hour in data/market_names.json)
     */
    public static function getMarketNames()
    {
        $cacheFile = __DIR__ . '/../data/market_names.json';
        if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 3600) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && count($cached) > 0) {
                return $cached;
            }
        }

        $url = 'https://api.upbit.com/v1/market/all?isDetails=false';
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 4);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code === 200 && $resp) {
            $decoded = json_decode($resp, true);
            if (is_array($decoded) && count($decoded) > 0) {
                $map = [];
                foreach ($decoded as $item) {
                    if (!empty($item['market']) && !empty($item['korean_name'])) {
                        $map[(string) $item['market']] = (string) $item['korean_name'];
                    }
                }
                if (count($map) > 0) {
                    @file_put_contents($cacheFile, json_encode($map, JSON_UNESCAPED_UNICODE), LOCK_EX);
                    return $map;
                }
            }
        }

        if (file_exists($cacheFile)) {
            $stale = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($stale)) return $stale;
        }
        return [];
    }

    public static function getPrivacySettings()
    {
        $defaults = [
            'siteTitle' => 'Trading Journal & Market Board',
            'siteSubtitle' => '실시간 주요 코인 시세와 개인 실전/모의 매매일지를 한눈에 확인합니다.',
            'hideTotalSummaryAmounts' => false,
            'hideTradeAmounts' => false,
            'hideDemoTrades' => false,
            'hideRealTrades' => false,
            'requireLoginForAll' => false,
        ];
        $path = __DIR__ . '/../data/privacy.php';
        if (file_exists($path)) {
            $loaded = include $path;
            if (is_array($loaded)) {
                return array_merge($defaults, $loaded);
            }
        }
        return $defaults;
    }

    public static function savePrivacySettings($settings)
    {
        $path = __DIR__ . '/../data/privacy.php';
        $clean = [
            'siteTitle' => substr(trim((string) ($settings['siteTitle'] ?? 'Trading Journal & Market Board')), 0, 80),
            'siteSubtitle' => substr(trim((string) ($settings['siteSubtitle'] ?? '')), 0, 160),
            'hideTotalSummaryAmounts' => !empty($settings['hideTotalSummaryAmounts']),
            'hideTradeAmounts' => !empty($settings['hideTradeAmounts']),
            'hideDemoTrades' => !empty($settings['hideDemoTrades']),
            'hideRealTrades' => !empty($settings['hideRealTrades']),
            'requireLoginForAll' => !empty($settings['requireLoginForAll']),
        ];
        $php = "<?php\nif (!defined('IPICK_BRIDGE')) { http_response_code(403); exit('Forbidden'); }\nreturn " . var_export($clean, true) . ";\n";
        $ok = file_put_contents($path, $php, LOCK_EX) !== false;
        if ($ok) {
            @chmod($path, 0600);
        }
        return $ok;
    }
}
?>
