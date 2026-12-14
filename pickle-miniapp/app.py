"""내 크립토 자산 — 미니앱 백엔드.

업비트 공개 API(키 불필요)로 시세·캔들을 부른다. 잔고·미체결은 브릿지의
읽기 전용 피드(/api/account → utils/feed.php)를 그대로 받아 전달한다.
미체결 주문 취소는 /api/cancel(단건) · /api/cancel_all(전부) → 브릿지 utils/order.php 로 보낸다(주문 취소만 가능).
/api/load 의 답은 보기 전용 링크로도 나가므로 금액을 담지 않는다.
비밀값(토큰)은 이 파일의 URL 상수에만 두고, 응답·로그에는 남기지 않는다.
"""

import json
import os
import re
import time
import urllib.error
import urllib.request

from flask import Flask, jsonify, request

app = Flask(__name__)

BASE = "https://api.upbit.com/v1"
# 브릿지 읽기 전용 피드(잔고·미체결). 토큰을 바꾸려면 브릿지 data/auto_secret.php 와 이 값을 함께 고친다.
FEED_URL = "https://YOUR_DOMAIN/ipick_bridge/utils/feed.php?token=YOUR_FEED_TOKEN"
# 브릿지 주문 취소(같은 토큰). 이 주소를 아는 사람은 미체결 주문을 취소할 수 있다.
ORDER_URL = "https://YOUR_DOMAIN/ipick_bridge/utils/order.php?token=YOUR_FEED_TOKEN"
ORDER_TIMEOUT = 10
# 전부 취소는 브릿지가 미체결을 조회한 뒤 차례로 취소하므로 단건보다 오래 걸린다.
ORDER_ALL_TIMEOUT = 25
# 브릿지가 돌려주는 오류 코드만 그대로 전한다(내부 메시지·토큰·주소는 넘기지 않는다).
CANCEL_ERRORS = {
    "invalid_request",
    "order_not_open",
    "already_canceled",
    "too_many_requests",
    "cancel_failed",
    "cancel_partial",
    "orders_query_failed",
    "order_token_missing",
    "bridge_config_missing",
    "bridge_credentials_unavailable",
    "curl_unavailable",
    "method_not_allowed",
    "order_uuid_missing",
    "internal_error",
}
UUID_RE = re.compile(r"^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$")
TIMEOUT = 7
UA = "Mozilla/5.0"
MARKET_RE = re.compile(r"^KRW-[A-Z0-9]{1,12}$")
TIMEFRAMES = {"15": "15", "60": "60", "240": "240", "day": "days"}


def _get(url):
    req = urllib.request.Request(url, headers={"Accept": "application/json", "User-Agent": UA})
    with urllib.request.urlopen(req, timeout=TIMEOUT) as res:
        return json.loads(res.read().decode("utf-8"))


def _data_dir():
    return os.environ.get("DATA_DIR") or "."


def _cache_read(name, fresh_sec):
    """짧게 파일 캐시해 연타해도 거래소 요청이 몰리지 않게 한다."""
    path = os.path.join(_data_dir(), name)
    try:
        if time.time() - os.path.getmtime(path) < fresh_sec:
            with open(path, encoding="utf-8") as fp:
                return json.load(fp)
    except (OSError, ValueError):
        pass
    return None


def _cache_write(name, payload):
    try:
        with open(os.path.join(_data_dir(), name), "w", encoding="utf-8") as fp:
            json.dump(payload, fp)
    except OSError:
        pass


def upbit_candles(market, unit, limit):
    """거래소 공개 캔들(키 불필요). 페이지와 같은 방향(최신→과거)으로 돌려준다."""
    cached = _cache_read(f"candles_v2_{market.replace('-', '')}_{unit}_{limit}.json", 3)
    if cached is not None:
        return cached
    if unit == "day":
        url = f"{BASE}/candles/days?market={market}&count={limit}"
    else:
        url = f"{BASE}/candles/minutes/{unit}?market={market}&count={limit}"
    rows = _get(url)
    out = []
    for row in rows if isinstance(rows, list) else []:
        try:
            out.append(
                {
                    "t": str(row.get("candle_date_time_kst") or "")[5:16].replace("T", " "),
                    "o": float(row["opening_price"]),
                    "h": float(row["high_price"]),
                    "l": float(row["low_price"]),
                    "c": float(row["trade_price"]),
                    "v": float(row.get("candle_acc_trade_volume") or 0),
                }
            )
        except (KeyError, TypeError, ValueError):
            continue
    _cache_write(f"candles_v2_{market.replace('-', '')}_{unit}_{limit}.json", out)
    return out


@app.get("/api/candles")
def candles():
    market = (request.args.get("market") or "").upper().strip()
    unit = (request.args.get("unit") or "60").strip()
    limit = request.args.get("limit", "60")
    if not MARKET_RE.match(market) or unit not in TIMEFRAMES or not limit.isdigit():
        return jsonify(success=False, error="bad_request"), 400
    limit = max(1, min(200, int(limit)))
    try:
        out = upbit_candles(market, unit, limit)
    except Exception as exc:  # noqa: BLE001 - 종류만 알리고 값은 남기지 않는다
        return jsonify(success=False, error=f"candles_unavailable: {type(exc).__name__}")
    return jsonify(success=True, source="upbit", market=market, unit=unit, count=len(out), candles=out)


def _tickers_per_market(ms):
    """묶음 시세 요청이 거부되면(상장폐지 404 등) 시장별로 하나씩 다시 받는다.

    업비트는 한 묶음에 잘못된 코드가 하나만 있어도 응답 전체를 404 Code not found 로 준다.
    그래서 거래소가 모른다고 한 시장(unknown)과 통신이 안 된 시장(failed)을 나눠 돌려준다.
    """
    rows, unknown, failed = [], [], []
    for market in ms:
        try:
            got = _get(f"{BASE}/ticker?markets={market}")
        except urllib.error.HTTPError as exc:
            (unknown if exc.code in (400, 404) else failed).append(market)
        except Exception:  # noqa: BLE001 - 종류만 알린다
            failed.append(market)
        else:
            if isinstance(got, list) and got:
                rows.extend(got)
            else:
                failed.append(market)
    return rows, unknown, failed


@app.get("/api/tickers")
def tickers():
    markets = (request.args.get("markets") or "").upper().strip()
    ms = [m.strip() for m in markets.split(",") if MARKET_RE.match(m.strip())][:5]
    if not ms:
        return jsonify(success=False, error="bad_request"), 400
    name = "tickers_" + "_".join(m.replace("KRW-", "") for m in ms) + ".json"
    cached = _cache_read(name, 15)
    if cached is not None:
        return jsonify(cached)
    unknown, failed = [], []
    try:
        rows = _get(f"{BASE}/ticker?markets=" + ",".join(ms))
    except urllib.error.HTTPError as exc:
        if exc.code not in (400, 404):
            return jsonify(success=False, error="tickers_unavailable: HTTPError")
        if len(ms) == 1:
            # 한 종목만 물었는데 거부됐으면 그 종목의 문제다(상장폐지 등). 다시 부르지 않는다.
            rows, unknown, failed = [], list(ms), []
        else:
            # 상장폐지된 코인이 하나 섞이면 묶음 전체가 404 다. 시장별로 다시 받아 성공한 것만 쓴다.
            rows, unknown, failed = _tickers_per_market(ms)
            if failed and not rows:
                return jsonify(success=False, error="tickers_unavailable: partial")
    except Exception as exc:  # noqa: BLE001
        return jsonify(success=False, error=f"tickers_unavailable: {type(exc).__name__}")
    out = []
    for row in rows if isinstance(rows, list) else []:
        try:
            out.append(
                {
                    "market": row["market"],
                    "price": float(row["trade_price"]),
                    "rate": round(float(row.get("signed_change_rate") or 0) * 100, 2),
                    "change": row.get("change") or "EVEN",
                }
            )
        except (KeyError, TypeError, ValueError):
            continue
    if not out and not unknown:
        return jsonify(success=False, error="tickers_unavailable: empty")
    answer = {"success": True, "tickers": out}
    if unknown:
        # 시세가 없는 종목(상장폐지 등)이다. 화면은 이 종목을 listed:false 로 그린다.
        answer["missing"] = unknown
    if not failed:
        # 통신이 안 된 시장이 있으면 캐시하지 않는다(다음 요청이 그 시장을 다시 시도하게).
        _cache_write(name, answer)
    return jsonify(answer)


def _markets():
    """주문 티켓의 종목 검색에 쓰는 업비트 원화 마켓 목록. 거래소 공개 목록을 하루 캐시한다."""
    cached = _cache_read("markets_krw.json", 6 * 3600)
    if cached is not None:
        return cached
    try:
        rows = _get(f"{BASE}/market/all?isDetails=false")
    except Exception:  # noqa: BLE001 - 목록이 없으면 페이지는 검색을 비워 둔다
        return []
    out = []
    for row in rows if isinstance(rows, list) else []:
        if not isinstance(row, dict):
            continue
        market = str(row.get("market") or "")
        if not MARKET_RE.match(market):
            continue
        out.append(
            {
                "market": market,
                "name": row.get("korean_name") or "",
                "en": row.get("english_name") or "",
            }
        )
    if out:
        _cache_write("markets_krw.json", out)
    return out


@app.get("/api/markets")
def markets():
    rows = _markets()
    return jsonify(success=True, count=len(rows), markets=rows)


# 화면이 쓰는 피드 항목. 나머지(안내 문구·내부 상세)는 아래에서 안전한 것만 골라 붙인다.
ACCOUNT_KEYS = ("success", "sent_at", "krw", "coins", "orders")
ACCOUNT_ERROR_RE = re.compile(r"^[A-Za-z0-9_]{1,40}$")


@app.get("/api/account")
def account():
    """브릿지 피드의 잔고·미체결 JSON 을 그대로 돌려린다(읽기 전용)."""
    try:
        req = urllib.request.Request(FEED_URL, headers={"Accept": "application/json", "User-Agent": UA})
        with urllib.request.urlopen(req, timeout=TIMEOUT) as res:
            payload = json.loads(res.read().decode("utf-8"))
    except Exception as exc:  # noqa: BLE001 - 종류만 알리고 주소·토큰은 남기지 않는다
        return jsonify(success=False, error=f"account_unavailable: {type(exc).__name__}")
    if not isinstance(payload, dict):
        return jsonify(success=False, error="account_unavailable: bad_payload")
    # 피드 본문을 그대로 넘기면 안내 문구에 토큰·주소가 섞여 나갈 수 있다(피드 주소를 아는 사람은 잔고를 본다).
    out = {key: payload[key] for key in ACCOUNT_KEYS if key in payload}
    code = str(payload.get("error") or "").strip()
    if ACCOUNT_ERROR_RE.match(code):
        out["error"] = code
    message = _safe_text(payload.get("message"))
    if message:
        out["message"] = message
    return jsonify(out)


# 브릿지 주소에 들어 있는 토큰. 응답에 이 값이 섞여 나가지 않게 걸러 낸다.
_ORDER_TOKEN = (re.search(r"[?&]token=([^&\s]+)", ORDER_URL) or [None, ""])[1]
# 내부 주소·키·경로가 섞인 문구는 화면으로 보내지 않는다.
_UNSAFE_TEXT = re.compile(r"(?i)(https?:|www\.|token|passphrase|secret|\.php|[/\\])")
_TEXT_MAX = 200
_FIELD_RE = re.compile(r"^[0-9A-Za-z._-]{1,64}$")
_AT_RE = re.compile(r"^[0-9T:.+\-]{10,40}$")


def _safe_text(value, limit=_TEXT_MAX):
    """브릿지가 준 안내 문구 중 비밀값·주소·경로가 없는 짧은 것만 돌려준다."""
    if not isinstance(value, str):
        return ""
    text = value.strip()
    if not text or len(text) > limit:
        return ""
    if _UNSAFE_TEXT.search(text) or (_ORDER_TOKEN and _ORDER_TOKEN in text):
        return ""
    return text


def _safe_field(value):
    """가격·수량·identifier 같은 짧은 값. 숫자·영문·. _ - 만 남긴다."""
    if value is None:
        return ""
    text = str(value).strip()
    return text if _FIELD_RE.match(text) else ""


def _safe_uuid(value):
    text = str(value or "").strip()
    return text if UUID_RE.match(text) else ""


def _safe_market(value):
    text = str(value or "").strip().upper()
    return text if MARKET_RE.match(text) else ""


def _safe_side(value):
    text = str(value or "").strip().lower()
    return text if text in ("bid", "ask") else ""


def _clean_canceled(rows):
    """전부 취소 응답의 canceled 항목에서 화면에 필요한 안전한 값만 고른다."""
    out = []
    for item in rows if isinstance(rows, list) else []:
        if not isinstance(item, dict):
            continue
        row = {}
        uuid = _safe_uuid(item.get("uuid"))
        if uuid:
            row["uuid"] = uuid
        market = _safe_market(item.get("market"))
        if market:
            row["market"] = market
        side = _safe_side(item.get("side"))
        if side:
            row["side"] = side
        for key in ("price", "volume", "identifier"):
            val = _safe_field(item.get(key))
            if val:
                row[key] = val
        if row:
            out.append(row)
    return out[:200]


def _clean_failed(rows):
    """failed 항목도 같은 기준으로 줄인다. 오류 코드는 아는 것만 남긴다."""
    out = []
    for item in rows if isinstance(rows, list) else []:
        if not isinstance(item, dict):
            continue
        row = {}
        uuid = _safe_uuid(item.get("uuid"))
        if uuid:
            row["uuid"] = uuid
        market = _safe_market(item.get("market"))
        if market:
            row["market"] = market
        side = _safe_side(item.get("side"))
        if side:
            row["side"] = side
        ident = _safe_field(item.get("identifier"))
        if ident:
            row["identifier"] = ident
        code = str(item.get("error") or "").strip()
        if code in CANCEL_ERRORS:
            row["error"] = code
        if row:
            out.append(row)
    return out[:200]


def _order_call(payload, timeout):
    """브릿지 utils/order.php 로 POST 하고 JSON 본문을 돌려준다.

    실패는 (None, 예외 이름)으로 알린다. 주소·토큰·예외 메시지는 넘기지 않는다.
    """
    req = urllib.request.Request(
        ORDER_URL,
        data=json.dumps(payload).encode("utf-8"),
        headers={"Accept": "application/json", "Content-Type": "application/json", "User-Agent": UA},
        method="POST",
    )
    try:
        with urllib.request.urlopen(req, timeout=timeout) as res:
            return json.loads(res.read().decode("utf-8")), None
    except urllib.error.HTTPError as exc:  # 브릿지의 4xx/5xx 도 본문에 JSON 이 있다
        try:
            return json.loads(exc.read().decode("utf-8")), None
        except Exception:  # noqa: BLE001 - 종류만 알린다
            return None, "HTTPError"
    except Exception as exc:  # noqa: BLE001 - 종류만 알리고 값은 남기지 않는다
        return None, type(exc).__name__


@app.post("/api/cancel")
def cancel():
    """미체결 주문 하나를 브릿지에서 취소한다. 브릿지가 미체결 목록에 있는지 확인한 뒤 취소한다."""
    body = request.get_json(silent=True)
    if not isinstance(body, dict):
        body = request.form
    uuid = str(body.get("uuid") or "").strip()
    identifier = str(body.get("identifier") or "").strip()
    if uuid and not UUID_RE.match(uuid):
        return jsonify(success=False, error="invalid_request"), 400
    if not uuid and not (identifier and re.match(r"^[A-Za-z0-9._-]{1,64}$", identifier)):
        return jsonify(success=False, error="invalid_request"), 400
    payload = {"uuid": uuid} if uuid else {"identifier": identifier}
    answer, err = _order_call(payload, ORDER_TIMEOUT)
    if err:
        return jsonify(success=False, error=f"cancel_unavailable: {err}")
    if not isinstance(answer, dict):
        return jsonify(success=False, error="cancel_unavailable: bad_payload")
    if answer.get("success"):
        canceled = answer.get("canceled") if isinstance(answer.get("canceled"), dict) else {}
        out = {}
        for key in ("uuid", "market", "side", "price", "volume", "identifier"):
            if canceled.get(key) is not None:
                out[key] = str(canceled[key])
        return jsonify(success=True, canceled=out)
    code = str(answer.get("error") or "")
    return jsonify(success=False, error=code if code in CANCEL_ERRORS else "cancel_unavailable: rejected")


@app.post("/api/cancel_all")
def cancel_all():
    """미체결 주문을 전부 취소한다.

    클라이언트는 대상을 정하지 않는다. 브릿지가 방금 조회한 미체결 목록을 차례로 취소하고
    성공·실패를 함께 돌려준다. 일부만 실패하면 error=cancel_partial 과 함께 취소된 목록이 온다.
    """
    answer, err = _order_call({"action": "cancel_all"}, ORDER_ALL_TIMEOUT)
    if err:
        return jsonify(success=False, error=f"cancel_unavailable: {err}")
    if not isinstance(answer, dict):
        return jsonify(success=False, error="cancel_unavailable: bad_payload")
    canceled = _clean_canceled(answer.get("canceled"))
    failed = _clean_failed(answer.get("failed"))
    ok = answer.get("success") is True and not failed and not answer.get("error")
    out = {
        "success": ok,
        "canceledCount": len(canceled),
        "failedCount": len(failed),
        "canceled": canceled,
        "failed": failed,
    }
    if not ok:
        code = str(answer.get("error") or "").strip()
        out["error"] = code if code in CANCEL_ERRORS else "cancel_unavailable: rejected"
    message = _safe_text(answer.get("message"))
    if message:
        out["message"] = message
    checked_at = answer.get("checkedAt")
    if isinstance(checked_at, str) and _AT_RE.match(checked_at.strip()):
        out["checkedAt"] = checked_at.strip()
    return jsonify(out)


@app.get("/api/load")
def load():
    return jsonify(ok=True, source="upbit-public")
