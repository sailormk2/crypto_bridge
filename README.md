# Crypto Bridge (iPick Bridge v2.0)

외부 PHP 웹 호스팅에서 Upbit API를 안전하게 중계하기 위한 경량 브릿지 모듈입니다.  
Node.js가 없는 일반 PHP 서버에서도 동작하며, HMAC-SHA256 상호 인증과 429/418 재시도 백오프를 지원합니다.

## 주요 보안 및 안정성 기능
- **이중 인증 + HMAC-SHA256 서명**: `Bridge API Key` 기반 `X-Bridge-Key-Id`, `X-Bridge-Timestamp`(±60초), `X-Bridge-Nonce`(120초 중복 차단), `X-Bridge-Signature` 검증
- **AES-256-CBC 키 암호화**: Upbit API 키는 `Passphrase`로 암호화되어 PHP 가드 파일(`data/config.php`)에 저장
- **무차별 대입 차단 & IP 화이트리스트**: 인증 실패 누적 시 IP 임시 차단(`rate_limit.json`) 및 허용 IP 제한 지원
- **429 / 418 / 5xx 대응**: `Remaining-Req` 파싱, 멱등 조회/취소 자동 백오프 재시도, `wait`+`watch` 예약주문 동시 조회

## 빠른 설치
1. 이 리포지토리를 웹 서버의 공개 경로(예: `/var/www/html/ipick_bridge`)에 배치합니다.
2. `data/` 폴더에 PHP 쓰기 권한이 있는지 확인합니다 (`chmod 750 data`).
3. 브라우저로 `https://your-domain.com/ipick_bridge/index.php`에 접속해 설정을 완료합니다.
4. 완료 화면에 표시되는 **Endpoint URL**, **64자리 Bridge API Key**, **브릿지 서버 IP(업비트 허용 IP 등록)**를 아이봇 설정에 입력합니다.

> AI 에이전트를 통한 자동 설치는 [AGENT_INSTALL.md](./AGENT_INSTALL.md)를 참고하세요.

## 지원 액션 (`POST /api.php`)
- `health`: 브릿지 상태 및 HMAC 활성화 여부 확인
- `verify`: 키 검증 및 KRW/USDT 잔고 확인
- `get_balance`: 전체 계좌(`ALL`) 또는 특정 코인(`targetCoin`) 조회
- `get_orders`: 미체결 주문 조회 (`wait` + `watch`)
- `get_order`: 단건 주문 조회 (미지정 시 미체결 전체)
- `get_closed_orders`: 체결 완료 주문 조회 (`state=done`)
- `get_ticker`: 현재가 조회
- `order`: 매수/매도 주문 실행 (시장가/지정가, `identifier` 지원)
- `cancel_order`: 단건 주문 취소 (이미 취소된 주문 멱등 처리)
- `cancel_all`: 특정 종목 미체결 일괄 취소
- `cancel_and_new`: 취소 후 재주문 (`/orders/cancel_and_new`)
