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
