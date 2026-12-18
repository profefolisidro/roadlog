#!/usr/bin/env python3
"""Pruebas de humo de la API PHP de Roadlog (contra un servidor local o remoto).

Uso: python3 mrkt/smoke-test.py [base_url]
Por defecto http://127.0.0.1:8090
"""
import json
import sys
import urllib.error
import urllib.request

BASE = (sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:8090").rstrip("/")
TOKEN = None


def call(method, path, body=None, expect=200, raw=False):
    url = BASE + path
    data = None
    headers = {"Accept": "application/json"}
    if TOKEN:
        headers["Authorization"] = "Bearer " + TOKEN
    if body is not None:
        data = json.dumps(body).encode()
        headers["Content-Type"] = "application/json"
    req = urllib.request.Request(url, data=data, headers=headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            status = r.status
            payload = r.read()
    except urllib.error.HTTPError as e:
        status = e.code
        payload = e.read()
    if status != expect:
        print(f"FALLO {method} {path}: esperaba {expect}, obtuve {status}: {payload[:400]!r}")
        raise SystemExit(1)
    if raw:
        return payload
    try:
        return json.loads(payload.decode())
    except Exception:
        return payload.decode()


def main():
    global TOKEN
    # registro del primer usuario (instalación limpia) o login si ya existe
    cfg = call("GET", "/api/auth/config")
    email = "test@roadlog.local"
    if cfg.get("registration"):
        r = call("POST", "/api/register", {"name": "Test", "email": email, "password": "secreto"}, 201)
    else:
        r = call("POST", "/api/login", {"email": email, "password": "secreto"})
    TOKEN = r["token"]
    print("login OK:", r["user"]["email"])

    assert call("GET", "/api/auth/config")["passkeys"] is False
    # idioma
    assert call("GET", "/api/me/language")["language"] == ""
    assert call("PUT", "/api/me/language", {"language": "es"})["language"] == "es"
    assert call("GET", "/api/me/language")["language"] == "es"

    # ajustes y categorías
    st = call("GET", "/api/settings")
    assert st["currency"] == "EUR" and st["prefillOdometer"] is True
    call("PUT", "/api/settings", {"prefillPrice": True, "prefillStation": True, "prefillOdometer": True,
                                  "prefillPricePerStation": True, "currency": "EUR", "volumeUnit": "L",
                                  "distanceUnit": "km", "dateFormat": "DD/MM/YYYY", "timezone": "Europe/Madrid"})
    cats = call("GET", "/api/settings/categories")
    assert "Insurance" in cats["categories"]
    call("PUT", "/api/settings/categories", {"categories": cats["categories"] + ["Revisión"]})
    assert "Revisión" in call("GET", "/api/settings/categories")["categories"]

    # vehículo
    v = call("POST", "/api/vehicles", {"name": "Jeep GNC", "make": "Jeep", "model": "Renegade", "year": 2019,
                                       "plate": "1234ABC", "fuelType": "CNG", "color": "#3b82f6"}, 201)
    vid = v["id"]
    assert v["active"] is True and v["showInStats"] is True
    vs = call("GET", "/api/vehicles")
    assert len(vs) == 1
    v = call("PUT", f"/api/vehicles/{vid}", {"name": "Jeep GNC 4xe", "make": "Jeep", "model": "Renegade",
                                             "year": 2019, "plate": "1234ABC", "fuelType": "CNG", "color": "#3b82f6"})
    assert v["name"] == "Jeep GNC 4xe"

    # repostajes (3, el último lleno cuenta el consumo)
    f1 = call("POST", f"/api/vehicles/{vid}/fillups", {"date": "2026-11-02T10:00:00.000Z", "odometer": 40000,
                                                       "fuelAmount": 10.0, "pricePerUnit": 1.824, "totalCost": 0,
                                                       "fullTank": True, "missedPrevious": False,
                                                       "station": "HAM Crevillente", "notes": ""}, 201)
    assert abs(f1["totalCost"] - 18.24) < 0.001
    f2 = call("POST", f"/api/vehicles/{vid}/fillups", {"date": "2026-11-20T10:00:00.000Z", "odometer": 40280,
                                                       "fuelAmount": 10.5, "pricePerUnit": 1.85, "totalCost": 0,
                                                       "fullTank": True, "missedPrevious": False,
                                                       "station": "HAM Crevillente", "notes": ""}, 201)
    fl = call("GET", f"/api/vehicles/{vid}/fillups")
    assert len(fl) == 2 and fl[0]["id"] == f2["id"]

    stats = call("GET", f"/api/vehicles/{vid}/stats")
    assert stats["totalFillups"] == 2 and abs(stats["totalDistance"] - 280) < 0.01
    assert abs(stats["avgConsumption"] - 10.5 / 280 * 100) < 0.01, stats
    chart = call("GET", f"/api/vehicles/{vid}/chart")
    assert len(chart) == 2 and abs(chart[1]["consumption"] - 3.75) < 0.01, chart

    # prefill
    call("POST", "/api/stations", {"name": "HAM Crevillente", "fuelType": "CNG"}, 201)
    pre = call("GET", f"/api/vehicles/{vid}/fillups/prefill")
    assert pre["odometer"] == 40280 and abs(pre["pricePerUnit"] - 1.85) < 0.001
    assert pre["station"] == "HAM Crevillente" and pre["stationPrices"]["ham crevillente"] == 1.85

    # gastos, recurrente y confirmar
    e1 = call("POST", f"/api/vehicles/{vid}/expenses", {"date": "2026-11-05T09:00:00.000Z", "amount": 320.5,
                                                        "category": "Insurance", "notes": "Póliza anual",
                                                        "odometer": 40100}, 201)
    e2 = call("POST", f"/api/vehicles/{vid}/expenses", {"date": "2026-12-01T09:00:00.000Z", "amount": 95.0,
                                                        "category": "Service", "notes": "Cambio aceite",
                                                        "odometer": 40300, "recurring": True,
                                                        "interval": "yearly", "nextDue": "2026-12-01T09:00:00.000Z"}, 201)
    assert e2["recurring"] is True and e2["recurringActive"] is True and e2["notifyDaysBefore"] == 7
    ex = call("GET", f"/api/vehicles/{vid}/expenses")
    assert len(ex) == 2
    # el gasto recurrente con nextDue == date NO es pago -> no debe aparecer en historial
    hist = call("GET", "/api/history")
    types = [(h["type"], h["amount"]) for h in hist]
    assert ("fillup", 18.24) in types and ("expense", 320.5) in types
    assert ("expense", 95.0) not in types, types
    # confirmar pago del recurrente: crea pago y avanza nextDue un año
    tmpl = call("POST", f"/api/expenses/{e2['id']}/confirm", {"amount": 98.0})
    assert tmpl["nextDue"].startswith("2027-12-01"), tmpl
    hist = call("GET", "/api/history")
    assert any(h["type"] == "expense" and h["amount"] == 98.0 for h in hist)
    # terminar recurrente
    call("POST", f"/api/expenses/{e2['id']}/end")
    ex = call("GET", f"/api/vehicles/{vid}/expenses")
    ended = [x for x in ex if x["id"] == e2["id"]][0]
    assert ended["recurringActive"] is False

    # recordatorios
    r1 = call("POST", f"/api/vehicles/{vid}/reminders", {"title": "ITV", "dueDate": "2026-12-30T00:00:00.000Z",
                                                          "dueOdometer": 41000, "notifyKmBefore": 1000,
                                                          "repeatMonths": 12, "repeatKm": 0,
                                                          "notifyDaysBefore": 7, "notes": ""}, 201)
    rem = call("GET", f"/api/vehicles/{vid}/reminders")
    assert len(rem) == 1
    due = call("GET", "/api/due-soon")
    assert any(x["title"] == "ITV" for x in due["reminders"]), due
    call("POST", f"/api/reminders/{r1['id']}/done")
    rem = call("GET", f"/api/vehicles/{vid}/reminders")
    assert len(rem) == 2 and rem[0]["done"] is True or any(x["done"] for x in rem)

    # dashboard (periodo sin filtro y con filtro)
    dash = call("GET", "/api/dashboard")
    assert dash["totalVehicles"] == 1 and dash["totalFillups"] == 2
    assert dash["perVehicle"][0]["vehicleId"] == vid
    tot = sum(m["totalSpent"] for m in dash["monthly"])
    # tras confirmar, la plantilla pasa a contar como pago (fecha original) + el pago nuevo, como en Go
    assert abs(dash["totalSpent"] - (18.24 + 19.425 + 320.5 + 98.0 + 95.0)) < 0.02, dash
    fd = call("GET", "/api/dashboard?from=2026-11-01&to=2026-11-30")
    assert fd["totalFillups"] == 2
    day = call("GET", "/api/dashboard?from=2026-11-01&to=2026-11-30&bucket=day")
    assert any(len(m["month"]) == 10 for m in day["monthly"])

    # layout del dashboard
    assert call("GET", "/api/dashboard/layout")["layout"] is None
    call("PUT", "/api/dashboard/layout", {"layout": json.dumps({"v": 2, "widgets": []})})
    assert json.loads(call("GET", "/api/dashboard/layout")["layout"])["v"] == 2

    # exportaciones CSV / copia
    csvv = call("GET", f"/api/vehicles/{vid}/export", raw=True).decode()
    assert csvv.startswith("Date,Odometer (km)") and "HAM Crevillente" in csvv
    csve = call("GET", f"/api/vehicles/{vid}/expenses/export", raw=True).decode()
    assert csve.startswith("Date,Amount,Category") and "Insurance" in csve
    bak = call("GET", "/api/backup")
    assert bak["vehicles"] and len(bak["fillups"]) == 2

    # usuarios
    u2 = call("POST", "/api/users", {"name": "Otra", "email": "otra@roadlog.local", "password": "clave"}, 201)
    assert len(call("GET", "/api/users")) == 2
    call("PUT", "/api/users/password", {"userId": u2["id"], "newPassword": "clave2"})
    call("DELETE", f"/api/users/{u2['id']}", expect=204)

    # auditoría
    aud = call("GET", "/api/audit?limit=5")
    assert aud["total"] > 0 and len(aud["entries"]) <= 5

    # preciosGNC
    pg = call("GET", "/api/preciosgnc")
    assert pg["ok"] is True and len(pg["gasolina95"]) > 10 and pg["gasolina95Min"]["precio"] > 0.5
    print("preciosGNC: GNC", len(pg["gnc"]), "HAM:", (pg.get("hamCrevillente") or {}).get("precioTexto"),
          "G95mín:", pg["gasolina95Min"]["precioTexto"], "fuentes:", pg["fuentes"])

    # notificaciones (config)
    n = call("POST", "/api/notifications", {"type": "webhook", "enabled": False, "config": "{}"}, 201)
    assert len(call("GET", "/api/notifications")) == 1
    call("PUT", f"/api/notifications/{n['id']}", {"type": "webhook", "enabled": True, "config": "{}"})
    call("DELETE", f"/api/notifications/{n['id']}", expect=204)

    # autobackup
    ab = call("GET", "/api/autobackup")
    assert ab["enabled"] is False
    call("PUT", "/api/autobackup", {"enabled": False, "type": "local", "schedule": "daily", "time": "03:00", "retain": 7})
    call("POST", "/api/autobackup/trigger")

    # stubs
    call("GET", "/api/vehicles/1/evcc", expect=200)
    call("GET", "/api/passkeys", expect=200)
    call("GET", "/api/vehicles/1/ev-stats", expect=200)

    # borrado masivo
    call("POST", "/api/fillups/bulk-delete", {"ids": [f1["id"], f2["id"]]})
    assert call("GET", f"/api/vehicles/{vid}/fillups") == []

    # restaurar copia
    res = call("POST", "/api/restore", bak)
    assert res["restored"] is True and res["fillups"] == 2
    assert len(call("GET", f"/api/vehicles/{vid}/fillups")) == 2

    # ── bi-fuel (GNC + Gasolina 95) ─────────────────────────────────────────
    vb = call("POST", "/api/vehicles", {"name": "SEAT León TGI", "make": "SEAT", "model": "León TGI", "year": 2021,
                                        "plate": "5678DEF", "fuelType": "Bifuel", "color": "#10b981"}, 201)
    bvid = vb["id"]
    # GNC: 40000 -> 40400 (400 km, 10.5 kg); Gasolina: 40300 -> 40900 (600 km, 28 L)
    call("POST", f"/api/vehicles/{bvid}/fillups", {"date": "2026-11-01T09:00:00.000Z", "odometer": 40000,
                                                    "fuelAmount": 10.0, "pricePerUnit": 1.80, "totalCost": 0,
                                                    "fullTank": True, "fuelType": "CNG", "station": "HAM Crevillente"}, 201)
    call("POST", f"/api/vehicles/{bvid}/fillups", {"date": "2026-11-10T09:00:00.000Z", "odometer": 40300,
                                                    "fuelAmount": 30.0, "pricePerUnit": 1.50, "totalCost": 0,
                                                    "fullTank": True, "fuelType": "Petrol", "station": "Repsol"}, 201)
    call("POST", f"/api/vehicles/{bvid}/fillups", {"date": "2026-11-20T09:00:00.000Z", "odometer": 40400,
                                                    "fuelAmount": 10.5, "pricePerUnit": 1.85, "totalCost": 0,
                                                    "fullTank": True, "fuelType": "CNG", "station": "HAM Crevillente"}, 201)
    fpet = call("POST", f"/api/vehicles/{bvid}/fillups", {"date": "2026-11-28T09:00:00.000Z", "odometer": 40900,
                                                           "fuelAmount": 28.0, "pricePerUnit": 1.55, "totalCost": 0,
                                                           "fullTank": True, "fuelType": "Petrol", "station": "Repsol"}, 201)
    assert fpet["fuelType"] == "Petrol" and fpet["totalCost"] == 43.4
    bst = call("GET", f"/api/vehicles/{bvid}/stats")
    byf = {b["fuelType"]: b for b in bst["byFuel"]}
    assert bst["totalFillups"] == 4 and abs(bst["totalDistance"] - 900) < 0.01, bst
    assert abs(byf["CNG"]["avgConsumption"] - 10.5 / 400 * 100) < 0.01, byf
    assert abs(byf["CNG"]["totalDistance"] - 400) < 0.01 and abs(byf["CNG"]["totalAmount"] - 10.5) < 0.01
    assert abs(byf["Petrol"]["avgConsumption"] - 28.0 / 600 * 100) < 0.01, byf
    assert abs(byf["Petrol"]["totalDistance"] - 600) < 0.01
    bch = call("GET", f"/api/vehicles/{bvid}/chart")
    assert len(bch) == 4
    cng_pts = [p for p in bch if p["fuelType"] == "CNG" and p["consumption"] > 0]
    pet_pts = [p for p in bch if p["fuelType"] == "Petrol" and p["consumption"] > 0]
    assert len(cng_pts) == 1 and abs(cng_pts[0]["consumption"] - 2.625) < 0.01, bch
    assert len(pet_pts) == 1 and abs(pet_pts[0]["consumption"] - 28.0 / 600 * 100) < 0.01, bch
    bhist = call("GET", "/api/history")
    assert any(h["type"] == "fillup" and h["fuelType"] == "Petrol" for h in bhist)
    # cambiar el combustible de un repostaje editando
    fpet2 = call("PUT", f"/api/fillups/{fpet['id']}", {"date": "2026-11-28T09:00:00.000Z", "odometer": 40900,
                                                         "fuelAmount": 28.0, "pricePerUnit": 1.55, "totalCost": 43.4,
                                                         "station": "Repsol", "fullTank": True, "missedPrevious": False,
                                                         "fuelType": "Petrol", "notes": ""})
    assert fpet2["fuelType"] == "Petrol"
    pre2 = call("GET", f"/api/vehicles/{bvid}/fillups/prefill")
    assert pre2["fuelType"] == "Petrol" and pre2["odometer"] == 40900

    print("TODAS LAS PRUEBAS OK")


if __name__ == "__main__":
    main()
