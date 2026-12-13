"""iPick 브릿지 미니앱 백엔드.

페이지가 차트를 열 때 그 종목의 캔들만 브릿지(get_candles)에 물어봐 바로 돌려준다.
- 비밀값은 셸 환경변수(BRIDGE_API_KEY, IPICK_TELEGRAM_ID, BRIDGE_PASSPHRASE)에서만 읽는다.
- 비밀값이 없으면 조용히 실패하고, 페이지는 스냅샷에 담긴 캔들로 그린다.
"""
import hashlib
import hmac
import json
import os
import secrets
import time
import urllib.parse
import urllib.request

from flask import Flask, jsonify, request

app = Flask(__name__)

URL = "https://YOUR_DOMAIN/ipick_bridge/api.php"  # 자기 브릿지 주소로 바꾸세요
TIMEFRAMES = {"15": "15", "60": "60", "240": "240", "day": "1440"}


def secret(name):
    return (os.environ.get(name) or "").strip()


def bridge(payload):
    key = secret("BRIDGE_API_KEY")
    tel = secret("IPICK_TELEGRAM_ID")
    pw = secret("BRIDGE_PASSPHRASE")
    if not (key and tel and pw):
        return {"success": False, "error": "bridge_credentials_missing"}
    body = json.dumps(dict(payload, telegramId=tel, passphrase=pw), ensure_ascii=False)
    ts = str(int(time.time()))
    nonce = secrets.token_hex(16)
    key_id = hashlib.sha256(key.encode()).hexdigest()[:16]
    sig = hmac.new(key.encode(), f"{ts}.{nonce}.{body}".encode(), hashlib.sha256).hexdigest()
    req = urllib.request.Request(
        URL,
        data=body.encode(),
        method="POST",
        headers={
            "Content-Type": "application/json",
            "User-Agent": "Mozilla/5.0",
            "X-Bridge-Key-Id": key_id,
            "X-Bridge-Timestamp": ts,
            "X-Bridge-Nonce": nonce,
            "X-Bridge-Signature": sig,
        },
    )
    with urllib.request.urlopen(req, timeout=7) as res:
        return json.loads(res.read().decode())


def upbit_candles(market, unit, limit):
    """거래소 공개 캔들(키 불필요). 짧게 파일 캐시해 연타해도 요청이 몰리지 않게 한다."""
    cache_dir = os.environ.get("DATA_DIR") or "."
    cache_path = os.path.join(cache_dir, f"candles_v2_{market.replace('-', '')}_{unit}_{limit}.json")
    try:
        if time.time() - os.path.getmtime(cache_path) < 3:
            with open(cache_path, encoding="utf-8") as fp:
                return json.load(fp)
    except OSError:
        pass
    if unit == "day":
        url = f"https://api.upbit.com/v1/candles/days?market={market}&count={limit}"
    else:
        url = f"https://api.upbit.com/v1/candles/minutes/{unit}?market={market}&count={limit}"
    req = urllib.request.Request(url, headers={"Accept": "application/json", "User-Agent": "Mozilla/5.0"})
    with urllib.request.urlopen(req, timeout=7) as res:
        rows = json.loads(res.read().decode())
    out = []
    for row in rows if isinstance(rows, list) else []:  # 업비트도 최신→과거 순, 페이지와 같은 방향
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
    try:
        with open(cache_path, "w", encoding="utf-8") as fp:
            json.dump(out, fp)
    except OSError:
        pass
    return out


@app.get("/api/candles")
def candles():
    market = (request.args.get("market") or "").upper().strip()
    unit = (request.args.get("unit") or "60").strip()
    limit = request.args.get("limit", "60")
    if not market.startswith("KRW-") or unit not in TIMEFRAMES or not limit.isdigit():
        return jsonify(success=False, error="bad_request"), 400
    limit = max(1, min(200, int(limit)))
    if secret("BRIDGE_API_KEY"):
        try:
            res = bridge(
                {
                    "action": "get_candles",
                    "symbol": market,
                    "timeframe": TIMEFRAMES[unit],
                    "limit": limit,
                }
            )
            rows = (res.get("candles") if isinstance(res, dict) and res.get("success") else None) or []
            if rows:
                out = []
                for row in reversed(rows):  # 브릿지는 과거→최신, 페이지는 최신→과거를 뒤집어 쓴다
                    try:
                        out.append(
                            {
                                "t": str(row.get("date") or "")[5:16],
                                "o": float(row["open"]),
                                "h": float(row["high"]),
                                "l": float(row["low"]),
                                "c": float(row["close"]),
                                "v": float(row.get("volume") or 0),
                            }
                        )
                    except (KeyError, TypeError, ValueError):
                        continue
                if out:
                    return jsonify(success=True, source="bridge", market=market, unit=unit, count=len(out), candles=out)
        except Exception:
            pass  # 브릿지가 없거나 느리면 아래 거래소 직접 조회로
    try:
        out = upbit_candles(market, unit, limit)
    except Exception as exc:
        return jsonify(success=False, error=f"candles_unavailable: {type(exc).__name__}")
    return jsonify(success=True, source="upbit", market=market, unit=unit, count=len(out), candles=out)


@app.get("/api/tickers")
def tickers():
    markets = (request.args.get("markets") or "").upper().strip()
    ms = [m.strip() for m in markets.split(",") if m.strip().startswith("KRW-")][:5]
    if not ms:
        return jsonify(success=False, error="bad_request"), 400
    cache_dir = os.environ.get("DATA_DIR") or "."
    cache_path = os.path.join(cache_dir, "tickers_" + "_".join(m.replace("KRW-", "") for m in ms) + ".json")
    try:
        if time.time() - os.path.getmtime(cache_path) < 15:
            with open(cache_path, encoding="utf-8") as fp:
                return jsonify(json.load(fp))
    except OSError:
        pass
    try:
        url = "https://api.upbit.com/v1/ticker?markets=" + ",".join(ms)
        req = urllib.request.Request(url, headers={"Accept": "application/json", "User-Agent": "Mozilla/5.0"})
        with urllib.request.urlopen(req, timeout=6) as res:
            rows = json.loads(res.read().decode())
    except Exception as exc:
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
    answer = {"success": True, "tickers": out}
    try:
        with open(cache_path, "w", encoding="utf-8") as fp:
            json.dump(answer, fp)
    except OSError:
        pass
    return jsonify(answer)


@app.get("/api/load")
def load():
    return jsonify(ok=True)
