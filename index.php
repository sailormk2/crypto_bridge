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

/**
 * iPick Bridge - Bridge Setup & Info (v2.0 Hardened)
 * Saves configuration to PHP-guarded data/config.php and generates a 64-hex Bridge API Key.
 */
require_once __DIR__ . '/utils/crypto.php';

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

$configPhpPath = __DIR__ . '/data/config.php';
$configJsonPath = __DIR__ . '/data/config.json';
clearstatcache();
$isInstalled = file_exists($configPhpPath) || file_exists($configJsonPath);

$message = '';
$error = '';
$generatedApiKey = '';
$generatedBridgePublicKey = '';
$generatedFeedToken = '';
$keptExistingSecret = false;

// Get Server Public IP for Upbit whitelist convenience
$serverIp = $_SERVER['SERVER_ADDR'] ?? 'Unknown';
$externalIp = @file_get_contents('https://api.ipify.org');
if ($externalIp) {
    $serverIp = trim($externalIp);
}

if ($isInstalled && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $error = "이미 설정이 완료된 상태입니다. 재설정하려면 서버에서 data/config.php (또는 config.json) 파일을 삭제하세요.";
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['setup'])) {
    $telegramId = trim($_POST['telegramId'] ?? '');
    $passphrase = trim($_POST['passphrase'] ?? '');
    $upbitKey = trim($_POST['upbitKey'] ?? '');
    $upbitSecret = trim($_POST['upbitSecret'] ?? '');
    $serverPairingKey = trim($_POST['serverPairingKey'] ?? '');
    $customApiKey = trim($_POST['bridgeApiKey'] ?? '');
    $allowedIpsRaw = trim($_POST['allowedIps'] ?? '');

    if (!$telegramId || !$passphrase || !$upbitKey || !$upbitSecret) {
        $error = "필수 필드를 모두 입력해주세요.";
    } else {
        try {
            if ($serverPairingKey !== '') {
                $ecdhResult = Crypto::deriveBridgeKeyFromServerToken($serverPairingKey, $telegramId);
                $bridgeApiKey = $ecdhResult['bridgeApiKey'];
                $generatedBridgePublicKey = $ecdhResult['bridgePublicKey'];
            } else {
                $bridgeApiKey = $customApiKey !== '' ? $customApiKey : Crypto::generateSecret(64);
            }
        } catch (Exception $e) {
            $error = $e->getMessage();
            $bridgeApiKey = '';
        }

        if ($error === '') {
                $allowedIps = [];
            if ($allowedIpsRaw !== '') {
                foreach (explode(',', $allowedIpsRaw) as $ip) {
                    $ip = trim($ip);
                    if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                        $allowedIps[] = $ip;
                    }
                }
            }

            $dashUser = trim($_POST['dashboardUser'] ?? '');
            $dashPass = (string) ($_POST['dashboardPass'] ?? '');
            if ($dashUser === '') $dashUser = $telegramId;
            if ($dashPass === '') $dashPass = $passphrase;

            $config = [
                'telegramId' => $telegramId,
                'upbitKey' => Crypto::encrypt($upbitKey, $passphrase),
                'upbitSecret' => Crypto::encrypt($upbitSecret, $passphrase),
                'bridgeApiKey' => $bridgeApiKey,
                'allowedIps' => $allowedIps,
                'dbHost' => trim($_POST['dbHost'] ?? ''),
                'dbName' => trim($_POST['dbName'] ?? ''),
                'dbUser' => trim($_POST['dbUser'] ?? ''),
                'dbPass' => (string) ($_POST['dbPass'] ?? ''),
                'dashboardUser' => $dashUser,
                'dashboardPassHash' => password_hash($dashPass, PASSWORD_DEFAULT),
                'dashboardPrivate' => !empty($_POST['dashboardPrivate']),
                'updatedAt' => date('Y-m-d H:i:s')
            ];

            $phpExport = "<?php\nif (!defined('IPICK_BRIDGE')) { http_response_code(403); exit('Forbidden'); }\nreturn " . var_export($config, true) . ";\n";

            if (!is_dir(__DIR__ . '/data')) {
                @mkdir(__DIR__ . '/data', 0750, true);
            }

            if (file_put_contents($configPhpPath, $phpExport, LOCK_EX) !== false) {
                @chmod($configPhpPath, 0600);
                // 읽기 전용 계좌 피드(utils/feed.php)용 비밀값. 이미 있으면 덮어쓰지 않는다.
                $secretEnv = getenv('IPICK_AUTO_SECRET');
                $secretPath = (is_string($secretEnv) && $secretEnv !== '' && is_file($secretEnv))
                    ? $secretEnv
                    : __DIR__ . '/data/auto_secret.php';
                if (!is_file($secretPath)) {
                    $feedToken = bin2hex(random_bytes(32));
                    $secretExport = "<?php\nif (!defined('IPICK_BRIDGE')) { http_response_code(403); exit('Forbidden'); }\nreturn " . var_export([
                        'token' => $feedToken,
                        'passphrase' => $passphrase,
                        'min_interval' => 20,
                        'max_orders_per_run' => 8,
                        'max_cancels_per_run' => 10,
                    ], true) . ";\n";
                    if (@file_put_contents($secretPath, $secretExport, LOCK_EX) !== false) {
                        @chmod($secretPath, 0600);
                        $generatedFeedToken = $feedToken;
                    }
                } else {
                    // 기존 파일의 비밀값은 건드리지 않는다. 패스프레이즈를 바꿨다면 파일도 맞춰야 한다.
                    $keptExistingSecret = true;
                }
                if ($generatedBridgePublicKey !== '') {
                    $message = "ECDH 보안 페어링 설치가 완료되었습니다! 아래 Bridge Public Key(IPB1:...)를 복사하여 아이봇 설정에 입력하세요. (새로고침 후 다시 표시되지 않습니다)";
                } else {
                    $generatedApiKey = $bridgeApiKey;
                    $message = "설치가 완료되었습니다! 아래 Bridge API Key를 지금 복사하여 아이봇 설정에 입력하세요. (새로고침 후 다시 표시되지 않습니다)";
                }
                if ($keptExistingSecret) {
                    $message .= " data/auto_secret.php 가 이미 있어 그대로 두었습니다. 복호화 암호를 바꿨다면 그 파일의 passphrase 도 새 값으로 맞춰 주세요.";
                }
                $isInstalled = true;
            } else {
                $error = "설정 파일 저장에 실패했습니다. data/ 폴더 권한(755/750)을 확인하세요.";
            }
        }
    }
}

$scheme = 'https';
$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
$endpointUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $basePath . '/api.php';
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>iPick Bridge | Setup</title>
    <style>
        :root {
            --bg-primary: #0f172a;
            --bg-secondary: #1e293b;
            --primary: #3b82f6;
            --text-primary: #f8fafc;
            --text-secondary: #94a3b8;
            --border: #334155;
            --success: #10b981;
            --error: #ef4444;
        }
        *, *::before, *::after { box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background-color: var(--bg-primary);
            color: var(--text-primary);
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            margin: 0;
            padding: 1rem;
        }
        .container {
            background-color: var(--bg-secondary);
            padding: 2rem;
            border-radius: 12px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.3);
            width: 100%;
            max-width: 480px;
            border: 1px solid var(--border);
        }
        .container { min-width: 0; overflow-wrap: anywhere; }
        @media (max-width: 480px) { .container { padding: 1rem; } h1 { flex-wrap: wrap; } }
        h1 { font-size: 1.45rem; margin: 0 0 0.35rem 0; display: flex; align-items: center; gap: 0.5rem; }
        p { color: var(--text-secondary); font-size: 0.88rem; margin: 0 0 1.25rem 0; }
        .form-group { margin-bottom: 0.9rem; }
        label { display: block; margin-bottom: 0.3rem; font-size: 0.82rem; font-weight: 600; color: var(--text-secondary); }
        input {
            width: 100%;
            padding: 0.6rem 0.75rem;
            border-radius: 6px;
            border: 1px solid var(--border);
            background-color: var(--bg-primary);
            color: var(--text-primary);
            box-sizing: border-box;
            font-size: 0.92rem;
        }
        input:focus { outline: none; border-color: var(--primary); }
        button {
            width: 100%;
            padding: 0.75rem;
            border-radius: 6px;
            border: none;
            background-color: var(--primary);
            color: white;
            font-weight: 700;
            cursor: pointer;
            margin-top: 0.5rem;
        }
        button:hover { opacity: 0.92; }
        .alert { padding: 0.75rem; border-radius: 6px; margin-bottom: 1rem; font-size: 0.86rem; line-height: 1.45; }
        .alert-success { background: rgba(16, 185, 129, 0.12); color: var(--success); border: 1px solid rgba(16, 185, 129, 0.3); }
        .alert-error { background: rgba(239, 68, 68, 0.12); color: var(--error); border: 1px solid rgba(239, 68, 68, 0.3); }
        .status-badge { display: inline-block; padding: 0.2rem 0.5rem; border-radius: 4px; font-size: 0.7rem; font-weight: bold; text-transform: uppercase; }
        .status-on { background: var(--success); color: var(--bg-primary); }
        .status-off { background: var(--border); color: var(--text-secondary); }
        .copy-box {
            background: var(--bg-primary);
            border: 1px solid var(--border);
            padding: 0.6rem 0.75rem;
            border-radius: 6px;
            font-family: monospace;
            font-size: 0.82rem;
            word-break: break-all;
            cursor: pointer;
            margin-top: 0.35rem;
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>iPick Bridge v2.0
            <span class="status-badge <?php echo $isInstalled ? 'status-on' : 'status-off'; ?>">
                <?php echo $isInstalled ? 'Locked' : 'Not Setup'; ?>
            </span>
        </h1>
        <p>외부 신호를 HMAC 보안 인증을 거쳐 거래소 주문으로 연결하는 브릿지 서버입니다.</p>

        <div style="background: rgba(59, 130, 246, 0.1); border: 1px solid rgba(59, 130, 246, 0.3); padding: 0.8rem; border-radius: 8px; margin-bottom: 1.2rem; font-size: 0.86rem; color: var(--primary);">
            <strong>[거래소 화이트리스트용] 브릿지 서버 IP:</strong><br>
            <span style="font-size: 1.1rem; font-weight: bold; user-select: all; cursor: pointer;" onclick="navigator.clipboard.writeText(this.innerText); alert('IP가 복사되었습니다!');"><?php echo htmlspecialchars($serverIp, ENT_QUOTES, 'UTF-8'); ?></span>
            <div style="font-size: 0.75rem; margin-top: 0.35rem; color: var(--text-secondary);">* 클릭하여 복사 후 업비트 API 허용 IP에 등록하세요.</div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-error"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <?php if ($generatedBridgePublicKey): ?>
            <div style="background: rgba(16, 185, 129, 0.12); border: 1px solid rgba(16, 185, 129, 0.4); padding: 1rem; border-radius: 8px; margin-bottom: 1.2rem;">
                <strong style="color: #34d399; font-size: 0.85rem;">Bridge Public Key (ECDH 계산용 - 클릭하여 복사 후 아이봇에 입력):</strong>
                <div class="copy-box" onclick="navigator.clipboard.writeText(this.innerText); alert('Bridge Public Key가 복사되었습니다!');"><?php echo htmlspecialchars($generatedBridgePublicKey, ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
        <?php endif; ?>

        <?php if ($generatedApiKey): ?>
            <div style="background: rgba(234, 179, 8, 0.1); border: 1px solid rgba(234, 179, 8, 0.35); padding: 1rem; border-radius: 8px; margin-bottom: 1.2rem;">
                <strong style="color: #facc15; font-size: 0.85rem;">Bridge API Key (1회만 표시됨 - 클릭하여 복사):</strong>
                <div class="copy-box" onclick="navigator.clipboard.writeText(this.innerText); alert('Bridge API Key가 복사되었습니다!');"><?php echo htmlspecialchars($generatedApiKey, ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
        <?php endif; ?>

        <?php if ($generatedFeedToken): ?>
            <div style="background: rgba(59, 130, 246, 0.1); border: 1px solid rgba(59, 130, 246, 0.35); padding: 1rem; border-radius: 8px; margin-bottom: 1.2rem;">
                <strong style="color: #60a5fa; font-size: 0.85rem;">계좌 피드 주소 (1회만 표시됨 - 클릭하여 복사):</strong>
                <div class="copy-box" onclick="navigator.clipboard.writeText(this.innerText); alert('피드 주소가 복사되었습니다!');"><?php echo htmlspecialchars($scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $basePath . '/utils/feed.php?token=' . $generatedFeedToken, ENT_QUOTES, 'UTF-8'); ?></div>
                <div style="font-size: 0.75rem; margin-top: 0.4rem; color: var(--text-secondary);">이 주소는 잔고를 보여 주므로 남에게 알려 주지 마세요. 나중에 <code>data/auto_secret.php</code> 의 <code>token</code> 을 바꾸면 주소도 함께 바뀝니다.</div>
            </div>
        <?php endif; ?>

        <?php if ($isInstalled): ?>
            <div style="background: rgba(16, 185, 129, 0.1); border: 1px solid rgba(16, 185, 129, 0.3); padding: 1.25rem; border-radius: 8px; text-align: center; margin-bottom: 1.25rem;">
                <h3 style="margin: 0 0 0.5rem 0; color: var(--success);">설정이 완료되어 잠금 처리되었습니다</h3>
                <p style="margin: 0; color: var(--text-secondary); font-size: 0.82rem;">
                    설정을 변경하려면 서버에서 <code>ipick_bridge/data/config.php</code> 파일을 삭제하세요.
                </p>
            </div>
            <div style="font-size: 0.82rem; color: var(--text-secondary); border-top: 1px solid var(--border); padding-top: 1rem;">
                <strong>API Endpoint (POST):</strong>
                <div class="copy-box" onclick="navigator.clipboard.writeText(this.innerText); alert('Endpoint URL이 복사되었습니다!');"><?php echo htmlspecialchars($endpointUrl, ENT_QUOTES, 'UTF-8'); ?></div>
                <div style="margin-top: 0.9rem;">
                    <a href="dashboard.php" style="display:block; text-align:center; padding:0.7rem; border-radius:8px; background:var(--primary); color:#fff; font-weight:700; text-decoration:none;">
                        매매일지 &amp; 시세 대시보드 열기 (dashboard.php)
                    </a>
                </div>
            </div>
        <?php else: ?>
            <form method="POST">
                <div class="form-group">
                    <label>텔레그램 ID</label>
                    <input type="text" name="telegramId" placeholder="예: 12345678" required>
                </div>
                <div class="form-group">
                    <label>복호화 암호 (Passphrase)</label>
                    <input type="password" name="passphrase" placeholder="키 암호화에 사용할 비밀번호" required>
                </div>
                <div class="form-group">
                    <label>Upbit Access Key</label>
                    <input type="text" name="upbitKey" required>
                </div>
                <div class="form-group">
                    <label>Upbit Secret Key</label>
                    <input type="password" name="upbitSecret" required>
                </div>
                <div class="form-group">
                    <label>아이봇 연결 공개키 (권장 - 아이봇 설정에서 발급한 IPK1:...)</label>
                    <input type="text" name="serverPairingKey" placeholder="IPK1:... (입력 시 서로 다른 키쌍으로 암호화 파생)">
                </div>
                <div class="form-group">
                    <label>수동 Bridge API Key (연결 공개키 미사용 시에만, 비워두면 자동 생성)</label>
                    <input type="text" name="bridgeApiKey" placeholder="연결 공개키 입력 시 비워두세요">
                </div>
                <div class="form-group">
                    <label>허용할 메인 서버 IP (선택, 쉼표로 구분)</label>
                    <input type="text" name="allowedIps" placeholder="예: 1.2.3.4, 5.6.7.8 (비워두면 모든 IP 허용)">
                </div>
                <div class="form-group" style="border-top: 1px solid var(--border); padding-top: 0.8rem; margin-top: 0.8rem;">
                    <label>매매일지 DB 설정 (선택 - 비워두면 파일 자동 저장)</label>
                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 0.5rem;">
                        <input type="text" name="dbHost" placeholder="DB 호스트 (예: localhost)">
                        <input type="text" name="dbName" placeholder="DB명 (예: sailormk)">
                        <input type="text" name="dbUser" placeholder="DB 아이디">
                        <input type="password" name="dbPass" placeholder="DB 비밀번호">
                    </div>
                </div>
                <div class="form-group" style="border-top: 1px solid var(--border); padding-top: 0.8rem; margin-top: 0.8rem;">
                    <label>대시보드(매매일지 홈페이지) 관리자 로그인 계정</label>
                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 0.5rem;">
                        <input type="text" name="dashboardUser" placeholder="관리 아이디 (예: admin)" required>
                        <input type="password" name="dashboardPass" placeholder="관리 비밀번호" required>
                    </div>
                </div>
                <div class="form-group" style="display:flex; align-items:center; gap:0.5rem;">
                    <input type="checkbox" id="dashboardPrivate" name="dashboardPrivate" value="1" style="width:auto;">
                    <label for="dashboardPrivate" style="margin:0; cursor:pointer;">매매일지 대시보드를 Passphrase로 잠금 (비공개)</label>
                </div>
                <button type="submit" name="setup">설치 완료하기</button>
            </form>
        <?php endif; ?>
    </div>
</body>
</html>
