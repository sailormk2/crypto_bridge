<?php
/**
 * iPick Bridge - 읽기 전용 피드 1회 설정 페이지
 *
 * 이미 설치된 서버는 index.php 를 다시 돌릴 수 없어 data/auto_secret.php 가 자동 생성되지 않는다.
 * 이 페이지는 복호화 암호를 한 번 확인한 뒤 그 파일을 만들고, 피드 주소를 한 번만 보여 준다.
 *
 * 안전 원칙
 *   - HTTPS 에서만 동작한다.
 *   - 복호화 암호는 config.php 의 거래소 키를 실제로 풀어 볼 때만 쓰고 어디에도 저장·기록하지 않는다.
 *   - 이미 data/auto_secret.php 가 있으면 덮어쓰지 않는다.
 *   - 성공하면 이 파일은 스스로 지운다.
 */

if (!defined('IPICK_BRIDGE')) {
    define('IPICK_BRIDGE', true);
}

require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/upbit.php';
require_once __DIR__ . '/bridge_core.php';

if (!bridge_request_is_https()) {
    http_response_code(403);
    exit('HTTPS required');
}
header('Strict-Transport-Security: max-age=31536000');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

$root = dirname(__DIR__);
$secretEnv = getenv('IPICK_AUTO_SECRET');
$secretPath = (is_string($secretEnv) && $secretEnv !== '' && is_file($secretEnv))
    ? $secretEnv
    : $root . '/data/auto_secret.php';

$feedUrl = null;
$error = null;
$done = false;
$selfRemoved = false;
$kept = false;

// 이미 파일이 있으면 만들지 않고, 지금 쓰이는 피드 주소만 보여 준다.
if (is_file($secretPath)) {
    $existing = include $secretPath;
    $token = is_array($existing) ? trim((string) ($existing['token'] ?? '')) : '';
    if ($token !== '') {
        $done = true;
        $kept = true;
        $base = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
        $feedUrl = 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . $base . '/utils/feed.php?token=' . $token;
    } else {
        $error = 'data/auto_secret.php 는 있지만 token 값이 비어 있습니다. 파일을 지우고 이 페이지를 다시 열어 주세요.';
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $passphrase = trim((string) ($_POST['passphrase'] ?? ''));
    $config = bridge_load_config($root);
    if (!is_array($config)) {
        $error = 'data/config.php 를 읽을 수 없습니다. 브릿지 설치 상태를 확인해 주세요.';
    } elseif ($passphrase === '') {
        $error = '복호화 암호를 입력해 주세요.';
    } else {
        // 암호가 맞는지 실제로 키를 풀어 확인한다(값은 어디에도 남기지 않는다).
        $made = bridge_make_upbit($config, $passphrase);
        if (!is_array($made) || empty($made['client'])) {
            $error = '복호화 암호가 설치할 때 지정한 값과 다릅니다.';
        } else {
            $token = bin2hex(random_bytes(32));
            $export = "<?php\nif (!defined('IPICK_BRIDGE')) { http_response_code(403); exit('Forbidden'); }\nreturn " . var_export([
                'token' => $token,
                'passphrase' => $passphrase,
                'min_interval' => 20,
                'max_orders_per_run' => 8,
                'max_cancels_per_run' => 10,
            ], true) . ";\n";
            $dir = dirname($secretPath);
            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            // 이미 있는 파일은 절대 덮어쓰지 않는다.
            if (is_file($secretPath)) {
                $error = 'data/auto_secret.php 가 방금 생겼습니다. 이 페이지를 새로고침해 주세요.';
            } elseif (@file_put_contents($secretPath, $export, LOCK_EX) === false) {
                $error = 'data/auto_secret.php 저장에 실패했습니다. data 폴더 권한(755/750)을 확인해 주세요.';
            } else {
                @chmod($secretPath, 0600);
                $base = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
                $feedUrl = 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . $base . '/utils/feed.php?token=' . $token;
                $done = true;
                // 한 번 쓰고 나면 이 페이지는 필요 없다. 지울 수 있으면 지운다.
                $selfRemoved = @unlink(__FILE__);
            }
        }
    }
}
?><!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>읽기 전용 피드 설정 · iPick Bridge</title>
<style>
    :root { color-scheme: light dark; }
    body { margin:0; padding:2rem 1.25rem; font-family:'Pretendard',-apple-system,BlinkMacSystemFont,'Malgun Gothic',sans-serif; line-height:1.6; background:#0f1115; color:#e8eaed; }
    main { max-width:34rem; margin:0 auto; }
    h1 { font-size:1.25rem; margin:0 0 .5rem; }
    p { margin:.5rem 0; color:#b7bcc4; font-size:.95rem; }
    .card { background:#181b21; border:1px solid #2a2f38; border-radius:12px; padding:1.25rem; margin-top:1rem; }
    label { display:block; font-size:.9rem; margin-bottom:.4rem; color:#dfe3e8; }
    input[type=password] { width:100%; box-sizing:border-box; padding:.7rem .8rem; border-radius:8px; border:1px solid #333a44; background:#101318; color:#e8eaed; font-size:1rem; }
    button { margin-top:.9rem; width:100%; padding:.8rem; border:0; border-radius:8px; background:#e0533d; color:#fff; font-size:1rem; font-weight:600; cursor:pointer; }
    .url { display:block; word-break:break-all; font-family:'JetBrains Mono',monospace; font-size:.85rem; background:#101318; border:1px solid #333a44; border-radius:8px; padding:.75rem; margin:.6rem 0; color:#8fd3a8; }
    .err { color:#ff9b8a; }
    .ok { color:#8fd3a8; }
    .warn { font-size:.85rem; color:#e0b060; }
</style>
</head>
<body>
<main>
    <h1>읽기 전용 계좌 피드 설정</h1>
    <p>복호화 암호를 한 번 확인하고 data/auto_secret.php 를 만듭니다. 이 페이지는 성공 후 스스로 삭제됩니다.</p>

    <?php if ($error !== null): ?>
        <div class="card"><p class="err"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p></div>
    <?php endif; ?>

    <?php if ($done): ?>
        <div class="card">
            <p class="ok"><?php echo $kept ? 'data/auto_secret.php 가 이미 있어 그대로 두었습니다. 지금 쓰이는 피드 주소입니다.' : '설정이 끝났습니다. 아래 주소가 이 계좌의 읽기 전용 피드입니다.'; ?></p>
            <span class="url" id="feed-url"><?php echo htmlspecialchars((string) $feedUrl, ENT_QUOTES, 'UTF-8'); ?></span>
            <button type="button" onclick="navigator.clipboard && navigator.clipboard.writeText(document.getElementById('feed-url').textContent)">주소 복사</button>
            <p class="warn">이 주소를 아는 사람은 잔고를 볼 수 있습니다. 남에게 보내지 마세요.</p>
            <?php if (!$kept): ?>
                <p><?php echo $selfRemoved ? '이 설정 페이지는 방금 삭제되었습니다.' : '이 파일(utils/feed_setup.php)은 직접 삭제해 주세요.'; ?></p>
            <?php endif; ?>
        </div>
    <?php elseif (!$done): ?>
        <div class="card">
            <form method="post" autocomplete="off">
                <label for="passphrase">복호화 암호</label>
                <input id="passphrase" name="passphrase" type="password" autocomplete="new-password" required placeholder="설치할 때 지정한 복호화 암호">
                <button type="submit">피드 만들기</button>
            </form>
            <p class="warn">이 값은 파일에 저장될 뿐 서버 로그나 화면에 남지 않습니다.</p>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
