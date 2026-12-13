# 자동 실행 스크립트 운영 안내 (`utils/auto_tick.php`)

이 스크립트는 **피클(아이봇) 토큰을 쓰지 않고** 서버에서 5분마다 한 번씩 돌면서 다음 세 가지를 처리합니다.

1. **유효시간 만료 취소** — `data/reserved.json`(예약 대장)의 `cancel_at`이 지난 미체결 주문을 취소합니다.
2. **조건 주문** — `condition`(지지선·목표가)이 충족되면 주문을 냅니다.
3. **자동 매도(익절/손절)** — `data/auto_rules.json`에 사용자가 적어 둔 규칙이 있을 때만 동작합니다. 파일이 없거나 비어 있으면 아무것도 하지 않습니다.

한 번 실행되고 끝나는 `run_once` 형태라서 크론이든 외부 스케줄러든 붙이기만 하면 됩니다.

> ⚠️ 이 스크립트는 **실제 주문을 냅니다.** 처음에는 아래 `--dry-run`(CLI) 또는 `dry_run`(규칙 파일)으로 동작만 확인한 뒤 실거래로 바꾸세요.

---

## 1. 준비: 비밀값 파일 `data/auto_secret.php`

브릿지의 거래소 키는 설치할 때 입력한 **복호화 암호(패스프레이즈)** 로 암호화되어 `data/config.php`에 들어 있습니다. 스크립트는 실행될 때 이 암호로 키를 풀어 쓰므로, 암호와 호출용 토큰을 `data/auto_secret.php`에 한 번만 넣어 두면 됩니다.

- 이 파일은 `.htaccess`로 막힌 `data/` 안에 있고, PHP 실행 가드(`defined('IPICK_BRIDGE')`)가 있어 브라우저로 열어도 내용이 보이지 않습니다.
- 호스팅에서 웹루트 바깥 경로를 쓸 수 있으면 그쪽에 두는 편이 더 안전합니다. 그때는 크론/스케줄러 환경변수에 `IPICK_AUTO_SECRET=/홈/경로/auto_secret.php` 를 지정하면 스크립트가 그 파일을 읽습니다.
- 저장소에는 올라가지 않습니다(`.gitignore`).
- 권한은 `600`(소유자만 읽기/쓰기)으로 두세요.

### 방법 A — 서버에서 명령을 실행할 수 있을 때 (권장)

```bash
cd ~/public_html/ipick_bridge          # 설치 경로
php utils/auto_tick.php --init-secret  # 패스프레이즈를 물으면 입력
```

- 64자리 토큰이 무작위로 만들어지고, 화면에 **한 번만** 출력됩니다. 그 값을 스케줄러에 넣으세요.
- 패스프레이즈를 묻는 프롬프트가 안 뜨는 환경이면 `IPICK_AUTO_PASSPHRASE='...' php utils/auto_tick.php --init-secret` 처럼 환경변수로 넘깁니다.
- 이미 파일이 있으면 덮어쓰지 않습니다. 토큰을 바꾸려면 파일을 지우고 다시 실행하세요.

### 방법 B — 파일 관리자/FTP만 있을 때

`ipick_bridge/data/` 안에 `auto_secret.php` 파일을 만들고 아래 내용을 넣습니다.

```php
<?php
if (!defined('IPICK_BRIDGE')) { http_response_code(403); exit('Forbidden'); }
return array(
    'token'      => '여기에_64자리_무작위_토큰',
    'passphrase' => '브릿지 설치 때 입력한 복호화 암호',
    'min_interval' => 20,          // 초. 같은 실행이 연달아 들어와도 이 간격 안에는 건너뜀
    'max_orders_per_run' => 8,     // 한 번 실행에서 낼 수 있는 최대 주문 수
    'max_cancels_per_run' => 10,   // 한 번 실행에서 시도할 최대 취소 수
);
```

토큰은 비밀번호 관리자로 64자리 무작위 문자열을 만들어 쓰면 충분합니다. 파일 저장 후 권한을 `600`으로 바꾸세요.

### 준비 확인

```bash
php utils/auto_tick.php --status
# 또는
https://sailormk.dothome.co.kr/ipick_bridge/utils/auto_tick.php?action=status&token=토큰
```

`{"success":true,"state":...}` 가 나오면 준비 완료입니다. `503`이면 `data/auto_secret.php`가 없거나 `data/config.php`가 없는 경우, `401`이면 패스프레이즈가 틀린 경우입니다.

---

## 2. 5분마다 실행시키기

### 2-A. 호스팅에 크론(cron) 기능이 있을 때

크론 명령 한 줄을 등록합니다. **절대 경로**를 쓰세요.

```
*/5 * * * * /usr/bin/php /home/계정/public_html/ipick_bridge/utils/auto_tick.php >> /home/계정/public_html/ipick_bridge/data/auto_cron.log 2>&1
```

- PHP 실행 경로(`/usr/bin/php`)는 호스팅마다 다릅니다. 닷홈이면 관리자 화면의 크론/PHP 정보에서 확인하거나, 크론에 `which php` 결과를 넣어 확인하세요.
- 크론이 `php` 명령을 못 찾으면 `php8.1`, `php8.2` 같은 이름이나 `/usr/local/bin/php`를 시도합니다.
- `>> ...log 2>&1` 을 붙이면 크론 오류가 파일에 남습니다.
- 크론이 지원하는 최소 간격이 5분보다 길면(예: 10분) 그 간격대로 동작합니다. 만료 취소도 그만큼 늦어집니다.

### 2-B. 크론이 없을 때 — 외부 무료 스케줄러

cron-job.org, UptimeRobot(모니터링 겸용), EasyCron 같은 서비스에 아래 URL을 **5분 간격 GET**으로 등록합니다.

```
https://sailormk.dothome.co.kr/ipick_bridge/utils/auto_tick.php?token=발급받은토큰
```

- 응답이 `{"success":true,...}` 이고 `ok`가 `true`인지 확인하세요.
- 서비스가 `X-Auto-Token` 헤더를 보낼 수 있으면 `?token=` 대신 헤더를 쓰는 편이 안전합니다(URL이 서비스 로그·브라우저 기록에 남는 것을 줄임).
- `skipped:"too_soon"` 은 정상입니다(직전 실행 후 20초 이내).
- 서비스가 실패 알림(메일)을 보내도록 설정해 두면 서버가 멈춘 것을 빨리 알 수 있습니다.
- HTTPS만 허용됩니다. `http://`로 부르면 `403 HTTPS required` 입니다.

---

## 3. 예약·조건 주문 넣기 (`data/reserved.json`)

### 3-1. 대장에 추가

가장 쉬운 방법은 `action=add_reserved` 로 JSON을 보내는 것입니다.

```bash
curl -X POST "https://sailormk.dothome.co.kr/ipick_bridge/utils/auto_tick.php?action=add_reserved&token=토큰" \
  -H "Content-Type: application/json" \
  -d '{
        "market": "KRW-XRP",
        "side": "buy",
        "type": "limit",
        "price": 2500,
        "volume": 20,
        "condition": "price_at_or_below",
        "condition_price": 2500,
        "cancel_at": "2026-12-14T09:00:00+09:00",
        "label": "지지선 2500 매수"
      }'
```

CLI 라면:

```bash
php utils/auto_tick.php --add-reserved='{"market":"KRW-XRP","side":"buy","type":"limit","price":2500,"volume":20,"cancel_at":"2026-12-14T09:00:00+09:00"}'
```

현재 대장 보기:

```bash
php utils/auto_tick.php --list-reserved
# 또는 ?action=list_reserved&token=토큰
```

### 3-2. 항목이 뜻하는 것

| 필드 | 뜻 |
| --- | --- |
| `market` | `KRW-XRP` 형식 |
| `side` | `buy` / `sell` |
| `type` | `limit`(지정가) / `market`(시장가) |
| `price` | 지정가 주문 가격. **시장가 매수**에서는 원화 금액(`amount`를 쓰는 것이 더 분명함) |
| `amount` | 시장가 매수의 원화 금액 |
| `volume` | **코인 수량**. 지정가 매수·매도, 시장가 매도에 필수 |
| `condition` | `price_at_or_below`(현재가가 기준가 이하일 때) / `price_at_or_above`(이상일 때) / 비우면 조건 없이 바로 주문 |
| `condition_price` | 조건 기준가. 지정가 매수에서 비우면 `price`를 기준가로 씀 |
| `cancel_at` | 이 시각이 지나면 미체결 주문을 취소. `2026-12-14T09:00:00+09:00` 처럼 시간대를 붙임 |
| `label` | 화면·로그용 이름(60자) |

**시장가 매도는 반드시 코인 수량(`volume`) 기준입니다.** 원화 금액만 적어 수량을 추측하는 동작은 없습니다.

### 3-3. 상태값

| 상태 | 뜻 |
| --- | --- |
| `pending` | 아직 주문 전(조건 대기 포함) |
| `placed` | 거래소에 미체결 주문이 살아 있음 |
| `unknown` | 주문 접수 결과가 불명확. **재전송하지 않고** 주문 상태를 조회 중 |
| `filled` | 체결 완료 |
| `expired` | 유효시간이 지나 취소됨 |
| `cancelled` | 취소됨(거래소에서 이미 취소된 경우 포함) |
| `error` | 실패 또는 확인 불가. `needs_attention: true` 면 사람이 볼 것 |

`unknown`은 3회 조회해도 찾지 못하면 `error`로 멈춥니다. 거래소에서 직접 확인한 뒤 대장의 상태를 고치면 됩니다. **같은 주문을 두 번 내지 않도록** 주문마다 `identifier`(= `auto-대장uuid`)를 붙여 보내고, 불명확할 때는 이 값으로 먼저 조회합니다.

---

## 4. 자동 매도 규칙 (`data/auto_rules.json`)

이 파일이 **없으면 자동 매도는 전혀 동작하지 않습니다.** 종목·익절·손절 %가 정해지면 아래처럼 만드세요.

```bash
cp utils/auto_rules.sample.json data/auto_rules.json
```

```json
{
  "version": 1,
  "dry_run": true,
  "rules": [
    {
      "id": "xrp-tp-sl",
      "market": "KRW-XRP",
      "enabled": false,
      "take_profit_percent": 10,
      "stop_loss_percent": 5,
      "volume": null,
      "max_order_krw": 300000,
      "cooldown_seconds": 3600
    }
  ]
}
```

| 필드 | 뜻 |
| --- | --- |
| `dry_run` | `true`면 매도하지 않고 로그·상태에 "예정"만 남김 |
| `enabled` | 규칙별 스위치. `true`여야 동작 |
| `take_profit_percent` | 평단 대비 이 % 이상이면 시장가 매도 |
| `stop_loss_percent` | 평단 대비 이 % 이하(손실)면 시장가 매도 |
| `volume` | 매도할 코인 수량. `null`이면 보유 중 미잠금 수량 전부 |
| `max_order_krw` | 1회 매도 금액 상한(원). 넘으면 실행하지 않고 상태에 오류로 남김 |
| `cooldown_seconds` | 한 번 매도한 뒤 이 시간 동안 다시 매도하지 않음 |

동작 조건: 잔고의 `avg_buy_price`(평단)와 현재가를 비교합니다. 계산은 `(현재가 / 평단 - 1) × 100` 입니다. 보유 수량이 0이거나 주문에 잠겨 있으면 건너뜁니다. 최소 주문 금액(5,000원)보다 작으면 건너뜁니다.

> 실제로 켜기 전에 `dry_run: true`로 두고 며칠 로그를 확인한 뒤 `false`로 바꾸는 것을 권합니다.

---

## 5. 로그·상태 보기

| 파일 | 내용 |
| --- | --- |
| `data/auto_state.json` | 마지막 실행 시각, 처리 건수, 오류, 대장 상태별 개수, 최근 30회 이력, 규칙별 마지막 매도 |
| `data/auto_tick.log` | 한 줄씩 실행 요약. 512KB를 넘으면 `auto_tick.log.1`로 넘김 |
| `data/auto_cron.log` | 크론을 2-A처럼 등록했을 때의 표준출력·오류 |

```bash
php utils/auto_tick.php --status
tail -n 20 data/auto_tick.log
```

토큰·패스프레이즈·복호화된 키는 상태 파일과 로그에 기록되지 않습니다.

---

## 6. 알아 둘 것

- **만료는 최대 5분 늦습니다.** 5분 주기이므로 `cancel_at`을 넘긴 주문이 최대 5분 뒤에 취소됩니다. 초 단위 정확도가 필요하면 주기를 줄이세요(단, 거래소 호출 제한을 고려).
- **한 번에 처리하는 양은 제한**되어 있습니다(주문 8건, 취소 10건, 거래소 호출 60회). 남은 항목은 다음 실행에서 처리됩니다. 웹 호출은 20초, CLI는 120초 예산을 넘기면 거기서 멈춥니다.
- **동시 실행 금지**: `data/auto_tick.lock`으로 한 번에 하나만 돕니다. 중복 호출은 `skipped:"already_running"` 응답으로 끝납니다.
- **주문 결과가 불명확하면 재전송하지 않습니다.** 타임아웃·5xx·해석 불가 응답이면 `unknown`으로 두고 `identifier`로 조회합니다.
- **재시도는 새 `identifier`로 보냅니다.** 업비트는 주문이 성공했든 실패했든 같은 `identifier`의 재사용을 거부합니다. 그래서 확정 실패(잔고 부족·호가 단위 오류 등)는 재시도하지 않고 `error`로 남기며, 일시 오류(429 등)만 새 `identifier`로 다시 시도합니다.
- **미체결 목록은 최대 100건**입니다. 자동 판단은 주문 UUID 단건 조회(`get_order`)를 우선하고, 목록 조회 오류를 "주문 없음"으로 해석하지 않습니다.
- **미니앱 표시와 별개**: 미니앱 `refresh.py`는 실행 위치의 `reserved.json`(주문 UUID → 표시용)을 읽습니다. 서버 대장은 `{version, updated_at, items:[...]}` 형태이므로, 표시용 사본이 필요하면 `?action=list_reserved` 결과에서 필요한 값을 골라 쓰세요.
- **토큰이 새면**: `data/auto_secret.php`를 지우고 `--init-secret`으로 새로 만든 뒤 스케줄러 URL을 바꾸세요.
- **자동 업데이트**: `utils/updater.php`의 관리 파일에 `utils/auto_tick.php`, `utils/bridge_core.php`가 포함되어 있어, 브릿지를 업데이트하면 이 스크립트도 함께 갱신됩니다. `data/` 안의 비밀값·대장·규칙 파일은 업데이트가 건드리지 않습니다.
