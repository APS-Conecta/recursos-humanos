# SPDX-FileCopyrightText: 2026 APS Conecta
# SPDX-License-Identifier: AGPL-3.0-or-later
"""The browser steps of APS-Conecta/recursos-humanos#166, on a fresh throwaway instance (`make bundles`, `make instance-up`).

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
from contextlib import contextmanager
from datetime import date, timedelta
from pathlib import Path

from playwright.sync_api import TimeoutError as PlaywrightTimeout
from playwright.sync_api import expect, sync_playwright

BASE = "http://localhost:8086"
APP = f"{BASE}/index.php/apps/recursos_humanos/"
API = "/ocs/v2.php/apps/recursos_humanos/api/v1"
SHOTS = Path(sys.argv[1])
CHECKOUT = Path(sys.argv[2] if len(sys.argv) > 2 else ".").resolve()
SCRIPTS = "**/recursos_humanos/js/**"
FAILURE = "«Recursos Humanos» no se pudo cargar. Recarga la página y, si sigue igual, avisa al administrador."
FAILURE_S = 20
LOADING_TEXT = re.compile(r"\b\w+(ando|endo)\b[^.]*…")
WIDTHS = {1280: 900, 390: 844}
RUN = str(int(time.time()))
NAME = f"Persona Ficticia {RUN}"
YEAR = date.today().year

failures = []


def check(what, passed):
    print(("ok    " if passed else "FAIL  ") + what, flush=True)
    if not passed:
        failures.append(what)


# The instance: people, their Requests and the Delegation, by occ and the OCS API.


def occ(*args, env=None):
    compose = ["docker", "compose", "-f", "compose.dev.yaml", "-p", "recursos-humanos-dev", "exec", "-T", "--user", "www-data"]
    for key, value in (env or {}).items():
        compose += ["-e", f"{key}={value}"]
    done = subprocess.run([*compose, "nextcloud", "php", "occ", *args], cwd=CHECKOUT, capture_output=True, text=True)
    assert done.returncode == 0, done.stdout + done.stderr
    return done.stdout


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


PERSON = f"persona-{RUN}"
DIRECTOR = f"direccion-{RUN}"
PASSWORDS = {"admin": "admin", DIRECTOR: f"Directora-{RUN}-clave", PERSON: f"Ficticia-{RUN}-clave"}


def seed():
    occ("user:add", "--password-from-env", f"--display-name={NAME}", PERSON, env={"OC_PASS": PASSWORDS[PERSON]})
    occ("user:add", "--password-from-env", f"--display-name=Dirección Ficticia {RUN}", DIRECTOR, env={"OC_PASS": PASSWORDS[DIRECTOR]})
    occ("group:adduser", "role-director-cesfam", DIRECTOR)
    occ("group:adduser", "role-recursos-humanos", "admin")
    occ("recursos_humanos:default-records")
    ocs("admin", "POST", "settings/delegation", {"number": "1234", "date": f"{YEAR}-01-01"})
    for uid in ("admin", PERSON):
        if ocs("admin", "GET", f"people/{uid}")["person"]["startDate"] != "2019-03-04":
            ocs("admin", "POST", f"people/{uid}/start-date", {"startDate": "2019-03-04", "reason": "Datos ficticios."})
    ocs("admin", "POST", f"people/{PERSON}/jefatura", {"jefatura": "admin"})
    monday = date(YEAR, 3, 1)
    monday += timedelta(days=-monday.weekday() % 7)

    def asks(uid, week):
        start = monday + timedelta(weeks=week)
        asked = {"leaveType": "annualLeave", "from": str(start), "to": str(start + timedelta(days=1)), "comment": "", "givenNames": "Nombre", "surnames": "Ficticio"}
        return ocs(uid, "POST", "requests", asked)["request"]["id"]

    registered, approved = asks(PERSON, 0), asks(PERSON, 1)
    asks(PERSON, 2)
    for request in (registered, approved):
        ocs("admin", "POST", f"requests/{request}/approval")
    ocs("admin", "POST", f"requests/{registered}/registration")
    # The rest once per instance.
    if ocs("admin", "GET", "requests")["requests"]:
        return
    asks("admin", 0)
    mine = asks("admin", 1)
    ocs(DIRECTOR, "POST", f"requests/{mine}/approval")
    ocs("admin", "POST", f"requests/{mine}/registration")
    ocs("admin", "POST", "holidays", {"date": f"{YEAR}-03-31", "name": f"Feriado ficticio {RUN}", "scope": "local"})
    for name in ("Permiso", "Otro permiso"):
        ocs("admin", "POST", "local-leave-types", {"name": f"{name} ficticio {RUN}", "measure": "days", "unit": "habiles", "perYear": 1, "halfDays": False, "lapses": True, "needsApproval": True})


# What a person sees.


@contextmanager
def unanswered(page, *patterns):
    """The patterns' requests stay unanswered inside the block, and are aborted at its end."""
    held = []
    for pattern in patterns:
        page.route(pattern, lambda route: held.append(route))
    yield
    for pattern in patterns:
        page.route(pattern, lambda route: route.abort())
    for route in held:
        route.abort()


def api(path, exact=True):
    """The app's own calls to `path`, of any query."""
    return re.compile(re.escape(f"/apps/recursos_humanos/api/v1/{path}") + (r"(\?.*)?$" if exact else ""))


def fresh(page):
    page.unroute_all()
    page.goto("about:blank")


def open_at(page, address):
    fresh(page)
    page.goto(APP + address, wait_until="domcontentloaded")


def spinner_shows(page, where, label):
    spinner = page.get_by_role("img", name=label, exact=True)
    try:
        spinner.first.wait_for(timeout=8_000)
    except PlaywrightTimeout:
        check(f"{where}: a spinner is named «{label}»", False)
        return False
    size = spinner.first.locator("svg").get_attribute("width")
    shown = page.locator(".app-content, .app-sidebar").get_by_text(LOADING_TEXT).filter(visible=True).all_inner_texts()
    check(f"{where}: the spinner «{label}» is {size} px and no wait's text shows {shown}", size == "38" and not shown)
    return True


def centred(page, where, above):
    """The page's spinner is in the middle of what `above`, the last element over it, leaves of the content area."""
    ring = page.locator(".rh-page > .loading-icon svg").bounding_box()
    area = page.locator(".app-content").bounding_box()
    top = page.locator(above).last.bounding_box()
    top = top["y"] + top["height"]
    off = (ring["x"] + ring["width"] / 2 - area["x"] - area["width"] / 2, ring["y"] + ring["height"] / 2 - (top + area["y"] + area["height"]) / 2)
    scrolls = page.locator(".app-content").evaluate("(area) => area.scrollHeight > area.clientHeight || area.scrollWidth > area.clientWidth")
    check(f"{where}: the spinner is in the middle, off by {tuple(round(o, 1) for o in off)}, and nothing scrolls ({scrolls})", max(map(abs, off)) <= 1 and not scrolls)


def button(page, label):
    return page.locator("button", has=page.locator(".button-vue__text", has_text=re.compile(rf"^\s*{re.escape(label)}\s*$")))


def pick(page):
    """A file picked for «Subir planilla» of «Carga inicial»."""
    section = page.locator("section", has=page.get_by_role("heading", name="Carga inicial"))
    section.locator("input[type=file]").set_input_files({"name": "ficticia.xlsx", "mimeType": "application/octet-stream", "buffer": b"x"})


def busy(page, label, press, pattern, *others, picture=None):
    """«label», pressed: disabled under its own label, with the 20 px spinner beside it, while its call is unanswered, and
    each of `others` only disabled; idle again once the call ends."""
    pressed = button(page, label).first
    pressed.wait_for(timeout=30_000)
    with unanswered(page, pattern):
        press(pressed)
        try:
            expect(pressed).to_be_disabled()
            expect(pressed.locator(".button-vue__text")).to_have_text(label)
            icon = pressed.locator(".button-vue__icon").get_by_role("img", name="Cargando…").locator("svg")
            expect(icon).to_have_attribute("width", "20")
            expect(icon).to_be_visible()
            for other in others:
                expect(button(page, other).first).to_be_disabled()
                expect(button(page, other).first.locator(".loading-icon")).to_have_count(0)
            expect(page.locator("button .loading-icon")).to_have_count(1)
            check(f"«{label}» is busy, {others or 'no other button'} only disabled", True)
        except AssertionError as error:
            check(f"«{label}» is busy ({str(error).splitlines()[0]})", False)
        if picture:
            page.screenshot(path=str(SHOTS / f"{picture}.png"))
    try:
        expect(pressed).to_be_enabled()
        expect(pressed.locator(".loading-icon")).to_have_count(0)
        check(f"«{label}» is idle again when its call fails", True)
    except AssertionError as error:
        check(f"«{label}» is idle again ({str(error).splitlines()[0]})", False)
    page.unroute(pattern)


def startup_screen(page, width):
    screen = page.locator("#recursos_humanos > .aps-startup")
    # The line is in the page from the start, hidden: a role locator skips it unless told otherwise.
    line = screen.get_by_role("alert", include_hidden=True)
    page.unroute_all()
    page.route(SCRIPTS, lambda route: route.abort())
    opened = time.monotonic()
    page.goto(APP, wait_until="domcontentloaded")
    ring = screen.get_by_role("status")
    try:
        ring.wait_for(timeout=5_000)
    except PlaywrightTimeout:
        check(f"{width}: the startup spinner shows at once", False)
        page.screenshot(path=str(SHOTS / f"startup-{width}.png"))
        page.unroute(SCRIPTS)
        return
    check(f"{width}: the startup spinner shows at once", True)
    check(f"{width}: the line is hidden at first", not line.is_visible())
    check(f"{width}: the line names the app", line.text_content().strip() == FAILURE)
    box, area = ring.bounding_box(), page.locator("#recursos_humanos").bounding_box()
    off = tuple(box[a] + box[s] / 2 - area[a] - area[s] / 2 for a, s in (("x", "width"), ("y", "height")))
    check(f"{width}: the startup spinner is in the middle of the app area, off by {off}", max(map(abs, off)) <= 1)
    page.screenshot(path=str(SHOTS / f"startup-{width}.png"))
    check(f"{width}: the picture of the spinner is taken {time.monotonic() - opened:.1f} s in, before the line", not line.is_visible())
    try:
        line.wait_for(state="visible", timeout=(FAILURE_S + 10) * 1000)
        after = time.monotonic() - opened
        check(f"{width}: the line shows after {after:.1f} s", after >= FAILURE_S)
    except PlaywrightTimeout:
        check(f"{width}: the line shows after 20 s", False)
    page.screenshot(path=str(SHOTS / f"startup-line-{width}.png"))
    page.unroute(SCRIPTS)
    page.goto(APP, wait_until="domcontentloaded")
    page.locator(".rh-page h2").first.wait_for(timeout=30_000)
    check(f"{width}: the app replaces the startup screen", screen.count() == 0 and page.get_by_text(FAILURE).count() == 0)


PAGES = [
    ("mis-dias", "me", "Cargando tus días…"),
    ("mis-solicitudes", "requests", "Cargando tus solicitudes…"),
    ("por-decidir", "decisions", "Cargando las solicitudes por decidir…"),
    ("mi-equipo", "team", "Cargando tu equipo…"),
    ("por-registrar", "registrations", "Cargando las solicitudes por registrar…"),
    ("personal", "people", "Cargando el personal…"),
]
SETTINGS = [
    ("settings/overview-groups", "Cargando los grupos con vista general…"),
    ("recount-offers", "Cargando el recálculo por normativa con fecha pasada…"),
    ("rules", "Cargando la normativa…"),
    ("local-leave-types", "Cargando los permisos locales…"),
    ("holidays", "Cargando los días feriados…"),
    ("settings/delegation", "Cargando la delegación…"),
]
OFFER = {"id": 1, "state": "open", "from": f"{YEAR}-01-01", "versions": [{"title": "Capacitación", "version": 2, "from": f"{YEAR}-01-01"}]}


def offered(page):
    """An open Recount offer, which only an app update brings: its answer is made here."""
    body = json.dumps({"ocs": {"meta": {"status": "ok", "statuscode": 200}, "data": {"offers": [OFFER]}}})
    page.route(api("recount-offers"), lambda route: route.fulfill(status=200, content_type="application/json", body=body))


def waits(page, width):
    for address, path, label in PAGES:
        fresh(page)
        with unanswered(page, api(path)):
            page.goto(f"{APP}#{address}", wait_until="domcontentloaded")
            if spinner_shows(page, f"{width} #{address}", label):
                centred(page, f"{width} #{address}", ".rh-page > :is(h2, .rh-hint)")
            page.screenshot(path=str(SHOTS / f"wait-{address}-{width}.png"))

    fresh(page)
    offered(page)
    with unanswered(page, api("registrations")):
        page.goto(f"{APP}#por-registrar", wait_until="domcontentloaded")
        page.locator(".rh-page.notecard").wait_for(timeout=30_000)
        if spinner_shows(page, f"{width} under HR's banner", "Cargando las solicitudes por registrar…"):
            centred(page, f"{width} under HR's banner", ".rh-page > h2")
        page.screenshot(path=str(SHOTS / f"wait-banner-{width}.png"))

    fresh(page)
    with unanswered(page, *(api(path) for path, _ in SETTINGS)):
        page.goto(f"{APP}#ajustes", wait_until="domcontentloaded")
        for _, label in SETTINGS:
            spinner_shows(page, f"{width} #ajustes", label)
        page.screenshot(path=str(SHOTS / f"wait-ajustes-{width}.png"))

    fresh(page)
    offered(page)
    with unanswered(page, api("recount-offers/1/recount")):
        page.goto(f"{APP}#ajustes", wait_until="domcontentloaded")
        spinner_shows(page, f"{width} an open Recount offer", "Cargando los saldos que cambian…")

    fresh(page)
    with unanswered(page, api("totals"), api(f"people/{PERSON}")):
        page.goto(f"{APP}#personal", wait_until="domcontentloaded")
        spinner_shows(page, f"{width} «Totales»", "Cargando los totales…")
        page.locator(f"tr[aria-label='{NAME}']").click()
        spinner_shows(page, f"{width} a person's sidebar", "Cargando la ficha…")
        page.locator(".app-sidebar").evaluate("(sidebar) => Promise.all(sidebar.getAnimations().map((animation) => animation.finished))")
        page.screenshot(path=str(SHOTS / f"wait-ficha-{width}.png"))

    open_at(page, "#ajustes")
    with unanswered(page, api("initial-load/preview")):
        pick(page)
        spinner_shows(page, f"{width} «Subir planilla»", "Revisando la planilla…")
    expect(button(page, "Subir planilla").first).to_be_enabled()
    busy(page, "Subir planilla", lambda _: pick(page), api("initial-load/preview"), picture=f"busy-planilla-{width}")


def answered(page, path, change):
    """The app's own answer to `path`, its data changed by `change`: a state that takes many steps to reach."""

    def fulfil(route):
        answer = route.fetch()
        body = answer.json()
        change(body["ocs"]["data"])
        route.fulfill(response=answer, json=body)

    page.route(api(path), fulfil)


def step(path):
    """The call that takes a Request's step `path`."""
    return re.compile(rf"/api/v1/requests/\d+/{path}$")


def queued(page, address, path, change):
    """The page at `address`, its first Request changed by `change`."""
    fresh(page)
    answered(page, path, lambda data: change(data["requests"][0]))
    page.goto(f"{APP}#{address}", wait_until="domcontentloaded")


def confirmed(request):
    """A Request whose Cancellation its decider confirmed."""
    request.update(cancellation="confirmed")
    request["trail"][-1]["kind"] = "cancellationConfirmed"


def submit(pressed):
    """A form whose fields the browser asks to fill first, sent without them: the server's refusal is not the matter."""
    pressed.evaluate("(button) => { button.form.noValidate = true }")
    pressed.click()


def click(pressed):
    pressed.click()


def busy_buttons(page):
    open_at(page, "#mis-dias")
    busy(page, "Descargar cartola", click, api("people/admin/cartola"))
    button(page, "Nueva solicitud").first.click()
    dialog = page.get_by_role("dialog")
    dialog.wait_for()
    answered(page, "requests/preview", lambda data: data.update(errors=[]))
    for _ in range(2):
        dialog.locator(".rh-calendar__day:enabled").last.click()
    expect(button(page, "Enviar solicitud").first).to_be_enabled()
    busy(page, "Enviar solicitud", click, api("requests"), picture="busy-enviar-1280")

    fresh(page)
    # A Request that has not started, as «Pedir anulación» asks: on 26 December none of this year's is.
    answered(page, "requests", lambda data: [r.update({"from": f"{YEAR + 1}-03-01", "to": f"{YEAR + 1}-03-02"}) for r in data["requests"]])
    page.goto(f"{APP}#mis-solicitudes", wait_until="domcontentloaded")
    rows = page.locator(".rh-requests li")
    rows.filter(has_text="Pendiente").locator("a, button").first.click()
    busy(page, "Desistir", click, step("withdrawal"))
    rows.filter(has_text="Registrada").locator("a, button").first.click()
    busy(page, "Pedir anulación", click, step("cancellation"))
    busy(page, "Comprobante", click, step("receipt"))

    open_at(page, "#por-decidir")
    busy(page, "Aprobar", click, step("approval"), "Rechazar", picture="busy-aprobar-1280")
    page.set_viewport_size({"width": 390, "height": 844})
    busy(page, "Aprobar", click, step("approval"), "Rechazar", picture="busy-aprobar-390")
    page.set_viewport_size({"width": 1280, "height": 900})
    button(page, "Rechazar").first.click()
    busy(page, "Rechazar solicitud", click, step("rejection"))
    queued(page, "por-decidir", "decisions", lambda request: request.update(state="informed"))
    busy(page, "Tomar conocimiento", click, step("acknowledgement"))
    queued(page, "por-decidir", "decisions", lambda request: request.update(cancellation="asked"))
    busy(page, "Confirmar anulación", click, step("cancellation/confirmation"), "No confirmar")
    button(page, "No confirmar").first.click()
    busy(page, "No confirmar anulación", click, step("cancellation/non-confirmation"))

    open_at(page, "#por-registrar")
    busy(page, "Registrar", click, step("registration"))
    queued(page, "por-registrar", "registrations", lambda request: request.update(state="pending"))
    busy(page, "Registrar", click, step("outside-registration"))
    queued(page, "por-registrar", "registrations", confirmed)
    busy(page, "Registrar anulación", click, step("cancellation/registration"))
    queued(page, "por-registrar", "registrations", lambda request: request["person"].update(shift=True))
    busy(page, "Registrar", click, step("registration"), "Ajustar días")
    button(page, "Ajustar días").first.click()
    busy(page, "Guardar ajuste", click, step("adjustment"))

    open_at(page, "#personal")
    page.locator(f"tr[aria-label='{NAME}']").click()
    button(page, "Cambiar turno").first.click()
    busy(page, "Guardar", click, api(f"people/{PERSON}/shift"), picture="busy-turno-1280")
    for form, label in (
        ("Corregir fecha de ingreso", "Ver recálculo"),
        ("Corregir servicio anterior", "Ver recálculo"),
        ("Cambiar régimen", "Ver recálculo"),
        ("Corregir saldo", "Guardar"),
        ("Asignar jefatura", "Guardar"),
        ("Nombrar subrogante", "Nombrar"),
        ("Registrar licencia médica", "Registrar"),
    ):
        button(page, "Volver").first.click()
        button(page, form).first.click()
        busy(page, label, submit, re.compile(r"/api/v1/(people/|sick-leaves)"))
    # A record that begins in the middle of a year.
    open_at(page, "#personal")
    page.locator(f"tr[aria-label='Dirección Ficticia {RUN}']").click()
    button(page, "Fijar días administrativos").first.click()
    busy(page, "Guardar", submit, re.compile(r"/administrative-days$"))

    open_at(page, "#ajustes")
    busy(page, "Guardar grupos", click, api("settings/overview-groups"))
    save = ("Agregar permiso local", "Agregar día feriado", "Guardar delegación", "Quitar")
    for label, path in (("Agregar permiso local", "local-leave-types"), ("Agregar día feriado", "holidays"), ("Guardar delegación", "settings/delegation"), ("Quitar", "holidays/")):
        busy(page, label, click, api(path, exact=path != "holidays/"), *(other for other in save if other != label))
    busy(page, "Descargar planilla", click, api("initial-load/template"))
    row = {"row": 2, "uid": PERSON, "name": NAME, "reason": None, "jefatura": None, "balances": [], "recount": []}
    page.route(api("initial-load/preview"), lambda route: route.fulfill(json={"ocs": {"data": {"rows": [row]}}}))
    pick(page)
    busy(page, "Guardar", click, api("initial-load"), "Subir planilla")
    versions = api("local-leave-types/", exact=False)
    types = page.locator("section", has=page.get_by_role("heading", name="Permisos locales")).get_by_role("listitem")
    expect(types).to_have_count(2)
    types.first.get_by_role("button", name="Cambiar días por año").click()
    busy(page, "Guardar versión", click, versions, *save)
    with unanswered(page, versions):
        types.first.get_by_role("button", name="Guardar versión").click()
        types.last.get_by_role("button", name="Cambiar días por año").click()
        other = types.last.get_by_role("button", name="Guardar versión")
        try:
            expect(other).to_be_disabled()
            expect(other.locator(".loading-icon")).to_have_count(0)
            check("another Local leave type's «Guardar versión» is only disabled", True)
        except AssertionError as error:
            check(f"another Local leave type's «Guardar versión» is only disabled ({str(error).splitlines()[0]})", False)

    fresh(page)
    offered(page)
    page.goto(f"{APP}#ajustes", wait_until="domcontentloaded")
    busy(page, "Confirmar recálculo", click, api("recount-offers/1/confirmation"), "Descartar")
    busy(page, "Descartar", click, api("recount-offers/1/dismissal"), "Confirmar recálculo")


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
            startup_screen(page, width)
        for width, height in WIDTHS.items():
            page.set_viewport_size({"width": width, "height": height})
            waits(page, width)
        page.set_viewport_size({"width": 1280, "height": 900})
        busy_buttons(page)
        page.unroute_all()
        check(f"no error in the page {errors}", not errors)
        browser.close()
    print(f"{len(failures)} failure(s)")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
