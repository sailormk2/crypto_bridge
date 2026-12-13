"""크립토아이봇 관리 주문 요청 클라이언트. 서버 계약 확정 전에는 사용하지 않는다."""

import hashlib
import hmac
import json
import os
import secrets
import time
import urllib.error
import urllib.parse
import urllib.request


class ManagedOrderError(Exception):
    pass


def request_managed_order(action, payload, *, endpoint=None, api_key=None, telegram_id=None):
    """제안된 계약을 사용한다. 자동 재시도 및 브릿지 직접 주문 대체는 하지 않는다."""
    if action not in ('create', 'status', 'cancel') or not isinstance(payload, dict):
        raise ManagedOrderError('올바르지 않은 요청입니다.')
    endpoint = endpoint or os.environ.get('IPICK_MANAGED_ORDER_URL', '')
    api_key = api_key or os.environ.get('BRIDGE_API_KEY', '')
    telegram_id = telegram_id or os.environ.get('IPICK_TELEGRAM_ID', '')
    parsed = urllib.parse.urlsplit(endpoint)
    if parsed.scheme != 'https' or not parsed.hostname or parsed.username or parsed.password or parsed.fragment:
        raise ManagedOrderError('크립토아이봇 HTTPS 주문 API 주소가 필요합니다.')
    if not api_key.strip() or not telegram_id.strip():
        raise ManagedOrderError('브릿지 API 키와 사용자 ID가 필요합니다.')
    if not isinstance(payload.get('requestId'), str) or not payload['requestId'].strip():
        raise ManagedOrderError('주문 추적을 위한 requestId가 필요합니다.')
    if any(key in payload for key in ('action', 'telegramId', 'passphrase', 'apiKey')):
        raise ManagedOrderError('예약된 필드는 요청에 넣을 수 없습니다.')
    body = json.dumps(dict(payload, action=action, telegramId=telegram_id), ensure_ascii=False,
                      separators=(',', ':'), allow_nan=False).encode('utf-8')
    timestamp = str(int(time.time()))
    nonce = secrets.token_hex(16)
    signed = timestamp.encode() + b'.' + nonce.encode() + b'.' + body
    signature = hmac.new(api_key.encode(), signed, hashlib.sha256).hexdigest()
    request = urllib.request.Request(endpoint, data=body, method='POST', headers={
        'Content-Type': 'application/json',
        'X-Bridge-Key-Id': hashlib.sha256(api_key.encode()).hexdigest()[:16],
        'X-Bridge-Timestamp': timestamp,
        'X-Bridge-Nonce': nonce,
        'X-Bridge-Signature': signature,
    })
    try:
        # 리디렉션은 키 서명과 주문 요청이 다른 서버로 전송될 수 있으므로 금지한다.
        class NoRedirect(urllib.request.HTTPRedirectHandler):
            def redirect_request(self, req, fp, code, msg, headers, newurl):
                return None
        with urllib.request.build_opener(NoRedirect()).open(request, timeout=15) as response:
            result = json.loads(response.read().decode('utf-8'))
    except (urllib.error.URLError, TimeoutError, ValueError, OSError) as exc:
        raise ManagedOrderError('요청 결과를 확인하지 못했습니다. 같은 요청 ID로 상태를 먼저 조회하세요.') from exc
    if not isinstance(result, dict) or result.get('success') is not True or int(result.get('httpStatus', 200)) >= 400:
        raise ManagedOrderError('크립토아이봇이 요청을 수락하지 않았습니다. 상태를 확인하세요.')
    return result
