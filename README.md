# Crypto Bridge (iPick Bridge v2.0)

외부 PHP 웹 호스팅에서 Upbit API를 안전하게 중계하기 위한 경량 브릿지 모듈입니다.  
Node.js가 없는 일반 PHP 서버에서도 동작하며, HMAC-SHA256 상호 인증과 429/418 재시도 백오프를 지원합니다.

## 주요 보안 및 안정성 기능
- **이중 인증 + HMAC-SHA256 서명**: `Bridge API Key` 기반 `X-Bridge-Key-Id`, `X-Bridge-Timestamp`(±60초), `X-Bridge-Nonce`(120초 중복 차단), `X-Bridge-Signature` 검증
- **AES-256-GCM 키 암호화**: 새로 저장하는 Upbit API 키는 PBKDF2와 AES-GCM으로 암호화되어 `data/config.php`에 저장 (이전 CBC 형식은 읽기 호환)
- **무차별 대입 차단 & IP 화이트리스트**: 인증 실패 누적 시 IP 임시 차단(`rate_limit.json`) 및 허용 IP 제한 지원
- **429 / 418 / 5xx 대응**: `Remaining-Req` 파싱, 멱등 조회/취소 자동 백오프 재시도, `wait`+`watch` 예약주문 동시 조회

## 조건 주문 관리

크립토아이봇 관리 주문 API는 지정가 주문의 유효시간을 지원합니다. 브릿지는 인증된 요청과 취소를 중계하고 만료 감시는 크립토아이봇이 수행합니다. 서버와 브릿지에 해당 기능이 배포되어 있어야 하며 실제 운영 연동은 확인되지 않았습니다. 기존 `utils/auto_tick.php`의 직접 실행은 중단되며 기존 예약·규칙 파일은 보존되지만 자동 처리되지 않습니다.

수동 보유자산 감시는 크립토아이봇 서버가 최대 24시간 가격을 감시하고, 조건 도달 시 수동 보유 잔고를 시장가 매도하는 기능입니다. `utils/managed.php`가 인증된 요청을 크립토아이봇으로 중계해 감시 등록·조회·취소를 제공합니다. 감시 등록은 자동 주문을 활성화하므로 종목, 익절·손절률, 매도 원화 금액을 확인한 뒤 사용해야 합니다. 전략 또는 자동스캘핑 관리 근거가 확인되면 주문을 차단합니다.

## 빠른 설치
1. 이 리포지토리를 웹 서버의 공개 경로(예: `/var/www/html/ipick_bridge`)에 배치합니다.
2. HTTPS를 구성하고 웹 서버에서 `data/` 전체의 외부 접근을 차단합니다. Apache에서는 제공된 `.htaccess`를 활성화하고, Nginx에서는 `location ^~ /ipick_bridge/data/ { deny all; }`를 실제 경로에 맞춰 설정합니다. 신뢰할 수 있는 리버스 프록시가 HTTPS를 종료하는 경우에만 `IPICK_TRUST_PROXY_HTTPS=1`을 설정하고 프록시에서 `X-Forwarded-Proto`를 덮어써야 합니다.
3. `data/` 폴더에 PHP 쓰기 권한이 있는지 확인합니다 (`chmod 750 data`).
4. 브라우저로 `https://your-domain.com/ipick_bridge/index.php`에 접속해 설정을 완료합니다.
5. 완료 화면에 표시되는 **Endpoint URL**, **64자리 Bridge API Key**, **브릿지 서버 IP(업비트 허용 IP 등록)**를 아이봇 설정에 입력합니다.

> AI 에이전트를 통한 자동 설치는 [AGENT_INSTALL.md](./AGENT_INSTALL.md)를 참고하세요.

## 지원 액션 (`POST /api.php`)
- `health`: 브릿지 상태 및 HMAC 활성화 여부 확인
- `verify`: 키 검증 및 KRW/USDT 잔고 확인
- `get_balance`: 전체 계좌(`ALL`) 또는 특정 코인(`targetCoin`) 조회
- `get_orders`: 미체결 주문 조회 (`wait` + `watch`)
- `get_order`: 단건 주문 조회 (미지정 시 미체결 전체)
- `get_closed_orders`: 체결 완료 주문 조회 (`state=done`)
- `get_ticker`: 현재가 조회
- `get_candles`: 크립토아이봇 Redis에 있는 업비트 원화마켓 캔들 조회. `symbol`은 `KRW-BTC` 형식, `timeframe`은 분 단위 문자열(`1`, `3`, `5`, `10`, `15`, `30`, `60`, `240`, `1440`), `limit`은 1~500이다. 기본값은 15분 200개이며, Redis에 없으면 빈 배열을 반환한다.
- `order`: 매수/매도 주문 실행 (시장가/지정가, `identifier` 지원)
- `cancel_order`: 단건 주문 취소 (이미 취소된 주문 멱등 처리)
- `cancel_all`: 특정 종목 미체결 일괄 취소
- `cancel_and_new`: 취소 후 재주문 (`/orders/cancel_and_new`)

기존 CBC 암호문을 새 형식으로 바꾸려면 대시보드에서 거래소 API 키를 다시 저장하세요. `bridgeApiKey`가 없는 구형 설정은 재설정이 필요합니다. 자동 업데이트는 GitHub 공개 main의 고정 커밋과 Git blob 해시를 사용하며 서명 검증은 제공하지 않습니다.

`get_candles`도 기존 액션처럼 POST 본문에 `action`, `telegramId`, `passphrase`를 넣고 브릿지 API 키로 HMAC 서명해야 합니다. 브릿지 설정의 IP 허용 목록도 적용됩니다. 서명 키와 암호는 홈페이지 서버에서 보관하고 브라우저 코드에 넣지 마세요. 응답은 `source: redis`, `count`, `candles`를 포함합니다. 브릿지는 HTTP 200 안의 `httpStatus`로 오류 상태를 전달하므로 `success`와 `httpStatus`를 함께 확인하세요. 크립토아이봇 서버에 해당 전용 API가 배포되어 있어야 사용할 수 있습니다.

여러 시간대는 `timeframes: ["15m", "1h", "4h", "1d"]`로 최대 4개까지 한 번에 조회한다. 결과는 `series`의 `15`, `60`, `240`, `1440` 키에 담기며, 각 항목에 `count`와 `candles`가 있다. 4시간·1일봉은 Redis 1시간봉을 UTC 기준으로 묶은 결과로 `aggregatedFrom: "60"`이 표시된다. 기초 1시간봉이 부족하거나 아직 진행 중인 구간에는 `partial: true`가 표시되며, 보유한 1시간봉 범위를 넘는 과거 데이터는 반환하지 않는다.

캔들 제공 서버도 연결된 사용자별 브릿지 키로 생성한 요청 서명을 검증한다. 최초 페어링과 연결 테스트가 성공해야 하며, 브릿지는 키 자체를 서버에 전송하지 않는다. 현재 시각이 서버와 크게 다르면 인증이 실패할 수 있다.

대시보드 방문 시 백그라운드에서 새 버전을 확인하고 자동 설치합니다. 정상 확인 후 6시간, 실패 후 1시간 동안 재시도를 제한합니다. 방문자가 없거나 브라우저에서 JavaScript가 꺼져 있으면 실행되지 않습니다. 최초 자동화 버전 설치는 기존 대시보드 업데이트 버튼 또는 수동 파일 교체가 필요합니다. 업데이트 결과는 `data/auto_update_state.json`에서 확인할 수 있습니다. 설치 후 `index.php` 삭제는 선택 사항입니다.

> **GitHub `main`에 푸시한 뒤에는 반드시 브릿지 대시보드(`https://<호스트>/ipick_bridge/`)에 접속해 개인 설정 → 최신 버전으로 자동 업데이트 버튼을 눌러야 실제 닷홈 라이브 서버에 반영됩니다.** 푸시만 하거나 대시보드 자동 확인에 맡기면 반영이 지연되거나 되지 않을 수 있으므로, 푸시 직후 업데이트 버튼을 눌러 반영하세요. **피클(AI 에이전트)이 브릿지 코드를 수정·푸시한 경우에도 스스로 브릿지 대시보드에 접속해 업데이트를 누른 뒤 테스트·사용합니다.** 업데이트 전에는 새 코드가 라이브 서버에 적용된 것으로 보고 테스트하거나 기능을 안내하지 않습니다.

## 읽기 전용 계좌 피드 (`utils/feed.php`)

외부 화면(피클 미니앱 등)이 텔레그램·브릿지 키 서명 없이 잔고·미체결 요약만 읽을 때 쓰는 엔드포인트입니다. `data/auto_secret.php` 의 `token` 값을 `?token=` 또는 `X-Feed-Token` 헤더로 보냅니다. HTTPS 에서만 동작합니다.

- 주소: `https://<도메인>/<설치경로>/utils/feed.php?token=<64자리 토큰>`
- **설치할 때 자동 생성**: 설치 페이지(`index.php`)에서 설정을 저장하면 `data/auto_secret.php`(token·passphrase·자동 실행 기본값, chmod 0600)를 **없을 때만** 만들어 주고, 완료 화면에 토큰이 든 피드 주소를 한 번만 보여 줍니다. 이미 파일이 있으면 덮어쓰지 않습니다.
- 기존 설치본처럼 이미 `data/config.php` 가 있어 설치 페이지를 다시 돌릴 수 없는 경우에는 `data/auto_secret.php` 를 직접 만들어 `token`(64자리 16진수)과 `passphrase`(거래소 키 복호화 암호)를 넣으면 됩니다.
- 응답: `success`, `sent_at`(KST), `krw`(주문가능 원화), `coins`(`balance`·`locked`·`avg_buy_price`), `orders`(미체결 최대 50건). 조회 오류는 `success:false` 와 `error` 로 알리며 0건처럼 보이지 않습니다.
- **읽기 전용**입니다. 주문 생성·취소 호출은 없습니다. 토큰·패스프레이즈·거래소 키는 응답에 담지 않습니다.
- 결과는 `data/feed_cache.json` 에 15초 캐시되어 잦은 요청에도 거래소 호출 한도를 아낍니다.
- 토큰 교체: `data/auto_secret.php` 의 `token` 을 새 64자리 16진수로 바꾸고, 이 주소를 쓰는 쪽(미니앱 백엔드의 `FEED_URL`)의 토큰도 함께 바꿉니다. 파일이 없거나 토큰이 비면 피드는 `503` 과 안내 JSON 을 돌려줍니다.
- 피드 주소를 아는 사람은 잔고를 볼 수 있으므로 링크를 공개하지 말고, 필요하면 토큰을 교체하세요.

## 미체결 주문 취소 (`utils/order.php`)

피클 미니앱이 크레딧을 거치지 않고 미체결 주문을 바로 취소할 때 쓰는 엔드포인트입니다(단건 취소·전부 취소). 피드와 **같은 토큰**(`data/auto_secret.php` 의 `token`)을 `?token=` 또는 `X-Feed-Token` 헤더로 보내고, HTTPS 에서만 동작합니다.

- 주소: `https://<도메인>/<설치경로>/utils/order.php?token=<64자리 토큰>`
- 요청: `POST`, JSON `{"uuid":"..."}` 또는 `{"identifier":"..."}` (form 본문도 같음). 둘 다 보내면 둘 다 맞아야 합니다. `action` 이 없으면 예전처럼 단건 취소입니다.
- 취소할 수 있는 주문은 **지금 미체결 목록에 있는 주문뿐**입니다. 서버가 먼저 `getOpenOrders()` 로 확인하고, 없으면 거래소를 건드리지 않고 `404 order_not_open` 으로 거절합니다(임의 uuid 차단).
- 응답: `{"success":true,"canceled":{uuid, market, side, price, volume, identifier}, "canceled_at":"..."}`. 실패는 `success:false` 와 `error`(`invalid_request`·`order_not_open`·`already_canceled`·`too_many_requests`·`cancel_failed`·`orders_query_failed` 등)이며 거래소 오류는 상태 코드와 오류 이름만 `detail` 에 담습니다. 이 저장소의 다른 API 처럼 거절도 **HTTP 200 본문**으로 오고 상태는 `httpStatus`(400·401·404·405·409·429·503)에 담깁니다(공유 호스팅이 4xx 본문을 HTML 로 바꾸는 것을 피함). HTTPS 가 아니면 `403` 평문입니다.
- **취소만** 합니다. 주문 생성·정정은 없습니다. 같은 주문은 `data/order_cancel_log.json` 기록으로 한 번만 취소하고, IP 당 10초에 6건까지만 받습니다(`data/order_rate.json`). 두 파일 모두 `data/` 안에 있고 `.gitignore` 에 들어 있습니다.
- 토큰·패스프레이즈·거래소 키·내부 예외 메시지는 응답과 로그에 남기지 않습니다. 이 주소를 아는 사람은 미체결 주문을 취소할 수 있으므로 링크를 공개하지 말고, 필요하면 피드와 함께 토큰을 교체하세요.

### 미체결 전부 취소 (`{"action":"cancel_all"}`)

미니앱의 '전부 취소'를 피클(에이전트)을 거치지 않고 브릿지에서 바로 처리할 때 씁니다. 같은 주소·같은 토큰·POST·HTTPS 조건이고, 레이트리밋도 같습니다.

- 요청: `POST` JSON `{"action":"cancel_all"}` (form `action=cancel_all` 도 같음).
- 대상은 **서버가 방금 조회한 미체결 목록 전부**입니다. 클라이언트는 취소 대상을 지정할 수 없습니다.
- 일부가 실패해도 나머지는 계속 취소하고 결과를 한 번에 돌려줍니다. 미체결이 0건이면 거절하지 않고 `canceledCount: 0` 인 성공을 돌려줍니다(화면이 "취소할 주문이 없어요"를 띄울 수 있게).
- 응답 예시:

```json
{"success":true,"action":"cancel_all","httpStatus":200,
 "canceled":[{"uuid":"...","market":"KRW-BTC","side":"bid","price":null,"volume":"0.0001","identifier":null,"result":"canceled"}],
 "canceledCount":1,"failed":[],"failedCount":0,"checkedAt":"2026-12-14T09:12:03+09:00"}
```

- 일부 실패하면 `success:false`, `error:"cancel_partial"`, `message` 와 함께 `failed` 배열(`uuid`·`market`·`side`·`identifier`·`result:"failed"`·`error`·`detail`)이 옵니다. 이미 취소된 주문은 `alreadyCanceled:true` 로 성공 처리됩니다. 미체결 목록 조회 자체가 실패하면 아무것도 취소하지 않고 `orders_query_failed` 를 돌려줍니다.
- **주의**: 이 주소를 아는 사람은 미체결 주문을 전부 취소할 수 있습니다. 링크를 공개하지 말고, 토큰을 바꿀 때는 `data/auto_secret.php` 의 `token` 과 미니앱이 들고 있는 상수(피드·취소 엔드포인트 주소)를 **함께** 교체하세요.

## 크립토아이봇 관리 주문 대행 (`utils/managed.php`)

피클 미니앱/에이전트가 크립토아이봇의 관리 주문 API(`https://ai.ibotcrypto.shop/api/pickle-orders`)를 부를 때, 작업 환경 IP 가 크립토아이봇 화이트리스트에 없어 직접 호출이 403 으로 막히면 브릿지 서버가 대신 서명해 보내고 결과만 돌려줍니다. 피드와 **같은 토큰**을 쓰고 HTTPS·POST 에서만 동작합니다.

- 주소: `https://<도메인>/<설치경로>/utils/managed.php?token=<64자리 토큰>`
- 요청: `POST` JSON `{"action":"create"|"status","requestId":"...","order":{...}}`
  - `{"action":"create","requestId":"ord-20261214-1","order":{"symbol":"KRW-BTC","side":"buy","type":"limit","price":100000000,"quantity":0.0001,"validMin":240}}`
  - `{"action":"status","requestId":"ord-20261214-1"}`
  - `requestId`는 1~80자의 영문·숫자·밑줄·하이픈이며 요청마다 고유해야 합니다(같은 요청의 재전송·상태 조회는 같은 ID).
  - 지정가 주문의 `validMin`은 분 단위 정수 1~10080이며, 0 또는 생략 시 유효시간을 설정하지 않습니다. 시장가 주문에는 양수 유효시간을 넣을 수 없습니다.
  - 크립토아이봇이 약 30초마다 만료를 확인하고 미체결 잔량을 취소합니다. 장애나 부하로 지연될 수 있으며 감시 서비스가 중단되면 유효시간 주문 접수를 거절합니다. 브릿지 일반 주문에는 적용되지 않습니다.
- 인증은 두 겹입니다. ① 미니앱→브릿지는 피드 토큰. ② 브릿지→크립토아이봇은 `data/config.php` 의 `bridgeApiKey` 로 `X-Bridge-Key-Id`(sha256 앞 16자)·`X-Bridge-Timestamp`(초)·`X-Bridge-Nonce`(32자 hex)·`X-Bridge-Signature`(HMAC-SHA256, `timestamp.nonce.rawBody`)를 만들어 붙입니다. 키가 `v2:` 로 시작하면 `data/auto_secret.php` 의 `passphrase` 로 AES-GCM 복호화하고, 평문으로 저장된 구형 설정도 그대로 씁니다.
- `telegramId` 는 클라이언트가 보내지 않습니다. 브릿지가 `data/config.php` 의 값을 넣습니다. 본문에 `telegramId`·`passphrase`·`apiKey`(중첩 포함)나 객체 안의 `action` 이 오면 `400 invalid_request` 로 거절합니다.
- 주문 API 주소는 `IPICK_MANAGED_ORDER_URL` → `data/config.php`의 `managedOrderUrl` → 기본 `/api/pickle-orders` 순입니다. 감시 API는 별도로 `IPICK_MANUAL_EXIT_URL` → `data/config.php`의 `managedMonitorUrl` → 기본 `/api/manual-asset-exit-bridge`를 사용합니다. HTTPS가 아니면 보내지 않고, 리디렉션을 따라가지 않으며, 연결 5초·전체 15초에서 끊습니다. 응답은 64KB까지만 읽습니다.
- 응답: 성공은 `{"success":true,"httpStatus":200,"action":"create","requestId":"...","bridge":{"forwarded_at":"..."}, ...크립토아이봇 응답 필드}`. 크립토아이봇이 거절하면 `{"success":false,"error":"managed_rejected","detail":"<상태> <오류 이름>","httpStatus":...,"requestId":"...","managed":{...}}`.
- 오류 코드: `invalid_request`(400), `invalid_token`(401), `method_not_allowed`(405), `too_many_requests`(429), `bridge_config_missing`·`bridge_credentials_unavailable`·`endpoint_invalid`(503), `managed_unavailable`(502: 연결 실패·타임아웃·응답 판독 실패), `managed_rejected`(크립토아이봇 거절). 거절도 **HTTP 200 본문**으로 오고 실제 상태는 `httpStatus` 에 담깁니다. HTTPS 가 아니면 `403` 평문입니다.
- **한 번만 보냅니다(자동 재시도 없음).** 타임아웃·`managed_unavailable` 처럼 결과가 불명확하면 새 주문을 만들지 말고 같은 `requestId` 로 `status` 를 먼저 조회하세요.
- 키·토큰·패스프레이즈는 응답·로그·예외 메시지에 남기지 않습니다. IP 당 10초에 10건까지만 받고(`data/managed_rate.json`), 시각·action·requestId·결과만 `data/managed_log.json` 에 남기며 본문은 기록하지 않습니다(둘 다 `data/` 안, `.gitignore`).
- **주의**: 이 주소를 아는 사람은 주문 생성(`create`)까지 요청할 수 있습니다. 링크를 공개하지 말고, 필요하면 피드와 함께 토큰을 교체하세요. 브릿지를 거친다고 주문 조건 검증이 생기는 것은 아닙니다.
- 로컬 시험: `IPICK_MANAGED_ALLOW_INSECURE=1` 이고 주소 호스트가 루프백(127.0.0.1·localhost·::1)일 때만 http 를 허용합니다. 운영 서버에서는 켜지 마세요.

### 수동 보유자산 손익 감시

AI 에이전트는 사용자의 명시적 요청을 구조화한 뒤 아래 `monitor_*` 액션으로 감시를 관리할 수 있습니다. `utils/managed.php` 주소와 인증은 위 관리 주문 대행과 같습니다. 클라이언트는 `telegramId`, 거래소 키, 패스프레이즈, `autoExecute`를 보내지 않습니다. 브릿지가 설정의 사용자 ID를 넣고, 서버는 브릿지 HMAC·권한·수동 보유 여부를 확인합니다.

- 등록: `{"action":"monitor_register","requestId":"mon-btc-001","symbol":"KRW-BTC","takeProfitPercent":2,"stopLossPercent":3,"amountKrw":20000,"durationMinutes":1440}`
- 매도 규모는 `amountKrw`(원화 금액)·`quantity`(코인 수량)·`sellAll`(보유 전량, `true`) 중 정확히 하나만 보냅니다. `amountKrw`와 `quantity`는 0보다 큰 숫자여야 하고, `sellAll`은 불리언 `true`만 받습니다(예: `{"action":"monitor_register","requestId":"mon-btc-002","symbol":"KRW-BTC","takeProfitPercent":2,"quantity":0.0015,"durationMinutes":1440}` 또는 `"sellAll":true`).
- 목록: `{"action":"monitor_list","requestId":"mon-list-001"}`
- 취소: `{"action":"monitor_cancel","requestId":"mon-cancel-001","ruleId":"<등록 응답의 rule.id>"}`
- `stopLossPercent`는 양수 절댓값(예: 3은 기준가 대비 -3%)이며 생략하면 손절 조건이 없습니다. `durationMinutes`는 1~1440 정수이며 생략하면 24시간입니다. 최소 매도 금액은 5,000원입니다.
- 등록 응답은 감시 `rule`과 고유 `rule.id`를 돌려줍니다. 목록은 각 감시 상태와 마지막 확인 결과를 반환합니다. 취소는 본인 계정의 활성 감시만 가능합니다. 가격 조건에 도달하면 한 번만 매도 주문을 제출하고 감시는 종료됩니다.
- 등록은 실제 시장가 매도를 허용합니다. 응답이 타임아웃되거나 불명확하면 등록 요청을 반복하지 말고 `monitor_list`로 기존 감시가 생겼는지 확인하세요. 푸시/앱 알림은 주문 접수 여부를 알리며 체결 완료를 뜻하지 않습니다.
- 브릿지→크립토아이봇 주소는 `IPICK_MANUAL_EXIT_URL` → `data/config.php`의 `managedMonitorUrl` → 기본 `https://ai.ibotcrypto.shop/api/manual-asset-exit-bridge` 순서입니다. 주문 API 주소 설정과 분리되어 있습니다.
- 에이전트는 사용자가 등록을 명시적으로 요청했을 때만 호출합니다. 감시 등록 전에 종목·금액·익절·손절 조건을 확인하고, 모호하거나 필수 값이 빠지면 질문합니다. 전략/스캘핑 자산은 서버가 차단하며, 그 밖에도 실전 수동 잔고와 매도 가능 수량을 서버가 재확인합니다.
