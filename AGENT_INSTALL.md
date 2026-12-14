# AI Agent Installation Guide (crypto_bridge)

이 문서는 AI 에이전트가 외부 PHP 웹 서버에 `crypto_bridge`를 빠르고 안전하게 설치하기 위한 표준 체크리스트입니다.

## 1. 사전 환경 확인
터미널에서 아래 명령으로 PHP 버전과 필수 확장 모듈(`curl`, `openssl`, `json`)을 확인하세요.

```bash
php -v
php -m | grep -iE "curl|openssl|json"
```

- PHP 7.4 이상(권장 PHP 8.x) 및 `curl`, `openssl`, `json` 모듈이 모두 활성화되어 있어야 합니다.

## 2. 웹루트 배치 및 권한 설정
웹 서버의 도메인 루트(예: `/var/www/html/ipick_bridge` 또는 `~/public_html/ipick_bridge`)에 파일을 배치합니다.

```bash
chmod 750 data
```

- `data/` 디렉터리는 PHP 프로세스가 `config.php`, `nonces.json`, `rate_limit.json`을 생성/수정할 수 있도록 쓰기 권한이 있어야 합니다.
- 웹 서버에서 `data/` 전체에 대한 외부 접근을 차단해야 합니다. Apache는 `.htaccess`와 AllowOverride 설정을 확인하고, Nginx는 실제 경로에 맞는 `location ^~ /ipick_bridge/data/ { deny all; }`을 추가하세요. HTTPS를 필수로 구성하세요.
- `data/config.php`는 PHP 실행 가드(`defined('IPICK_BRIDGE')`)가 포함되어 있어 Apache/Nginx 모두에서 직접 열람이 차단됩니다.

## 3. 설치 완료 후 사용자 안내
파일 배치 및 권한 확인이 끝나면, 사용자에게 아래 웹 설치 주소를 열어 직접 키를 입력하도록 안내하세요.

- 설치 URL: `https://<도메인>/<설치경로>/index.php`
- 사용자가 입력할 항목:
  1. `텔레그램 ID`
  2. `복호화 암호 (Passphrase)`
  3. `Upbit Access Key` / `Upbit Secret Key`
  4. (선택) `허용할 메인 서버 IP`
- 설치 완료 화면에 표시되는 **브릿지 서버 IP**, **Endpoint URL**, **64자리 Bridge API Key(1회 표시)**를 아이봇 설정에 입력하면 연동이 완료됩니다.

## 4. 동작 확인 (선택)
설치 완료 후 메인 서버와 통신 가능한지 확인하려면:
- 메인 서버(아이봇) 설정 화면에서 **연결 테스트** 버튼을 클릭하세요.
- 설치가 끝나면 `index.php`는 삭제하지 않아도 됩니다. 설정 파일이 있으면 재설정이 차단됩니다. 원한다면 삭제해도 되며 이후 자동 업데이트는 삭제한 파일을 다시 만들지 않습니다.

## 5. AI 에이전트의 수동 보유자산 감시

사용자가 보유 종목의 익절·손절 가격에서 매도 감시를 명시적으로 요청하면 AI 에이전트는 종목, 매도 원화 금액, 익절률, 선택 손절률, 감시 시간을 추출합니다. 필수 값이 빠졌거나 표현이 모호하면 임의의 기본값을 넣지 말고 사용자에게 물어보세요. 감시 등록은 실제 시장가 매도를 허용합니다.

- 브릿지의 `utils/managed.php`에 피드 토큰 헤더 `X-Feed-Token`으로 POST 요청합니다. URL 쿼리 문자열에 토큰을 넣지 않습니다.
- 액션은 `monitor_register`, `monitor_list`, `monitor_cancel`입니다. 요청 예제와 제한은 [README의 수동 보유자산 손익 감시](./README.md#수동-보유자산-손익-감시)를 따릅니다.
- 등록 뒤 응답 `rule.id`를 사용자에게 안내하고 취소 시 사용합니다. 등록 응답이 불명확하면 재등록하지 말고 `monitor_list`로 먼저 상태를 확인합니다.
- 감시는 최대 24시간이며, 조건에 도달해 주문이 접수되거나 시간이 만료되면 종료됩니다. 주문 접수 알림을 체결 완료로 표현하지 않습니다.
- 브릿지 API 키, 거래소 API 키, 패스프레이즈, 토큰은 대화·요청 본문·로그에 출력하지 않습니다. 토큰은 비밀 저장소에서 헤더로 주입합니다.
