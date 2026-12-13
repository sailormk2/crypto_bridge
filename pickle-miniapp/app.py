"""iPick 브릿지 미니앱 백엔드.

페이지가 차트를 열 때 그 종목의 캔들만 브릿지(get_candles)에 물어봐 바로 돌려준다.
- 비밀값은 셸 환경변수(BRIDGE_API_KEY, IPICK_TELEGRAM_ID, BRIDGE_PASSPHRASE)에서만 읽는다.
- 비밀값이 없으면 조용히 실패하고, 페이지는 스냅샷에 담긴 캔들로 그린다.
"""
from datetime import datetime, timedelta, timezone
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

URL = "https://YOUR_DOMAIN/ipick_bridge/api.php"
FEED_URL = "https://YOUR_DOMAIN/ipick_bridge/utils/feed.php?token=YOUR_FEED_TOKEN"
ORDER_URL = "https://YOUR_DOMAIN/ipick_bridge/utils/order.php?token=YOUR_FEED_TOKEN"
TIMEFRAMES = {"15": "15", "60": "60", "240": "240", "day": "1440"}
KST = timezone(timedelta(hours=9))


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


def _market_names():
    cache_dir = os.environ.get("DATA_DIR") or "."
    local_path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "markets.json")
    cache_path = os.path.join(cache_dir, "markets_all.json")
    for path, max_age in ((local_path, None), (cache_path, 86400)):
        try:
            if max_age is not None and time.time() - os.path.getmtime(path) >= max_age:
                continue
            with open(path, encoding="utf-8") as fp:
                rows = json.load(fp)
            if isinstance(rows, list) and rows:
                out = {}
                for r in rows:
                    m = r.get("market") or ""
                    if m.startswith("KRW-"):
                        out[m] = (r.get("name") or r.get("korean_name") or "", r.get("en") or r.get("english_name") or "")
                if out:
                    return out
        except OSError:
            pass
    try:
        req = urllib.request.Request("https://api.upbit.com/v1/market/all?isDetails=false", headers={"Accept": "application/json", "User-Agent": "Mozilla/5.0"})
        with urllib.request.urlopen(req, timeout=6) as res:
            rows = json.loads(res.read().decode())
        if isinstance(rows, list):
            try:
                with open(cache_path, "w", encoding="utf-8") as fp:
                    json.dump(rows, fp, ensure_ascii=False)
            except OSError:
                pass
            return {r["market"]: (r.get("korean_name") or "", r.get("english_name") or "") for r in rows if (r.get("market") or "").startswith("KRW-")}
    except Exception:
        pass
    return {}


def _tickers_map(markets):
    wanted = sorted({m for m in markets if m and m.startswith("KRW-")})
    if not wanted:
        return {}
    try:
        url = "https://api.upbit.com/v1/ticker?markets=" + ",".join(wanted)
        req = urllib.request.Request(url, headers={"Accept": "application/json", "User-Agent": "Mozilla/5.0"})
        with urllib.request.urlopen(req, timeout=8) as res:
            rows = json.loads(res.read().decode())
        return {r["market"]: r for r in rows if isinstance(r, dict)}
    except Exception:
        out = {}
        for m in wanted:
            try:
                req = urllib.request.Request("https://api.upbit.com/v1/ticker?markets=" + m, headers={"Accept": "application/json", "User-Agent": "Mozilla/5.0"})
                with urllib.request.urlopen(req, timeout=5) as res:
                    rows = json.loads(res.read().decode())
                if isinstance(rows, list) and rows:
                    out[m] = rows[0]
            except Exception:
                continue
        return out


@app.get("/api/snap")
def snap():
    force = request.args.get("force") == "1"
    cache_dir = os.environ.get("DATA_DIR") or "."
    cache_path = os.path.join(cache_dir, "snap_cache.json")
    if not force:
        try:
            if time.time() - os.path.getmtime(cache_path) < 5:
                with open(cache_path, encoding="utf-8") as fp:
                    return jsonify(json.load(fp))
        except OSError:
            pass
    try:
        req = urllib.request.Request(FEED_URL, headers={"Accept": "application/json", "User-Agent": "Mozilla/5.0"})
        with urllib.request.urlopen(req, timeout=10) as res:
            feed = json.loads(res.read().decode())
    except Exception as exc:
        return jsonify(success=False, error=f"feed_error: {type(exc).__name__}")
    if not isinstance(feed, dict) or not feed.get("success"):
        return jsonify(success=False, error=(feed or {}).get("error") or "feed_failed")

    krw = float(feed.get("krw") or 0)
    held = []
    for row in feed.get("coins") or []:
        currency = row.get("currency")
        try:
            amount = float(row.get("balance") or 0) + float(row.get("locked") or 0)
        except (TypeError, ValueError):
            amount = 0.0
        if not currency or currency == "KRW" or amount <= 0:
            continue
        held.append({"currency": currency, "amount": amount, "avg": float(row.get("avg_buy_price") or 0)})

    names = _market_names()
    fallback = {"PDA": ("플레이랩", "PlayDapp")}

    def name_of(currency):
        got = names.get("KRW-" + currency)
        if got and got[0]:
            return got
        return fallback.get(currency, ("", currency))

    prices = _tickers_map(["KRW-" + c["currency"] for c in held])
    coins = []
    coin_total = 0.0
    for item in held:
        market = "KRW-" + item["currency"]
        price = float((prices.get(market) or {}).get("trade_price") or 0)
        value = price * item["amount"]
        coin_total += value
        pnl = (price / item["avg"] - 1) * 100 if item["avg"] > 0 else 0.0
        coins.append(
            {
                "currency": item["currency"],
                "name": name_of(item["currency"])[0],
                "en": name_of(item["currency"])[1] or item["currency"],
                "amount": f"{item['amount']:.8f}".rstrip("0").rstrip("."),
                "avg": item["avg"],
                "price": price,
                "value": round(value),
                "pnl": round(pnl, 2),
                "pnl_amount": round(value - item["avg"] * item["amount"]),
                "listed": market in prices,
            }
        )
    coins.sort(key=lambda c: -c["value"])

    open_rows = (feed.get("orders") or [])[:20]
    order_prices = _tickers_map([r.get("market") for r in open_rows if r.get("market")])
    orders = []
    for row in open_rows:
        market = row.get("market", "")
        price = float(row.get("price") or 0)
        volume = float(row.get("remaining_volume") or row.get("volume") or 0)
        current = float((order_prices.get(market) or {}).get("trade_price") or 0)
        gap = round((price / current - 1) * 100, 2) if current > 0 and price > 0 else None
        gain = round((price - current) * volume) if current > 0 and price > 0 else None
        orders.append(
            {
                "uuid": row.get("uuid", ""),
                "market": market,
                "side": row.get("side", ""),
                "price": row.get("price", ""),
                "volume": row.get("remaining_volume") or row.get("volume") or "",
                "current": current,
                "gap": gap,
                "gain": gain,
                "name": name_of(market.replace("KRW-", ""))[0],
                "created_at": row.get("created_at", ""),
            }
        )

    answer = {
        "success": True,
        "krw": round(krw, 2),
        "coins": coins,
        "coin_total": round(coin_total),
        "total": round(krw + coin_total),
        "orders": orders,
        "closed": [],
        "charts": {},
        "checked_at": datetime.now(KST).strftime("%m-%d %H:%M"),
    }
    try:
        with open(cache_path, "w", encoding="utf-8") as fp:
            json.dump(answer, fp, ensure_ascii=False)
    except OSError:
        pass
    return jsonify(answer)


@app.post("/api/cancel")
def cancel():
    body = request.get_json(silent=True) or {}
    uuid = str(body.get("uuid") or "").strip()
    cancel_all = bool(body.get("all"))
    if not uuid and not cancel_all:
        return jsonify(success=False, error="missing_target"), 400
    cache_dir = os.environ.get("DATA_DIR") or "."
    cache_path = os.path.join(cache_dir, "snap_cache.json")
    try:
        os.remove(cache_path)
    except OSError:
        pass
    payload = {"uuid": uuid} if uuid else {"action": "cancel_all"}
    try:
        req = urllib.request.Request(
            ORDER_URL,
            data=json.dumps(payload).encode(),
            method="POST",
            headers={"Content-Type": "application/json", "Accept": "application/json", "User-Agent": "Mozilla/5.0"},
        )
        with urllib.request.urlopen(req, timeout=15) as res:
            return jsonify(json.loads(res.read().decode()))
    except Exception as exc:
        return jsonify(success=False, error=f"cancel_error: {type(exc).__name__}")


@app.get("/api/load")
def load():
    return jsonify(ok=True)
