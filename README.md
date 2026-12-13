# Crypto Bridge (iPick Bridge v2.0)

외부 PHP 웹 호스팅에서 Upbit API를 안전하게 중계하기 위한 경량 브릿지 모듈입니다.  
Node.js가 없는 일반 PHP 서버에서도 동작하며, HMAC-SHA256 상호 인증과 429/418 재시도 백오프를 지원합니다.

## 주요 보안 및 안정성 기능
- **이중 인증 + HMAC-SHA256 서명**: `Bridge API Key` 기반 `X-Bridge-Key-Id`, `X-Bridge-Timestamp`(±60초), `X-Bridge-Nonce`(120초 중복 차단), `X-Bridge-Signature` 검증
- **AES-256-GCM 키 암호화**: 새로 저장하는 Upbit API 키는 PBKDF2와 AES-GCM으로 암호화되어 `data/config.php`에 저장 (이전 CBC 형식은 읽기 호환)
- **무차별 대입 차단 & IP 화이트리스트**: 인증 실패 누적 시 IP 임시 차단(`rate_limit.json`) 및 허용 IP 제한 지원
- **429 / 418 / 5xx 대응**: `Remaining-Req` 파싱, 멱등 조회/취소 자동 백오프 재시도, `wait`+`watch` 예약주문 동시 조회

## 서버측 자동 실행 (`utils/auto_tick.php`)

피클(아이봇) 토큰을 쓰지 않고 서버에서 5분마다 한 번씩 도는 스크립트입니다. 예약 대장(`data/reserved.json`)의 **유효시간 만료 취소**, **조건 주문 감시**, `data/auto_rules.json`에 적어 둔 **익절/손절 자동 매도**를 처리합니다. 크론 또는 외부 스케줄러(`https://도메인/ipick_bridge/utils/auto_tick.php?token=...`)에 붙여 쓰며, 설치·토큰 발급·대장 사용법은 [utils/auto_tick_cron.md](./utils/auto_tick_cron.md)에 정리되어 있습니다.

- 호출 인증은 `data/auto_secret.php`(PHP 가드 + `.htaccess`, 저장소 제외)에 둔 토큰입니다. 브릿지 API 키와 별개입니다.
- 주문 결과가 불명확하면 재전송하지 않고 거래소 주문 상태를 먼저 조회합니다. 시장가 매도는 코인 수량 기준입니다.
- 규칙 파일이 없거나 비어 있으면 자동 매도는 동작하지 않습니다.
- `utils/bridge_core.php`는 `api.php`와 이 스크립트가 설정·자격증명을 같은 방식으로 읽도록 공유하는 코드입니다.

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
