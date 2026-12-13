"""iPick 브릿지 스냅샷 만들기.

PHP 브릿지에서 잔고·미체결·최근 체결을 받고, 업비트 공개 시세로 평가금액·수익률을 계산해
drafts/ipick/snapshot.json 에 쓴다. 이 파일을 mini-app state 'snap' 으로 밀어 넣으면 화면이 갱신된다.
"""
import hashlib
import hmac
import json
import os
import secrets
import time
import urllib.request

KEY = os.environ["BRIDGE_API_KEY"].strip()
TEL = os.environ["IPICK_TELEGRAM_ID"].strip()
PW = os.environ["BRIDGE_PASSPHRASE"].strip()
URL = "https://YOUR_DOMAIN/ipick_bridge/api.php"  # 자기 브릿지 주소로 바꾸세요
OUT = "drafts/ipick/snapshot.json"


def load_reserved():
    """예약 주문 대장: uuid -> {"label": "...", "cancel_at": "YYYY-MM-DDTHH:MM:SS+09:00"}"""
    path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "reserved.json")
    try:
        with open(path, encoding="utf-8") as fp:
            data = json.load(fp)
        return data if isinstance(data, dict) else {}
    except (OSError, ValueError):
        return {}


def call(payload):
    body = json.dumps(dict(payload, telegramId=TEL, passphrase=PW))
    ts = str(int(time.time()))
    nonce = secrets.token_hex(16)
    key_id = hashlib.sha256(KEY.encode()).hexdigest()[:16]
    sig = hmac.new(KEY.encode(), f"{ts}.{nonce}.{body}".encode(), hashlib.sha256).hexdigest()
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
    with urllib.request.urlopen(req, timeout=20) as response:
        return json.loads(response.read().decode())


def known_markets():
    try:
        with open("drafts/ipick/markets.json", encoding="utf-8") as handle:
            return {row["market"] for row in json.load(handle)}
    except (OSError, ValueError):
        return set()


def market_names():
    """마켓 코드 → (한글명, 영문명). 상장폐지 종목은 목록에 없어 빈 값이 된다."""
    try:
        with open("drafts/ipick/markets.json", encoding="utf-8") as handle:
            rows = json.load(handle)
        return {row["market"]: (row.get("name", ""), row.get("en", "")) for row in rows}
    except (OSError, ValueError):
        return {}


CANDLE_PATHS = {
    "15": "/candles/minutes/15",
    "60": "/candles/minutes/60",
    "240": "/candles/minutes/240",
    "day": "/candles/days",
}


TIMEFRAMES = {"15": "15", "60": "60", "240": "240", "day": "1440"}


def bridge_candles(market, unit, count=40):
    """브릿지(get_candles) → 크립토아이봇 레디스. 과거→최신으로 오므로 뒤집어 최신→과거로 맞춘다."""
    try:
        res = call(
            {
                "action": "get_candles",
                "symbol": market,
                "timeframe": TIMEFRAMES[unit],
                "limit": count,
            }
        )
    except Exception:
        return []
    rows = res.get("candles") if isinstance(res, dict) else None
    out = []
    for row in reversed(rows if isinstance(rows, list) else []):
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
    return out


def candles(market, unit, count=40):
    """업비트 공개 캔들(키 불필요). 최신→과거 순으로 오는 것을 그대로 둔다. 브릿지가 비었을 때만 쓰는 대체 경로."""
    url = (
        "https://api.upbit.com/v1"
        + CANDLE_PATHS[unit]
        + "?market="
        + market
        + "&count="
        + str(count)
    )
    try:
        rows = json.loads(urllib.request.urlopen(url, timeout=15).read().decode())
    except Exception:
        return []
    out = []
    for row in rows if isinstance(rows, list) else []:
        try:
            out.append(
                {
                    "t": (row.get("candle_date_time_kst") or "")[5:16].replace("T", " "),
                    "o": float(row["opening_price"]),
                    "h": float(row["high_price"]),
                    "l": float(row["low_price"]),
                    "c": float(row["trade_price"]),
                    "v": float(row.get("candle_acc_trade_volume") or 0),
                }
            )
        except (KeyError, TypeError, ValueError):
            continue
    return out


def tickers(markets):
    """상장된 마켓만 골라 시세를 받는다. 상장폐지된 코인은 건너뛴다."""
    listed = known_markets()
    wanted = [m for m in markets if not listed or m in listed]
    out = {}
    if not wanted:
        return out
    url = "https://api.upbit.com/v1/ticker?markets=" + ",".join(wanted)
    try:
        data = json.loads(urllib.request.urlopen(url, timeout=20).read().decode())
        out = {row["market"]: row for row in data if isinstance(row, dict)}
    except Exception:
        for market in wanted:
            try:
                row = json.loads(
                    urllib.request.urlopen(
                        "https://api.upbit.com/v1/ticker?markets=" + market, timeout=10
                    ).read().decode()
                )[0]
                out[market] = row
            except Exception:
                continue
    return out


def main():
    balance = call({"action": "get_balance"})
    if not balance.get("success"):
        raise SystemExit("balance failed: " + json.dumps(balance, ensure_ascii=False)[:200])

    bridge_version = ""
    try:
        health = call({"action": "health"})
        if health.get("success"):
            bridge_version = str(health.get("version") or "")
    except Exception:
        pass

    krw = 0.0
    held = []
    for row in balance.get("accounts") or []:
        currency = row.get("currency")
        try:
            amount = float(row.get("balance") or 0) + float(row.get("locked") or 0)
        except (TypeError, ValueError):
            amount = 0.0
        if currency == "KRW":
            krw = float(row.get("balance") or 0)
            continue
        if amount <= 0:
            continue
        held.append({"currency": currency, "amount": amount, "avg": float(row.get("avg_buy_price") or 0)})

    prices = tickers(["KRW-" + c["currency"] for c in held])
    names = market_names()
    fallback = {"PDA": ("플레이랩", "PlayDapp")}

    def name_of(currency):
        got = names.get("KRW-" + currency)
        if got and got[0]:
            return got
        return fallback.get(currency, ("", currency))

    coins = []
    coin_total = 0.0
    for item in held:
        market = "KRW-" + item["currency"]
        price = float((prices.get(market) or {}).get("trade_price") or 0)
        value = price * item["amount"]
        coin_total += value
        pnl = 0.0
        if item["avg"] > 0:
            pnl = (price / item["avg"] - 1) * 100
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

    orders = []
    opened = call({"action": "get_orders"})
    open_rows = (opened.get("orders") or [])[:20]
    order_prices = tickers([r.get("market") for r in open_rows if r.get("market")])
    for row in open_rows:
        market = row.get("market", "")
        price = float(row.get("price") or 0)
        volume = float(row.get("remaining_volume") or row.get("volume") or 0)
        current = float((order_prices.get(market) or {}).get("trade_price") or 0)
        gap = None
        gain = None
        if current > 0 and price > 0:
            gap = round((price / current - 1) * 100, 2)
            gain = round((price - current) * volume)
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
        reserved = load_reserved().get(row.get("uuid", ""))
        if reserved:
            orders[-1]["reserved"] = reserved

    closed = []
    done = call({"action": "get_closed_orders", "limit": 100})
    for row in (done.get("orders") or [])[:100]:
        closed.append(
            {
                "market": row.get("market", ""),
                "side": row.get("side", ""),
                "price": row.get("price", ""),
                "volume": row.get("executed_volume") or row.get("volume") or "",
                "state": row.get("state", ""),
            }
        )

    charts = {}
    for item in coins[:6]:
        market = "KRW-" + item["currency"]
        if not item.get("listed", True):
            continue
        sets = {}
        for unit in ("15", "60", "240", "day"):
            rows = bridge_candles(market, unit, 40) or candles(market, unit, 40)
            if rows:
                sets[unit] = rows
        if sets:
            charts[market] = sets

    snapshot = {
        "success": True,
        "krw": round(krw, 2),
        "coins": coins,
        "coin_total": round(coin_total),
        "total": round(krw + coin_total),
        "orders": orders,
        "closed": closed,
        "charts": charts,
        "bridge_version": bridge_version,
        "checked_at": time.strftime("%m-%d %H:%M"),
    }
    os.makedirs(os.path.dirname(OUT), exist_ok=True)
    with open(OUT, "w", encoding="utf-8") as handle:
        json.dump(snapshot, handle, ensure_ascii=False)
    print(json.dumps({"krw": snapshot["krw"], "coin_total": snapshot["coin_total"],
                      "coins": len(coins), "orders": len(orders)}, ensure_ascii=False))


if __name__ == "__main__":
    main()
