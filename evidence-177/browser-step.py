# SPDX-FileCopyrightText: 2026 APS Conecta
# SPDX-License-Identifier: AGPL-3.0-or-later
"""The browser steps of APS-Conecta/recursos-humanos#177, on a fresh throwaway instance (`make bundles`, `make instance-up`).

Usage: browser-step.py <folder for the pictures> [<checkout>]. It prints one line per check and ends 1 when one fails.
"""

import base64
import json
import re
import subprocess
import sys
import time
import urllib.error
import urllib.request
from datetime import date, timedelta
from pathlib import Path

from playwright.sync_api import Error as PlaywrightError
from playwright.sync_api import expect, sync_playwright

BASE = "http://localhost:8086"
APP = f"{BASE}/index.php/apps/recursos_humanos/"
API = "/ocs/v2.php/apps/recursos_humanos/api/v1"
SHOTS = Path(sys.argv[1])
CHECKOUT = Path(sys.argv[2] if len(sys.argv) > 2 else ".").resolve()
WIDTHS = {1280: 900, 390: 844}
RUN = str(int(time.time()))
YEAR = date.today().year
PERSON = f"persona-{RUN}"
PASSWORDS = {"admin": "admin", PERSON: f"Ficticia-{RUN}-clave"}
CARGO = "Técnico en Enfermería de Nivel Superior"
REFUSED = "Mensaje ficticio de rechazo."

failures = []


def check(what, holds):
    """`holds` runs its assertions or gives a bool."""
    try:
        passed = holds() is not False
    except (AssertionError, PlaywrightError) as error:
        passed, what = False, f"{what} ({' '.join(str(error).split())[:170]})"
    print(("ok    " if passed else "FAIL  ") + what, flush=True)
    if not passed:
        failures.append(what)
    return passed


# The instance: a person, a late Request and Local leave types, by occ and the OCS API.


def occ(*args, env=None):
    compose = ["docker", "compose", "-f", "compose.dev.yaml", "-p", "recursos-humanos-dev", "exec", "-T", "--user", "www-data"]
    for key, value in (env or {}).items():
        compose += ["-e", f"{key}={value}"]
    done = subprocess.run([*compose, "nextcloud", "php", "occ", *args], cwd=CHECKOUT, capture_output=True, text=True)
    assert done.returncode == 0, done.stdout + done.stderr


def ocs(user, method, path, body=None):
    request = urllib.request.Request(f"{BASE}{API}/{path}?format=json", method=method)
    # Throwaway accounts of a throwaway instance: each one's password is made here.
    request.add_header("Authorization", "Basic " + base64.b64encode(f"{user}:{PASSWORDS[user]}".encode()).decode())
    request.add_header("OCS-APIRequest", "true")
    request.add_header("Content-Type", "application/json")
    try:
        with urllib.request.urlopen(request, json.dumps(body).encode() if body is not None else None, timeout=120) as answer:
            return json.load(answer)["ocs"]["data"]
    except urllib.error.HTTPError as error:
        raise RuntimeError(f"{method} {path}: {error.code} {error.read().decode()}") from error


def local_types(width):
    return [f"{name} {width} ficticio {RUN}" for name in ("Permiso", "Otro permiso")]


def seed():
    occ("user:add", "--password-from-env", f"--display-name=Persona Ficticia {RUN}", PERSON, env={"OC_PASS": PASSWORDS[PERSON]})
    occ("group:adduser", "role-recursos-humanos", "admin")
    occ("recursos_humanos:default-records")
    ocs("admin", "POST", "settings/delegation", {"number": "1234", "date": f"{YEAR}-01-01"})
    ocs("admin", "POST", f"people/{PERSON}/start-date", {"startDate": "2019-03-04", "reason": "Datos ficticios."})
    ocs("admin", "POST", f"people/{PERSON}/jefatura", {"jefatura": "admin"})
    for name in (name for width in WIDTHS for name in local_types(width)):
        ocs("admin", "POST", "local-leave-types", {"name": name, "measure": "days", "unit": "habiles", "perYear": 1, "halfDays": False, "lapses": True, "needsApproval": True})
    # A Request of last week; chips() makes it late or not.
    day = max(date.today() - timedelta(days=7), date(YEAR, 1, 2))
    while day.weekday() > 4:
        day += timedelta(days=1)
    ocs(PERSON, "POST", "requests", {"leaveType": "annualLeave", "from": str(day), "to": str(day + timedelta(days=1)), "comment": "", "givenNames": "Nombre", "surnames": "Ficticio"})


# What a person sees.


def api(path):
    """The app's own calls to `path`, of any query."""
    return re.compile(re.escape(f"/apps/recursos_humanos/api/v1/{path}") + r"(\?.*)?$")


def answer(route, data, status=200):
    route.fulfill(status=status, json={"ocs": {"meta": {"status": "ok", "statuscode": status}, "data": data}})


def open_at(page, address, routes=()):
    page.unroute_all()
    page.goto("about:blank")
    for pattern, handler in routes:
        page.route(pattern, handler)
    page.goto(APP + address, wait_until="domcontentloaded")


def held(page, pattern):
    """The pattern's requests, kept unanswered in the list."""
    routes = []
    page.route(pattern, lambda route: routes.append(route))
    return routes


def arrive(page, routes):
    """Waits until one of the held requests is on its way."""
    deadline = time.monotonic() + 10
    while not routes and time.monotonic() < deadline:
        page.evaluate("() => new Promise(requestAnimationFrame)")
    assert routes, "no request was sent"


def opened(page, name):
    """The row of the Local leave type `name`, its form opened."""
    section = page.locator("section", has=page.get_by_role("heading", name="Permisos locales"))
    row = section.get_by_role("listitem").filter(has=page.get_by_text(name, exact=True))
    row.get_by_role("button", name="Cambiar días por año").click()
    return row


def typed(row, per_year, day):
    row.get_by_label("Días por año").fill(per_year)
    row.get_by_label("Vigente desde").fill(day)


def keeps(row, per_year, day):
    expect(row.get_by_label("Días por año")).to_have_value(per_year, timeout=3_000)
    expect(row.get_by_label("Vigente desde")).to_have_value(day, timeout=3_000)


def save(row):
    row.get_by_role("button", name="Guardar versión").click()


def two_forms(page, width):
    names = local_types(width)
    first_day, day = f"{YEAR + 1}-02-01", f"{YEAR + 1}-03-01"
    versions = re.compile(r"/api/v1/local-leave-types/[^/]+/versions$")

    # As the ticket tells it: the second form is opened while the first one's save is on its way.
    open_at(page, "#ajustes")
    routes = held(page, versions)
    row = opened(page, names[0])
    typed(row, "3", first_day)
    save(row)
    arrive(page, routes)
    other = opened(page, names[1])
    typed(other, "7", day)
    other.scroll_into_view_if_needed()
    routes[0].continue_()
    expect(row).to_contain_text("versión 2: 3 desde")
    check(f"{width}: the saved form closes", lambda: expect(row.locator("form")).to_have_count(0))
    check(f"{width}: a form opened during another one's save keeps what was typed when that save ends", lambda: keeps(other, "7", day))
    page.screenshot(path=str(SHOTS / f"forms-{width}.png"))

    # Both open before the save.
    open_at(page, "#ajustes")
    row = opened(page, names[0])
    typed(row, "4", f"{YEAR + 1}-04-01")
    other = opened(page, names[1])
    typed(other, "8", day)
    if check(f"{width}: opening a form leaves the other one open with what was typed", lambda: keeps(row, "4", f"{YEAR + 1}-04-01")):
        # Refused: before its newest version.
        typed(row, "4", first_day)
        save(row)
        check(f"{width}: a refusal shows in its own form", lambda: expect(row.locator(".rh-error")).to_contain_text("la nueva rige desde un día posterior"))
        check(f"{width}: and not in the other one", lambda: expect(other.locator(".rh-error")).to_have_count(0))
        check(f"{width}: which keeps what was typed after a refusal", lambda: keeps(other, "8", day))
        typed(row, "4", f"{YEAR + 1}-04-01")
        save(row)
        expect(row).to_contain_text("versión 3: 4 desde")
        check(f"{width}: the saved one of two open forms closes", lambda: expect(row.locator("form")).to_have_count(0))
        check(f"{width}: the other one keeps what was typed after the save", lambda: keeps(other, "8", day))
        other.get_by_role("button", name="Cancelar").click()
        check(f"{width}: «Cancelar» closes its form", lambda: expect(other.locator("form")).to_have_count(0))

    # Cancelled and opened a second time while its save is on its way.
    open_at(page, "#ajustes")
    routes = held(page, versions)
    row = opened(page, names[1])
    typed(row, "5", first_day)
    save(row)
    arrive(page, routes)
    row.get_by_role("button", name="Cancelar").click()
    opened(page, names[1])
    typed(row, "6", day)
    routes[0].continue_()
    expect(row).to_contain_text("versión 2: 5 desde")
    check(f"{width}: a form opened a second time keeps what was typed when the first one's save ends", lambda: keeps(row, "6", day))


OFFER = {"id": 1, "state": "open", "from": f"{YEAR}-01-01", "versions": [{"title": "Capacitación", "version": 2, "from": f"{YEAR}-01-01"}]}


def recount(page, width):
    """An open Recount offer, which only an app update brings: its answers are made here."""
    offered = (api("recount-offers"), lambda route: answer(route, {"offers": [OFFER]}))
    recounted = api("recount-offers/1/recount")
    spinner = page.get_by_role("img", name="Cargando los saldos que cambian…")
    unchanged = page.get_by_text("No cambia ningún saldo.")
    for message, body, status in ((REFUSED, {"message": REFUSED}, 409), ("No se pudo cargar el recálculo. Recarga la página.", {}, 500), (None, {"recount": []}, 200)):
        routes = []
        open_at(page, "#ajustes", [offered, (recounted, lambda route: routes.append(route))])
        what = f"{width}: a Recount answered {status}"
        check(f"{what}: the spinner shows while it loads", lambda: expect(spinner).to_have_count(1, timeout=30_000))
        arrive(page, routes)
        answer(routes[0], body, status)
        if message is None:
            check(f"{what}: «No cambia ningún saldo.»", lambda: expect(unchanged).to_have_count(1))
            check(f"{what}: no spinner is left", lambda: expect(spinner).to_have_count(0, timeout=3_000))
            continue
        shown = page.get_by_text(message)
        expect(shown).to_have_count(1)
        shown.scroll_into_view_if_needed()
        check(f"{what}: no spinner is left beside the refusal", lambda: expect(spinner).to_have_count(0, timeout=3_000))
        check(f"{what}: it does not say that no Balance changes", lambda: expect(unchanged).to_have_count(0))
        if status == 409:
            page.screenshot(path=str(SHOTS / f"recount-{width}.png"))
        settling = held(page, api("recount-offers/1/dismissal"))
        page.get_by_role("button", name="Descartar").click()
        arrive(page, settling)
        check(f"{what}: nor while the offer is settled", lambda: expect(spinner).to_have_count(0, timeout=3_000))
        settling[0].abort()


MEASURE = """(card) => {
	const box = (element) => { const { left, right, top, bottom } = element.getBoundingClientRect(); return { left, right, top, bottom } }
	const style = getComputedStyle(card)
	const name = card.querySelector('.rh-card__head strong')
	return {
		inner: box(card).right - parseFloat(style.paddingRight) - parseFloat(style.borderRightWidth),
		left: box(card).left,
		name: box(name.parentElement),
		chips: [...card.querySelectorAll('.nc-chip')].map((chip) => ({ text: chip.innerText.trim(), whole: chip.querySelector('.nc-chip__text').scrollWidth <= chip.querySelector('.nc-chip__text').clientWidth, ...box(chip) })),
	}
}"""


def chips(page, width):
    """The chips of a late Request in its card, in both queues; the app's own answer with the case's changes."""
    cases = {
        "decisions": {"late": {}, "late, with cargos": {"cargos": [CARGO]}, "late, its Cancellation asked": {"cancellation": "asked"}, "not late": {"late": False}},
        "registrations": {"late, on shifts, its Cancellation confirmed": {"cancellation": "confirmed", "shift": True, "cargos": [CARGO]}},
    }
    for path, changes in cases.items():
        for case, change in changes.items():
            def changed(route, _request, change=change):
                first = queue["requests"][0]
                request = {**first, "late": change.get("late", True), "cancellation": change.get("cancellation", first["cancellation"])}
                request["person"] = {**first["person"], "cargos": change.get("cargos", []), "shift": change.get("shift", False)}
                if request["cancellation"] == "confirmed":
                    request["trail"] = [*first["trail"], {**first["trail"][-1], "kind": "cancellationConfirmed"}]
                answer(route, {**queue, "requests": [request]})

            queue = ocs("admin", "GET", "decisions")
            open_at(page, {"decisions": "#por-decidir", "registrations": "#por-registrar"}[path], [(api(path), changed)])
            card = page.locator(".rh-card")
            expect(card).to_have_count(1, timeout=30_000)
            seen = card.evaluate(MEASURE)
            expected = {"decisions": 1 + change.get("late", True), "registrations": 3}[path]
            texts = [chip["text"] for chip in seen["chips"]]
            over = [round(chip["right"] - seen["inner"], 1) for chip in seen["chips"]]
            what = f"{width} {path}, {case}"
            check(f"{what}: the chips {texts} stay in the card, past its inner edge by {over}", lambda: len(texts) == expected and max(over) <= 0.5)
            check(f"{what}: each chip's text is whole", lambda: all(chip["whole"] for chip in seen["chips"]))
            beside = all(chip["left"] >= seen["name"]["right"] for chip in seen["chips"])
            below = all(chip["top"] >= seen["name"]["bottom"] for chip in seen["chips"])
            check(f"{what}: the chips are all {'beside' if beside else 'below' if below else 'beside or below, mixed,'} the name", lambda: beside or below)
            if width == 1280:
                check(f"{what}: they are beside it where they fit", lambda: beside)
            page.screenshot(path=str(SHOTS / f"chips-{path}-{re.sub('[^a-z]+', '-', case.lower())}-{width}.png"))


def main():
    SHOTS.mkdir(exist_ok=True)
    seed()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        page = browser.new_context(viewport={"width": 1280, "height": 900}, locale="es-CL").new_page()
        errors = []
        page.on("pageerror", lambda error: errors.append(str(error)))
        page.goto(APP)
        page.fill("#user", "admin")
        page.fill("#password", PASSWORDS["admin"])
        page.click("button[type=submit]")
        page.wait_for_url(f"{APP}**", timeout=90_000)
        for width, height in WIDTHS.items():
            page.set_viewport_size({"width": width, "height": height})
            for part in (two_forms, recount, chips):
                # A part that cannot go on is a failure of its own; the next ones run.
                check(f"{width}: {part.__name__} ran to its end", lambda: part(page, width))
        check(f"no error in the page {errors}", lambda: not errors)
        browser.close()
    print(f"{len(failures)} failure(s)")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
