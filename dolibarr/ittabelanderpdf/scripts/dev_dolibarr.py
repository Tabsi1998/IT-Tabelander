#!/usr/bin/env python3
"""A disposable local Dolibarr 23.0.3 to render the Werkbank PDFs and e-mails against.

Same stack as IT-Tabelander's local check (scripts/local_check.py, group
"dolibarr", the same image): Dolibarr's own docker image built at a pinned
commit, MariaDB, Mailpit catching every e-mail, no data that survives. Never
talks to the production ERP. The module lives in dolibarr/ittabelanderpdf/ of
the IT-Tabelander repository; run this from that folder.

    python scripts/dev_dolibarr.py up         start Dolibarr + MariaDB + Mailpit (fresh install)
    python scripts/dev_dolibarr.py install    build the ZIP and unpack it into custom/
    python scripts/dev_dolibarr.py fixtures   company, bank account, customers, documents
    python scripts/dev_dolibarr.py pdf [name] render the examples (or those matching name) into docs/beispiele/
    python scripts/dev_dolibarr.py mails      e-mail scenarios, then Mailpit's messages into docs/beispiele/mails/
    python scripts/dev_dolibarr.py rollout    Mahnwesen and ticket texts into docs/rollout/, sent to Mailpit
    python scripts/dev_dolibarr.py ui         log in and check the card banner and the queue page
    python scripts/dev_dolibarr.py tickets    the module's own ticket confirmation (tests/ticket_confirm.php), checked in Mailpit
    python scripts/dev_dolibarr.py unterlagen company documents from the knowledge base (tests/unterlagen.php), mail form, ticket, setup
    python scripts/dev_dolibarr.py qs         QS checklists, test report, intake slip (tests/qs.php), phone page, setup, rights
    python scripts/dev_dolibarr.py sign       signatures on the device and sending (tests/sign.php), signing page
    python scripts/dev_dolibarr.py docs       documents per customer (tests/docs.php), tab, cards, widget, rules
    python scripts/dev_dolibarr.py kundenbereich the customer area's documents over the REST API (tests/portal_docs.php)
    python scripts/dev_dolibarr.py monatsbericht monthly report for maintenance customers (tests/report.php), setup tab, preview
    python scripts/dev_dolibarr.py all        up, install, fixtures, pdf, mails, rollout, ui, tickets, unterlagen, qs, sign, docs, ..., kundenbereich, monatsbericht
    python scripts/dev_dolibarr.py down       remove containers, volumes and network

Standard library only. Passwords are new on every start; the local test
administrator's login is kept in .local-testing/ (git-ignored) for the ui step.

IT-Tabelander's local check (group "dolibarr-modul") runs the same steps with
its own containers and ports and writes the examples outside docs/, so a check
never changes committed files:
    ITTABPDF_PREFIX    container names (default ittpdf-dolibarr)
    ITTABPDF_PORT      Dolibarr's port (default 18051)
    ITTABPDF_MAIL_PORT Mailpit's port (default 18151)
    ITTABPDF_OUT       folder for beispiele/ and rollout/ (default docs/)
"""

from __future__ import annotations

import http.cookiejar
import json
import os
import re
import secrets
import shutil
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import zipfile
from html import unescape
from html.parser import HTMLParser
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
STATE = ROOT / ".local-testing"
OUT = Path(os.environ.get("ITTABPDF_OUT") or ROOT / "docs").resolve()
EXAMPLES = OUT / "beispiele"
MAILS = EXAMPLES / "mails"
ROLLOUT = OUT / "rollout"
IMAGE = "local-ci/dolibarr:23.0.3"
BUILD = "https://github.com/Dolibarr/dolibarr-docker.git#73658fe7060709b3bc798e646284775ec0020101:images/23.0.3-php8.2"
MARIADB = "mariadb:11.4.13"
MAILPIT = "axllent/mailpit:v1.31.1"
PREFIX = os.environ.get("ITTABPDF_PREFIX") or "ittpdf-dolibarr"
NETWORK = f"{PREFIX}-net"
WEB = f"{PREFIX}-web"
DB = f"{PREFIX}-db"
MAIL = f"{PREFIX}-mail"
PORT = int(os.environ.get("ITTABPDF_PORT") or 18051)
MAIL_PORT = int(os.environ.get("ITTABPDF_MAIL_PORT") or 18151)
URL = f"http://127.0.0.1:{PORT}"
MAILPIT_URL = f"http://127.0.0.1:{MAIL_PORT}"
FIXTURES = "/opt/ittpdf-fixtures"
MODULE = "ittabelanderpdf"
LOGIN = STATE / "admin-login.json"


def shown(path: Path) -> str:
    """A path relative to the module folder when it lies inside, else in full."""
    try:
        return str(path.relative_to(ROOT))
    except ValueError:
        return str(path)


def docker(*args: str, check: bool = True, capture: bool = True) -> subprocess.CompletedProcess:
    binary = shutil.which("docker") or r"C:\Program Files\Docker\Docker\resources\bin\docker.exe"
    done = subprocess.run([binary, *args], capture_output=capture, text=True, encoding="utf-8", errors="replace")
    if check and done.returncode != 0:
        raise SystemExit(f"docker {' '.join(args[:3])} failed:\n{done.stdout}{done.stderr}")
    return done


def down() -> None:
    for name in (WEB, DB, MAIL):
        docker("rm", "--force", "--volumes", name, check=False)
    docker("network", "rm", NETWORK, check=False)
    print("removed", WEB, DB, MAIL, NETWORK)


def up() -> None:
    if docker("image", "inspect", IMAGE, check=False).returncode != 0:
        docker("build", "--tag", IMAGE, BUILD)
    down()
    password = secrets.token_urlsafe(18)
    admin_password = secrets.token_urlsafe(18)
    STATE.mkdir(exist_ok=True)
    LOGIN.write_text(json.dumps({"login": "admin", "password": admin_password}), encoding="utf-8")
    docker("network", "create", NETWORK)
    docker("run", "--detach", "--name", DB, "--network", NETWORK, "--network-alias", "db",
           "--tmpfs", "/var/lib/mysql", "--env", f"MARIADB_ROOT_PASSWORD={password}",
           "--env", "MARIADB_DATABASE=dolibarr", "--env", "MARIADB_USER=dolibarr",
           "--env", f"MARIADB_PASSWORD={password}", "--env", "TZ=Europe/Vienna", MARIADB)
    docker("run", "--detach", "--name", MAIL, "--network", NETWORK, "--network-alias", "mail",
           "--publish", f"127.0.0.1:{MAIL_PORT}:8025", MAILPIT)
    docker("run", "--detach", "--name", WEB, "--network", NETWORK,
           "--publish", f"127.0.0.1:{PORT}:80",
           "--mount", f"type=bind,source={ROOT / 'tests'},target={FIXTURES},readonly",
           "--env", "DOLI_DB_HOST=db", "--env", "DOLI_DB_NAME=dolibarr", "--env", "DOLI_DB_USER=dolibarr",
           "--env", f"DOLI_DB_PASSWORD={password}", "--env", "DOLI_ADMIN_LOGIN=admin",
           "--env", f"DOLI_ADMIN_PASSWORD={admin_password}", "--env", "DOLI_INSTALL_AUTO=1",
           "--env", f"DOLI_URL_ROOT={URL}", "--env", "DOLI_COMPANY_COUNTRYCODE=AT",
           "--env", "DOLI_COMPANY_NAME=IT-Tabelander", "--env", "DOLI_PROD=0",
           "--env", "PHP_INI_DATE_TIMEZONE=Europe/Vienna", IMAGE)
    deadline = time.time() + 420
    while time.time() < deadline:
        try:
            with urllib.request.urlopen(f"{URL}/index.php", timeout=5) as answer:
                if answer.status == 200:
                    print(f"Dolibarr 23.0.3 on {URL}, Mailpit on {MAILPIT_URL}")
                    return
        except (urllib.error.URLError, OSError):
            pass
        time.sleep(3)
    raise SystemExit("Dolibarr did not answer within 420 s")


def install() -> None:
    """The module exactly as the release ZIP ships it, unpacked into custom/."""
    built = subprocess.run([sys.executable, str(ROOT / "scripts" / "build_release.py")], capture_output=True, text=True)
    if built.returncode != 0:
        raise SystemExit(built.stdout + built.stderr)
    archive = Path(built.stdout.splitlines()[0])
    unpacked = STATE / "unpacked"
    shutil.rmtree(unpacked, ignore_errors=True)
    with zipfile.ZipFile(archive) as bundle:
        bundle.extractall(unpacked)
    docker("exec", WEB, "rm", "-rf", f"/var/www/html/custom/{MODULE}")
    docker("cp", str(unpacked / MODULE), f"{WEB}:/var/www/html/custom/{MODULE}")
    docker("exec", WEB, "chown", "-R", "www-data:www-data", f"/var/www/html/custom/{MODULE}")
    print("installed", archive.name)


def php(*args: str, script: str = "fixtures.php") -> dict:
    done = docker("exec", "-u", "www-data", WEB, "php", f"{FIXTURES}/{script}", *args, check=False)
    if done.returncode != 0:
        raise SystemExit(f"{script} {' '.join(args)} failed:\n{done.stdout}{done.stderr}")
    return json.loads(done.stdout.strip().splitlines()[-1])


def fixtures() -> None:
    php("base")
    print(json.dumps(php("setup"), indent=2, ensure_ascii=False))
    print("company, bank account, customers and documents are in place")


def pdf(only: str = "") -> None:
    """Every sample document rendered with werkbank, copied to docs/beispiele/."""
    print(json.dumps(php("render", only), indent=2, ensure_ascii=False))
    EXAMPLES.mkdir(parents=True, exist_ok=True)
    docker("cp", f"{WEB}:/tmp/ittpdf-out/.", str(EXAMPLES))
    for target in sorted(EXAMPLES.glob("*.pdf")):
        print(f"{shown(target)}  {target.stat().st_size // 1024} KB")


def mailpit(path: str) -> dict:
    with urllib.request.urlopen(f"{MAILPIT_URL}/api/v1/{path}", timeout=30) as answer:
        return json.loads(answer.read().decode("utf-8"))


def save_mail(path: Path, html: str) -> None:
    """A caught message as a file to look at: with a charset, so umlauts show (Dolibarr's own wrapper has none)."""
    if html and "charset" not in html[:600].lower():
        html = '<meta charset="utf-8">' + html
    path.write_text(html, encoding="utf-8")


def mails() -> None:
    """E-mail scenarios in PHP, then every caught message as HTML plus a summary."""
    urllib.request.urlopen(urllib.request.Request(f"{MAILPIT_URL}/api/v1/messages", method="DELETE"), timeout=30)
    result = php("mails")
    (STATE / "ui.json").write_text(json.dumps({"planned_propal": result.get("planned_propal")}), encoding="utf-8")
    docker("cp", f"{WEB}:/tmp/ittpdf-out/angebot-1-kundenbereich-an.pdf", str(EXAMPLES / "angebot-1-kundenbereich-an.pdf"))
    MAILS.mkdir(parents=True, exist_ok=True)
    for old in MAILS.glob("*"):
        if old.is_file():
            old.unlink()
    summary = []
    messages = sorted(mailpit("messages?limit=200").get("messages", []), key=lambda entry: entry["Created"])
    for number, item in enumerate(messages, 1):
        detail = mailpit(f"message/{item['ID']}")
        to = ", ".join(entry["Address"] for entry in detail.get("To") or [])
        bcc = ", ".join(entry["Address"] for entry in detail.get("Bcc") or [])
        attachments = [entry["FileName"] for entry in detail.get("Attachments") or []]
        inline = [entry.get("ContentID", "") for entry in detail.get("Inline") or []]
        slug = f"{number:02d}-" + re.sub(r"[^a-z0-9]+", "-", f"{detail['Subject']} {to}".lower()).strip("-")[:80]
        save_mail(MAILS / f"{slug}.html", detail.get("HTML") or "")
        found = re.search(r">\s*((?:Hallo|Guten Tag)[^<]*)<", detail.get("HTML") or "")
        greeting = found.group(1).strip() if found else ""
        summary.append({"file": f"{slug}.html", "subject": detail["Subject"], "to": to, "bcc": bcc,
                        "attachments": attachments, "inline": inline, "greeting": greeting})
    (MAILS / "uebersicht.json").write_text(json.dumps({"scenarios": result, "messages": summary}, indent=2, ensure_ascii=False), encoding="utf-8")
    print(json.dumps(result, indent=2, ensure_ascii=False))
    # Every message is one document: one <html>, one </html> (the automatic send must not be wrapped twice).
    doubled = [entry["file"] for entry in summary if (MAILS / entry["file"]).read_text(encoding="utf-8").lower().count("</html>") > 1]
    if doubled:
        raise SystemExit(f"mails with a document inside a document: {', '.join(doubled)}")
    print(f"{len(summary)} messages -> {shown(MAILS)}")


def rollout() -> None:
    """Texts for production outside this module, into docs/rollout/, and their mails."""
    result = php("rollout")
    target = ROLLOUT
    target.mkdir(parents=True, exist_ok=True)
    docker("cp", f"{WEB}:/tmp/ittpdf-rollout/.", str(target))
    docker("cp", f"{WEB}:/tmp/ittpdf-out/mahnwesen-brieftext-simulation.pdf", str(EXAMPLES / "mahnwesen-brieftext-simulation.pdf"))
    MAILS.mkdir(parents=True, exist_ok=True)
    for old in MAILS.glob("rollout-*"):
        old.unlink()
    wanted = ("Zahlungserinnerung", "Mahnung", "Ticket", "TS2611")
    messages = sorted(mailpit("messages?limit=200").get("messages", []), key=lambda entry: entry["Created"])
    number = 0
    for item in messages:
        if not any(word in item["Subject"] for word in wanted):
            continue
        number += 1
        detail = mailpit(f"message/{item['ID']}")
        slug = f"rollout-{number:02d}-" + re.sub(r"[^a-z0-9]+", "-", detail["Subject"].lower()).strip("-")[:70]
        save_mail(MAILS / f"{slug}.html", detail.get("HTML") or "")
    print(json.dumps(result, indent=2, ensure_ascii=False))
    print(f"{number} rollout messages -> {shown(MAILS)}")


def ui() -> None:
    """Log in as the local test administrator and look at the pages a person uses."""
    state = json.loads((STATE / "ui.json").read_text(encoding="utf-8")) if (STATE / "ui.json").exists() else {}
    login = json.loads(LOGIN.read_text(encoding="utf-8"))
    jar = http.cookiejar.CookieJar()
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
    page = opener.open(f"{URL}/index.php", timeout=30).read().decode("utf-8", "replace")
    token = re.search(r'name="token" value="([^"]+)"', page).group(1)
    form = urllib.parse.urlencode({"token": token, "actionlogin": "login", "loginfunction": "loginfunction",
                                   "username": login["login"], "password": login["password"]}).encode()
    opener.open(f"{URL}/index.php?mainmenu=home", data=form, timeout=30).read()
    checks = []

    def look(name: str, path: str, needles: list[str]) -> None:
        html = opener.open(f"{URL}{path}", timeout=60).read().decode("utf-8", "replace")
        # Dolibarr writes some characters as entities (· as &middot;).
        missing = [needle for needle in needles if needle not in html and needle not in unescape(html)]
        checks.append({"page": name, "ok": not missing, "missing": missing})
        (STATE / f"ui-{name}.html").write_text(html, encoding="utf-8")

    # The e-mail logo must load without a session (mail clients have none)
    # and keep its transparency (PNG colour type 6, RGBA).
    with urllib.request.urlopen(f"{URL}/custom/ittabelanderpdf/public/maillogo.php", timeout=30) as answer:
        data = answer.read()
        width, height = int.from_bytes(data[16:20], "big"), int.from_bytes(data[20:24], "big")
        checks.append({"page": "maillogo without login", "ok": answer.status == 200 and answer.headers.get("Content-Type") == "image/png"
                       and data[1:4] == b"PNG" and data[25] == 6 and width <= 480 and "max-age" in (answer.headers.get("Cache-Control") or ""),
                       "missing": [f"{answer.status} {answer.headers.get('Content-Type')} {width}x{height} {answer.headers.get('Cache-Control')}"]})
    with urllib.request.urlopen(f"{URL}/custom/ittabelanderpdf/public/maillogo.php?variant=dark", timeout=30) as answer:
        data = answer.read()
        checks.append({"page": "dark maillogo without login", "ok": answer.status == 200 and data[1:4] == b"PNG" and data[25] == 6
                       and int.from_bytes(data[16:20], "big") <= 480, "missing": [f"{answer.status} {len(data)} bytes"]})
    # Dolibarr's WAF checks every POST: the texts must pass it, or nobody can save them.
    samples = [ROLLOUT / "mahnwesen" / "mahnung-1.html", ROLLOUT / "ticket" / "signatur.html",
               next(MAILS.glob("*von-hand*angebot*.html"), None) or next(MAILS.glob("*von-hand*.html"))]
    for sample in samples:
        page = opener.open(f"{URL}/custom/ittabelanderpdf/admin/setup.php", timeout=30).read().decode("utf-8", "replace")
        token = re.search(r'name="token" value="([^"]+)"', page).group(1)
        body = urllib.parse.urlencode({"token": token, "action": "none", "content": sample.read_text(encoding="utf-8")}).encode()
        try:
            status = opener.open(f"{URL}/custom/ittabelanderpdf/admin/setup.php", data=body, timeout=30).status
        except urllib.error.HTTPError as error:
            status = error.code
        checks.append({"page": f"POST {sample.name} passes the WAF", "ok": status == 200, "missing": [str(status)]})
    look("queue", "/custom/ittabelanderpdf/queue.php", ["Automatischer Versand", "Gesendet"])
    look("setup", "/custom/ittabelanderpdf/admin/setup.php", ["ITTABPDF_AUTOSEND_DELAY", "Angebot · Sie", "action=update_templates"])
    # The template choice in Dolibarr's own mail form: readable labels, each once
    # (a label in brackets showed only "Sie"/"Du" there, #162).
    def template_options(path: str) -> list[str]:
        html = opener.open(f"{URL}{path}", timeout=60).read().decode("utf-8", "replace")
        found = re.search(r'<select[^>]*id="modelmailselected"[^>]*>(.*?)</select>', html, re.S)
        options = re.findall(r"<option[^>]*>(.*?)</option>", found.group(1), re.S) if found else []
        return [unescape(re.sub(r"<[^>]+>", "", option)).strip() for option in options]

    if state.get("planned_propal"):
        card_html = opener.open(f"{URL}/comm/propal/card.php?id={state['planned_propal']}", timeout=60).read().decode("utf-8", "replace")
        socid = re.search(r"socid=(\d+)", card_html)
        for name, path, wanted in (("proposal", f"/comm/propal/card.php?id={state['planned_propal']}&action=presend&mode=init", ["Angebot · Sie", "Angebot · Du"]),
                                   ("third party", f"/societe/card.php?socid={socid.group(1) if socid else 0}&action=presend&mode=init",
                                    ["Nachricht · Sie", "Nachricht · Du", "Unterlagen zusenden · Sie", "Unterlagen zusenden · Du", "Unterschriebene Unterlage · Sie", "Unterschriebene Unterlage · Du"])):
            labels = [label for label in template_options(path) if label]
            ok = (all(label in labels for label in wanted) and not any(label in ("Sie", "Du") for label in labels)
                  and len(labels) == len(set(labels)))
            checks.append({"page": f"mail form of the {name}: template labels readable and unique", "ok": ok, "missing": labels})
        card = f"/comm/propal/card.php?id={state['planned_propal']}"
        look("propal-card", card, ["Automatischer Versand geplant um", "ittabpdf_cancel"])
        # Press "Abbrechen" like a person would; afterwards the banner is gone.
        found = re.search(r'href="([^"]*action=ittabpdf_cancel)"', (STATE / "ui-propal-card.html").read_text(encoding="utf-8"))
        if found:
            opener.open(f"{URL}{found.group(1).replace('&amp;', '&')}", timeout=60).read()
            html = opener.open(f"{URL}{card}", timeout=60).read().decode("utf-8", "replace")
            checks.append({"page": "propal-card-after-cancel", "ok": "ittabpdf-autosend" not in html, "missing": []})
    print(json.dumps(checks, indent=2, ensure_ascii=False))
    if not all(check["ok"] for check in checks):
        raise SystemExit("ui check failed")
    print(f"{len(checks)} page checks passed")


def tickets() -> None:
    """The module's own mails for a new ticket (tests/ticket_confirm.php), checked in Mailpit.

    The customer gets the confirmation by Du or Sie without the ticket text
    (it may carry internal notes), the owner the German notice with the full
    text, and Dolibarr's built-in mails do not go out as well. Saved as
    ticket-*.html next to the other e-mails.
    """
    urllib.request.urlopen(urllib.request.Request(f"{MAILPIT_URL}/api/v1/messages", method="DELETE"), timeout=30)
    php("enable", script="ticket_confirm.php")
    created = php("run", script="ticket_confirm.php")
    time.sleep(2)
    messages = [mailpit(f"message/{item['ID']}") for item in
                sorted(mailpit("messages?limit=200").get("messages", []), key=lambda entry: entry["Created"])]
    for old in MAILS.glob("ticket-*.html"):
        old.unlink()
    MAILS.mkdir(parents=True, exist_ok=True)
    for number, detail in enumerate(messages, 1):
        slug = f"ticket-{number:02d}-" + re.sub(r"[^a-z0-9]+", "-", detail["Subject"].lower()).strip("-")[:70]
        save_mail(MAILS / f"{slug}.html", detail.get("HTML") or "")

    def to(detail: dict) -> set:
        return {entry["Address"] for entry in detail.get("To") or []}

    internal = "intern, nur für den Inhaber"
    checks = []
    expected = {"du": ("max@mustermann.example", "Deine Anfrage", "Liebe Grüße"),
                "sie": ("office@musterfirma.example", "Ihre Anfrage", "Mit freundlichen Grüßen"),
                "website": ("anna@beispiel.example", "Ihre Anfrage", "Mit freundlichen Grüßen")}
    for case, (address, opening, closing) in expected.items():
        ref = created[case]["ref"]
        mine = [detail for detail in messages if address in to(detail)]
        html = re.sub(r"\s+", " ", unescape(mine[0].get("HTML") or "")) if len(mine) == 1 else ""  # mailers fold long lines
        checks.append({"check": f"{case}: one confirmation to {address}",
                       "ok": len(mine) == 1 and mine[0]["Subject"].startswith(f"{opening} {ref}")
                       and closing in html and internal not in html and "\\n" not in html
                       and f"/kundenbereich/anfragen/{created[case]['id']}" in html and "erreich" not in html,
                       "found": [detail["Subject"] for detail in mine]})
        notice = [detail for detail in messages if "inhaber@tabelander.example" in to(detail) and ref in detail["Subject"]]
        checks.append({"check": f"{case}: one owner notice with the full text",
                       "ok": len(notice) == 1 and notice[0]["Subject"].startswith(f"Neue Anfrage {ref}")
                       and internal in unescape(notice[0].get("HTML") or ""),
                       "found": [detail["Subject"] for detail in notice]})
    off = created["off"]["ref"]
    silent = [detail["Subject"] for detail in messages if "still@beispiel.example" in to(detail) or off in detail["Subject"]]
    checks.append({"check": "off: no mail at all", "ok": not silent, "found": silent})
    checks.append({"check": "no other mail (Dolibarr's own texts stay away)", "ok": len(messages) == 6,
                   "found": [detail["Subject"] for detail in messages]})
    print(json.dumps({"tickets": created, "checks": checks}, indent=2, ensure_ascii=False))
    print(f"{len(messages)} ticket messages -> {shown(MAILS)}")
    if not all(check["ok"] for check in checks):
        raise SystemExit("ticket check failed")


class FormFields(HTMLParser):
    """The named fields of one form (by id or class) as a browser would post them."""

    def __init__(self, marker: str) -> None:
        super().__init__(convert_charrefs=True)
        self.marker, self.depth, self.fields = marker, 0, []
        self.textarea: str | None = None
        self.select: str | None = None
        self.multiple, self.chosen = False, False
        self.first: str | None = None

    def handle_starttag(self, tag: str, attrs: list) -> None:
        attr = {key: value or "" for key, value in attrs}
        if tag == "form":
            if self.depth or self.marker in (attr.get("id", ""), *attr.get("class", "").split()):
                self.depth += 1
            return
        if not self.depth:
            return
        name = attr.get("name", "")
        if tag == "input" and name:
            kind = attr.get("type", "text").lower()
            if kind in ("hidden", "text", "email") or (kind in ("checkbox", "radio") and "checked" in attr):
                self.fields.append((name, attr.get("value", "")))
        elif tag == "textarea" and name:
            self.textarea, self.text = name, ""
        elif tag == "select" and name:
            self.select, self.multiple, self.first, self.chosen = name, "multiple" in attr, None, False
        elif tag == "option" and self.select:
            if self.first is None:
                self.first = attr.get("value", "")
            if "selected" in attr:
                self.fields.append((self.select, attr.get("value", "")))
                self.chosen = True

    def handle_endtag(self, tag: str) -> None:
        if tag == "form" and self.depth:
            self.depth -= 1
        elif tag == "textarea" and self.textarea:
            self.fields.append((self.textarea, self.text))
            self.textarea = None
        elif tag == "select" and self.select:
            # A single select without a selected option posts its first one.
            if not self.multiple and not self.chosen and self.first is not None:
                self.fields.append((self.select, self.first))
            self.select = None

    def handle_data(self, data: str) -> None:
        if self.textarea:
            self.text += data


def form_fields(html: str, marker: str) -> list:
    parser = FormFields(marker)
    parser.feed(html)
    return parser.fields


def browser() -> urllib.request.OpenerDirector:
    """A logged-in session of the local test administrator."""
    login = json.loads(LOGIN.read_text(encoding="utf-8"))
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    page = opener.open(f"{URL}/index.php", timeout=30).read().decode("utf-8", "replace")
    token = re.search(r'name="token" value="([^"]+)"', page).group(1)
    form = urllib.parse.urlencode({"token": token, "actionlogin": "login", "loginfunction": "loginfunction",
                                   "username": login["login"], "password": login["password"]}).encode()
    opener.open(f"{URL}/index.php?mainmenu=home", data=form, timeout=30).read()
    return opener


def unterlagen() -> None:
    """Company documents: articles -> PDFs (tests/unterlagen.php), then the pages a person uses.

    The article card shows where its PDF is and writes it again on "PDF
    erzeugen"; the proposal's mail form offers the Unterlagen, adds the
    defaults for companies and private persons and sends the chosen ones
    (checked in Mailpit); the ticket message gets them from the box above it;
    every form passes Dolibarr's WAF. Example PDFs go to beispiele/.
    """
    apikey = php("enable", script="unterlagen.php")["apikey"]
    result = php("run", script="unterlagen.php")
    checks = [dict(entry, page="php") for entry in result["checks"]]
    EXAMPLES.mkdir(parents=True, exist_ok=True)
    for name in ("unterlage-nutzungsbedingungen.pdf", "unterlage-widerruf.pdf", "unterlage-checkliste-uebergabe.pdf", "angebot-mit-agb.pdf"):
        docker("cp", f"{WEB}:/tmp/ittpdf-out/{name}", str(EXAMPLES / name))
    opener = browser()

    def get(path: str) -> str:
        return opener.open(f"{URL}{path}", timeout=60).read().decode("utf-8", "replace")

    def post(path: str, fields: list) -> tuple:
        try:
            answer = opener.open(f"{URL}{path}", data=urllib.parse.urlencode(fields).encode(), timeout=120)
            return answer.status, answer.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as error:
            return error.code, ""

    def attached(html: str) -> list:
        return re.findall(r'<div id="attachfile_\d+">.*?(?:</span>|>)\s*([^<>]+?\.pdf)', html)

    def check(name: str, ok: bool, detail: str = "") -> None:
        checks.append({"page": "web", "check": name, "ok": bool(ok), "detail": detail})

    # The knowledge article that was taken over points to the module.
    html = get(f"/knowledgemanagement/knowledgerecord_card.php?id={result['article']}")
    check("taken-over article points to the document in the module", "ittabpdf-unterlage" in html and "unterlage_card.php?id=" in html)

    # List and card: create, release with a note, preview, versions.
    base = "/custom/ittabelanderpdf"
    html = get(f"{base}/unterlagen_list.php")
    check("list shows the documents with version and state", "Nutzungsbedingungen" in html and "datenschutz.pdf" in html and "v3" in html)
    html = get(f"{base}/unterlage_card.php?action=create")
    token = re.search(r'name="token" value="([^"]+)"', html).group(1)
    status, html = post(f"{base}/unterlage_card.php", [("token", token), ("action", "add"), ("title", "Preisaushang Werkstatt"), ("slug", ""),
                                                      ("kind", "internal"), ("text", "<h2>Preise</h2><p>Diagnose 29 €.</p><ul><li>Express</li></ul>"), ("position", "5")])
    check("new document from the card (WAF passes)", status == 200 and "Preisaushang Werkstatt" in html and "preisaushang-werkstatt" in html, str(status))
    found = re.search(r"[?&]id=(\d+)&(?:amp;)?action=preview", html)
    if found:
        doc_id = found.group(1)
        page = get(f"{base}/unterlage_card.php?id={doc_id}")
        token = re.search(r'name="token" value="([^"]+)"', page).group(1)
        page = get(f"{base}/unterlage_card.php?id={doc_id}&action=askrelease&token={token}")
        token = re.search(r'name="token" value="([^"]+)"', page).group(1)
        html = get(f"{base}/unterlage_card.php?id={doc_id}&action=confirm_release&confirm=yes&note=Erste%20Fassung&token={token}")
        check("release from the card writes version 1 and the PDF", "v1" in html and "Erste Fassung" in html)
        token = re.search(r'name="token" value="([^"]+)"', html).group(1)
        with opener.open(f"{URL}{base}/unterlage_card.php?id={doc_id}&action=preview&token={token}", timeout=60) as answer:
            check("preview of the draft is a PDF", answer.read(4) == b"%PDF")
        # Delete (#206): confirmation dialog, then gone from the list.
        page = get(f"{base}/unterlage_card.php?id={doc_id}")
        token = re.search(r'name="token" value="([^"]+)"', page).group(1)
        page = get(f"{base}/unterlage_card.php?id={doc_id}&action=askdelete&token={token}")
        check("delete asks first", "action=askdelete" in get(f"{base}/unterlage_card.php?id={doc_id}") and "confirm_delete" in page)
        token = re.search(r'name="token" value="([^"]+)"', page).group(1)
        get(f"{base}/unterlage_card.php?id={doc_id}&action=confirm_delete&confirm=yes&token={token}")
        check("a document without customer is deleted from the card", "Preisaushang Werkstatt" not in get(f"{base}/unterlagen_list.php"))
    else:
        check("release from the card writes version 1 and the PDF", False, "no document id")

    # The module's REST API for the website: public legal texts, HTML and PDF.
    def api(path: str) -> tuple:
        request = urllib.request.Request(f"{URL}/api/index.php/ittabelanderpdf/{path}", headers={"DOLAPIKEY": apikey, "Accept": "application/json"})
        try:
            with urllib.request.urlopen(request, timeout=60) as answer:
                return answer.status, json.loads(answer.read().decode("utf-8"))
        except urllib.error.HTTPError as error:
            return error.code, {}
    status, listed = api("unterlagen")
    slugs = sorted(entry.get("slug") for entry in listed) if isinstance(listed, list) else []
    check("API lists the public legal texts only", status == 200 and "datenschutz" in slugs and "nutzungsbedingungen" in slugs
          and "checkliste-uebergabe" not in slugs and "avv-vorlage" not in slugs, f"{status} {slugs}")
    status, one = api("unterlagen/datenschutz")
    check("API gives the HTML of the released version", status == 200 and "IT-Tabelander" in one.get("html", "") and one.get("version") == 1, str(status))
    status, pdf = api("unterlagen/datenschutz/pdf")
    import base64
    check("API gives the PDF", status == 200 and base64.b64decode(pdf.get("content", "")).startswith(b"%PDF"), str(status))
    status, _ = api("unterlagen/checkliste-uebergabe")
    check("API hides internal documents", status == 404, str(status))

    # scripts/import_unterlagen.py of the repository brings docs/unterlagen as drafts into the module.
    script = ROOT.parents[1] / "scripts" / "import_unterlagen.py"
    folder = ROOT.parents[1] / "docs" / "unterlagen"
    if script.exists() and folder.exists():
        env = {**os.environ, "DOLIBARR_URL": URL, "DOLIBARR_API_KEY": apikey, "PYTHONIOENCODING": "utf-8"}
        first = subprocess.run([sys.executable, str(script), "--ordner", str(folder)], env=env, capture_output=True, text=True,
                               encoding="utf-8", errors="replace")
        second = subprocess.run([sys.executable, str(script), "--ordner", str(folder)], env=env, capture_output=True, text=True,
                                encoding="utf-8", errors="replace")
        check("import script writes the drafts into the module, a second run changes nothing",
              first.returncode == 0 and "widerruf:" in first.stdout and second.returncode == 0
              and "anlegen" not in second.stdout and "aktualisieren" not in second.stdout and "unverändert" in second.stdout,
              (second.stdout + second.stderr)[-300:])
    with opener.open(f"{URL}/document.php?modulepart=ecm&file=IT-Tabelander/Unterlagen/nutzungsbedingungen.pdf", timeout=60) as answer:
        check("PDF downloads from Documents", answer.status == 200 and answer.read(4) == b"%PDF")

    # Mail form of a proposal to a company: choice, default, chosen file, sent.
    urllib.request.urlopen(urllib.request.Request(f"{MAILPIT_URL}/api/v1/messages", method="DELETE"), timeout=30)
    path = f"/comm/propal/card.php?id={result['propal_firm']}"
    html = get(f"{path}&action=presend&mode=init")
    check("mail form offers the Unterlagen", 'name="ittabpdf_unterlagen[]"' in html and "Nutzungsbedingungen" in html)
    check("company default agb-unternehmer.pdf is attached", "agb-unternehmer.pdf" in attached(html), str(attached(html)))
    fields = [entry for entry in form_fields(html, "mailform") if entry[0] != "ittabpdf_unterlagen[]"]
    status, html = post(path, fields + [("addfile", "Beilegen"), ("ittabpdf_unterlagen[]", "nutzungsbedingungen.pdf")])
    names = attached(html)
    check("chosen Unterlage is added (WAF passes)", status == 200 and "nutzungsbedingungen.pdf" in names and "agb-unternehmer.pdf" in names, f"{status} {names}")
    # The local administrator has no e-mail address: send as the company.
    fields = [entry for entry in form_fields(html, "mailform") if entry[0] not in ("ittabpdf_unterlagen[]", "sendto", "fromtype")]
    status, html = post(path, fields + [("sendto", "office@musterfirma.example"), ("fromtype", "company"), ("sendmail", "Senden")])
    time.sleep(2)
    sent = [mailpit(f"message/{item['ID']}") for item in mailpit("messages?limit=50").get("messages", [])]
    files = sorted(entry["FileName"] for detail in sent for entry in detail.get("Attachments") or [])
    check("mail goes out with the proposal and both Unterlagen", status == 200 and len(sent) == 1
          and {"agb-unternehmer.pdf", "nutzungsbedingungen.pdf"} <= set(files) and len(files) == 3,
          f"{status} {files}")

    # Private person: the B2C defaults.
    html = get(f"/comm/propal/card.php?id={result['propal_private']}&action=presend&mode=init")
    check("private default nutzungsbedingungen.pdf + widerruf.pdf", {"nutzungsbedingungen.pdf", "widerruf.pdf"} <= set(attached(html))
          and "agb-unternehmer.pdf" not in attached(html), str(attached(html)))

    # Ticket message: the box above the form.
    ticket = f"/ticket/card.php?track_id={result['ticket']}"
    html = get(f"{ticket}&action=presend_addmessage&mode=init")
    check("ticket message offers the Unterlagen", 'value="ittabpdf_attach"' in html)
    status, html = post(ticket, form_fields(html, "ittabpdf-unterlagen") + [("ittabpdf_unterlagen[]", "widerruf.pdf")])
    check("ticket message gets widerruf.pdf (WAF passes)", status == 200 and "widerruf.pdf" in attached(html), f"{status} {attached(html)}")

    # Setup: the section, saving it, writing all again.
    setup = "/custom/ittabelanderpdf/admin/setup.php"
    html = get(setup)
    check("setup lists the Unterlagen", 'name="ITTABPDF_UNTERLAGEN_CATEGORIES[]"' in html and "checkliste-uebergabe.pdf" in html)
    token = re.search(r'name="token" value="([^"]+)"', html).group(1)
    status, html = post(setup, [("token", token), ("action", "save_unterlagen"), ("ITTABPDF_UNTERLAGEN_DIR", "IT-Tabelander/Unterlagen"),
                                ("ITTABPDF_UNTERLAGEN_AUTO", "1"), ("ITTABPDF_DOCS_PROPAL_SEND_B2B[]", "agb-unternehmer.pdf"),
                                ("ITTABPDF_DOCS_PROPAL_SEND_B2C[]", "nutzungsbedingungen.pdf"), ("ITTABPDF_DOCS_PROPAL_SEND_B2C[]", "widerruf.pdf")]
                         + [("ITTABPDF_UNTERLAGEN_CATEGORIES[]", value) for value in re.findall(
                             r'<option value="(\d+)"[^>]*selected', html.split('ITTABPDF_UNTERLAGEN_CATEGORIES', 1)[1].split("</select>", 1)[0])])
    check("setup saves (WAF passes) and keeps the categories", status == 200 and "nutzungsbedingungen.pdf" in html and "Rechtstexte" in html, str(status))
    token = re.search(r'name="token" value="([^"]+)"', html).group(1)
    status, html = post(setup, [("token", token), ("action", "regenerate_unterlagen")])
    check("write all again", status == 200 and "</html>" in html, str(status))

    print(json.dumps(checks, indent=2, ensure_ascii=False))
    failed = [entry for entry in checks if not entry["ok"]]
    if failed:
        raise SystemExit(f"unterlagen check failed: {', '.join(entry['check'] for entry in failed)}")
    print(f"{len(checks)} Unterlagen checks passed")


def qs() -> None:
    """Workshop: QS checklists (tests/qs.php), then the phone page, its autosave, setup, rights and the intake slip.

    The way a technician goes on a phone: customer -> new intervention ->
    kind of job -> tick points (each saved through ajax/qs.php) -> close,
    refused while required points are open, then the test report. The
    workshop setup adds a kind of job and a point; a user without the QS
    right is turned away; the ticket card writes the intake slip. Every form
    passes Dolibarr's WAF. Example PDFs go to beispiele/.
    """
    php("enable", script="qs.php")
    result = php("run", script="qs.php")
    checks = [dict(entry, page="php") for entry in result["checks"]]
    EXAMPLES.mkdir(parents=True, exist_ok=True)
    for name in ("pruefprotokoll-1.pdf", "arbeitsbericht-mit-pruefprotokoll.pdf", "geraeteannahme-1.pdf", "geraeteannahme-2-leer.pdf"):
        docker("cp", f"{WEB}:/tmp/ittpdf-out/{name}", str(EXAMPLES / name))
    opener = browser()
    base = "/custom/ittabelanderpdf"

    def get(path: str) -> tuple:
        try:
            answer = opener.open(f"{URL}{path}", timeout=60)
            return answer.status, answer.read().decode("utf-8", "replace"), answer.geturl()
        except urllib.error.HTTPError as error:
            return error.code, error.read().decode("utf-8", "replace"), ""

    def post(path: str, fields: list) -> tuple:
        try:
            answer = opener.open(f"{URL}{path}", data=urllib.parse.urlencode(fields).encode(), timeout=120)
            return answer.status, answer.read().decode("utf-8", "replace"), answer.geturl()
        except urllib.error.HTTPError as error:
            return error.code, error.read().decode("utf-8", "replace"), ""

    def token(html: str) -> str:
        return re.search(r'name="token" value="([^"]+)"', html).group(1)

    def check(name: str, ok: bool, detail: str = "") -> None:
        checks.append({"page": "web", "check": name, "ok": bool(ok), "detail": detail})

    # The way on the phone: customer, new intervention, kind of job.
    status, html, _ = get(f"{base}/qs.php")
    check("start page asks for the customer", status == 200 and 'name="socid"' in html and "qs.css" in html and "qs.js" in html)
    status, html, _ = get(f"{base}/qs.php?socid={result['socid']}")
    check("customer page lists open interventions", status == 200 and "create_fichinter" in html)
    status, html, url = post(f"{base}/qs.php?socid={result['socid']}", [("token", token(html)), ("action", "create_fichinter"),
                                                                       ("description", "Vor Ort: Drucker und WLAN")])
    created = re.search(r"fichinter=(\d+)", url)
    check("new intervention from the phone (WAF passes)", status == 200 and bool(created) and "ittabqs-kind" in html, url)
    kinds = re.findall(r'name="type" value="(\d+)"', html)
    status, html, url = post(f"{base}/qs.php?fichinter={created.group(1) if created else 0}", [("token", token(html)), ("action", "start"), ("type", kinds[-1] if kinds else "0")])
    check("kind of job starts a QS", status == 200 and "id=" in url and 'ittabqs-list' in html, url)

    # Autosave on the open PC build run: tick, value, text, note.
    status, html, _ = get(f"{base}/qs.php?id={result['open_run']}")
    form = re.search(r'data-endpoint="([^"]+)" data-token="([^"]+)"', html)
    items = re.findall(r'<tr class="oddeven ittabqs-item[^"]*" data-id="(\d+)" data-kind="(\w+)" data-required="(\d)"', html)
    check("checklist shows every point", status == 200 and bool(form) and len(items) >= 10 and "ittabqs-check" in html and "ittabqs-status" in html,
          f"{len(items)} points")
    saved = []
    for item, kind, required in items:
        value = {"value": "68", "text": "MB 2309XYZ, GPU 77AB"}.get(kind, "")
        state, answer, _ = post(unescape(form.group(1)).replace(URL, ""), [("action", "saveitem"), ("token", unescape(form.group(2))),
                                                                           ("run", str(result["open_run"])), ("item", item),
                                                                           ("checked", "1" if kind == "check" else "0"), ("value", value),
                                                                           ("note", "Lüfterkurve leise" if kind == "check" and not saved else "")])
        saved.append(state == 200 and json.loads(answer or "{}").get("ok") is True)
    last = json.loads(answer or "{}")
    check("every point saves through ajax/qs.php", saved and all(saved) and last.get("counts", {}).get("required_open") == 0, json.dumps(last)[:200])
    state, answer, _ = post(unescape(form.group(1)).replace(URL, ""), [("action", "saveitem"), ("token", "falsch"), ("run", str(result["open_run"])),
                                                                       ("item", items[0][0]), ("checked", "0")])
    check("autosave without the token is refused", state != 200 or json.loads(answer or "{}").get("ok") is not True, str(state))
    status, html, _ = get(f"{base}/qs.php?id={result['open_run']}")
    status, html, _ = post(f"{base}/qs.php?id={result['open_run']}", [("token", token(html)), ("action", "close"), ("note", "Alles geprüft.")])
    check("close writes the test report and goes on to signing", status == 200 and 'id="ittabsig"' in html and "pruefprotokoll" in html)
    link = re.search(r'href="([^"]*document\.php\?modulepart=ficheinter[^"]*pruefprotokoll[^"]*)"', html)
    if link:
        with opener.open(URL + unescape(link.group(1)).replace(URL, ""), timeout=60) as answer:
            check("test report downloads", answer.status == 200 and answer.read(4) == b"%PDF")
    else:
        check("test report downloads", False, "no link")

    # Required points: a fresh QS cannot be closed and marks what is missing.
    status, html, url = get(f"{base}/qs.php?fichinter={result['fichinter']}")
    status, html, url = post(f"{base}/qs.php?fichinter={result['fichinter']}", [("token", token(html)), ("action", "start"), ("type", kinds[0] if kinds else "0")])
    run = re.search(r"id=(\d+)", url)
    status, html, url = post(f"{base}/qs.php?id={run.group(1) if run else 0}", [("token", token(html)), ("action", "close"), ("note", "")])
    check("close with open required points is refused and marks them", status == 200 and "missing=1" in url and "is-missing" in html, url)

    # Cards: QS tab on the intervention and the third party, intake slip on the ticket.
    status, html, _ = get(f"/fichinter/card.php?id={result['fichinter']}")
    check("intervention card has the QS tab", status == 200 and "ittabelanderpdf/qs.php?fichinter=" in html)
    status, html, _ = get(f"/societe/card.php?socid={result['socid']}")
    check("third party card has the QS tab", status == 200 and "ittabelanderpdf/qs.php?socid=" in html)
    status, html, _ = get(f"/ticket/card.php?track_id={result['ticket']}")
    button = re.search(r'href="([^"]*action=ittabpdf_intake[^"]*)"', html)
    check("ticket card offers the intake slip", status == 200 and bool(button))
    if button:
        status, html, _ = get(unescape(button.group(1)).replace(URL, ""))
        check("intake slip is written", status == 200 and "geraeteannahme.pdf" in html)

    # Workshop setup: a new kind of job and a new point, without code.
    status, html, _ = get(f"{base}/admin/werkstatt.php")
    check("workshop setup lists the kinds of job", status == 200 and "Controller-Umbau" in html and "ITTABPDF_INTAKE_NOTICES" in html)
    status, html, _ = post(f"{base}/admin/werkstatt.php", [("token", token(html)), ("action", "save_types"), ("label_new", "Netzwerk vor Ort"),
                                                           ("code_new", "NETZWERK"), ("position_new", "200")])
    check("new kind of job is saved (WAF passes)", status == 200 and "Netzwerk vor Ort" in html, str(status))
    type_id = re.findall(r"werkstatt\.php\?type=(\d+)", html)
    if type_id:
        status, html, _ = get(f"{base}/admin/werkstatt.php?type={type_id[-1]}")
        status, html, _ = post(f"{base}/admin/werkstatt.php?type={type_id[-1]}", [("token", token(html)), ("action", "save_items"), ("label_new", "WLAN-Durchsatz"),
                                                                                  ("kind_new", "value"), ("unit_new", "Mbit/s"), ("required_new", "1"), ("position_new", "10")])
        check("new point with unit is saved", status == 200 and "WLAN-Durchsatz" in html and "Mbit/s" in html, str(status))
    else:
        check("new point with unit is saved", False, "no type link")

    # A user without the QS right is turned away from the page and the autosave.
    other = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    page = other.open(f"{URL}/index.php", timeout=30).read().decode("utf-8", "replace")
    other.open(f"{URL}/index.php?mainmenu=home", data=urllib.parse.urlencode({
        "token": token(page), "actionlogin": "login", "loginfunction": "loginfunction",
        "username": result["plain_login"], "password": result["plain_word"]}).encode(), timeout=30).read()
    try:
        denied = other.open(f"{URL}{base}/qs.php", timeout=30)
        denied_status, denied_html = denied.status, denied.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as error:
        denied_status, denied_html = error.code, ""
    check("user without the QS right is refused", denied_status == 403 or ("ittabqs" not in denied_html and "socid" not in denied_html), str(denied_status))

    print(json.dumps(checks, indent=2, ensure_ascii=False))
    failed = [entry for entry in checks if not entry["ok"]]
    if failed:
        raise SystemExit(f"qs check failed: {', '.join(entry['check'] for entry in failed)}")
    print(f"{len(checks)} QS checks passed")


def sign() -> None:
    """Signatures on the device and sending (tests/sign.php), then the signing page in the browser.

    The page shows a pad per signer; a signature goes through ajax/sign.php as
    base64 without "data:" and "=" (the WAF lets it pass), lands in the PDF,
    and the send form mails the signed report to the address shown. Example
    PDFs go to beispiele/.
    """
    urllib.request.urlopen(urllib.request.Request(f"{MAILPIT_URL}/api/v1/messages", method="DELETE"), timeout=30)
    php("enable", script="sign.php")
    result = php("run", script="sign.php")
    checks = [dict(entry, page="php") for entry in result["checks"]]
    time.sleep(2)
    sent = [mailpit(f"message/{item['ID']}") for item in mailpit("messages?limit=50").get("messages", [])]
    for subject, attachment in (("Prüfprotokoll", "-pruefprotokoll-"), ("Geräteannahme", "-geraeteannahme.pdf")):
        mail = [detail for detail in sent if detail["Subject"].startswith(subject)]
        files = [entry["FileName"] for detail in mail for entry in detail.get("Attachments") or []]
        bcc = [entry["Address"] for detail in mail for entry in detail.get("Bcc") or []]
        checks.append({"page": "mailpit", "check": f"{subject}: one mail with the PDF and BCC", "ok": len(mail) == 1 and any(attachment in name for name in files) and bool(bcc),
                       "detail": f"{[detail['Subject'] for detail in mail]} {files} {bcc}"})
        if mail:
            MAILS.mkdir(parents=True, exist_ok=True)
            (MAILS / f"sign-{subject.lower().replace('ü', 'ue').replace('ä', 'ae')}.html").write_text(mail[0].get("HTML") or "", encoding="utf-8")
    EXAMPLES.mkdir(parents=True, exist_ok=True)
    for name in ("pruefprotokoll-unterschrieben.pdf", "geraeteannahme-unterschrieben.pdf"):
        docker("cp", f"{WEB}:/tmp/ittpdf-out/{name}", str(EXAMPLES / name))

    opener = browser()

    def get(path: str) -> tuple:
        try:
            answer = opener.open(f"{URL}{path}", timeout=60)
            return answer.status, answer.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as error:
            return error.code, ""

    def post(path: str, fields: list) -> tuple:
        try:
            answer = opener.open(f"{URL}{path}", data=urllib.parse.urlencode(fields).encode(), timeout=120)
            return answer.status, answer.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as error:
            return error.code, ""

    def check(name: str, ok: bool, detail: str = "") -> None:
        checks.append({"page": "web", "check": name, "ok": bool(ok), "detail": detail})

    base = "/custom/ittabelanderpdf"
    status, html = get(f"{base}/sign.php?kind=intake&id={result['ticket']}")
    check("signing page shows both signatures of the intake slip", status == 200 and html.count("ittabsig-card is-signed") == 2 and "sign.js" in html)
    status, html = get(f"{base}/sign.php?kind=qs&id={result['run']}")
    root = re.search(r'data-endpoint="([^"]+)" data-token="([^"]+)"', html)
    check("signing page offers a pad per signer", status == 200 and bool(root) and html.count("<canvas") == 2 and "disabled" in html)
    if root:
        endpoint, token = unescape(root.group(1)).replace(URL, ""), unescape(root.group(2))
        for role, name in (("technician", "Fabian Tabelander"), ("customer", "Maria Muster")):
            status, answer = post(endpoint, [("action", "sign"), ("token", token), ("kind", "qs"), ("id", str(result["run"])), ("role", role),
                                              ("name", name), ("png", result["png"])])
            check(f"{role} signs through ajax/sign.php (WAF passes)", status == 200 and json.loads(answer or "{}").get("ok") is True, f"{status} {answer[:120]}")
        status, answer = post(endpoint, [("action", "sign"), ("token", token), ("kind", "qs"), ("id", str(result["run"])), ("role", "customer"),
                                          ("name", "X"), ("png", "data:image/png;base64," + result["png"])])
        check("a data: URL does not get through", status != 200, str(status))
    status, html = get(f"{base}/sign.php?kind=qs&id={result['run']}")
    form = re.search(r'name="token" value="([^"]+)"><input type="hidden" name="action" value="send">', html)
    check("send form unlocks with every signature", status == 200 and html.count("ittabsig-card is-signed") == 2 and bool(form) and 'name="sendto"' in html)
    before = len(mailpit("messages?limit=50").get("messages", []))
    status, html = post(f"{base}/sign.php?kind=qs&id={result['run']}", [("token", form.group(1) if form else ""), ("action", "send"),
                                                                       ("sendto", "Maria Muster <office@musterfirma.example>")])
    time.sleep(2)
    after = len(mailpit("messages?limit=50").get("messages", []))
    check("send goes to the confirmed address (WAF passes)", status == 200 and after == before + 1 and "ittabsig-sent" in html, f"{status} {before}->{after}")

    print(json.dumps(checks, indent=2, ensure_ascii=False))
    failed = [entry for entry in checks if not entry["ok"]]
    if failed:
        raise SystemExit(f"sign check failed: {', '.join(entry['check'] for entry in failed)}")
    print(f"{len(checks)} signature checks passed")


def multipart(fields: list, files: list) -> tuple:
    """A multipart/form-data body (fields, then files as (name, filename, bytes, type))."""
    boundary = "----ittabpdf" + secrets.token_hex(8)
    body = b""
    for name, value in fields:
        body += (f"--{boundary}\r\nContent-Disposition: form-data; name=\"{name}\"\r\n\r\n{value}\r\n").encode()
    for name, filename, data, kind in files:
        body += (f"--{boundary}\r\nContent-Disposition: form-data; name=\"{name}\"; filename=\"{filename}\"\r\n"
                 f"Content-Type: {kind}\r\n\r\n").encode() + data + b"\r\n"
    return body + f"--{boundary}--\r\n".encode(), f"multipart/form-data; boundary={boundary}"


def docs() -> None:
    """Company documents per customer (tests/docs.php), then the tab, the cards, the widget and the rules page.

    Rules decide who needs what; e-mail, proposal acceptance, signature on the
    device, upload and a tick by hand mark it; cards and the start page show
    what is missing. Every form passes Dolibarr's WAF.
    """
    php("enable", script="docs.php")
    result = php("run", script="docs.php")
    checks = [dict(entry, page="php") for entry in result["checks"]]
    EXAMPLES.mkdir(parents=True, exist_ok=True)
    docker("cp", f"{WEB}:/tmp/ittpdf-out/avv-unterschrieben.pdf", str(EXAMPLES / "avv-unterschrieben.pdf"))
    opener = browser()

    def get(path: str) -> tuple:
        try:
            answer = opener.open(f"{URL}{path}", timeout=60)
            return answer.status, answer.read().decode("utf-8", "replace"), answer.geturl()
        except urllib.error.HTTPError as error:
            return error.code, "", ""

    def post(path: str, fields: list, files: list | None = None) -> tuple:
        if files is not None:
            body, kind = multipart(fields, files)
            request = urllib.request.Request(f"{URL}{path}", data=body, headers={"Content-Type": kind})
        else:
            request = urllib.request.Request(f"{URL}{path}", data=urllib.parse.urlencode(fields).encode())
        try:
            answer = opener.open(request, timeout=120)
            return answer.status, answer.read().decode("utf-8", "replace"), answer.geturl()
        except urllib.error.HTTPError as error:
            return error.code, "", ""

    def token(html: str) -> str:
        found = re.search(r'name="token" value="([^"]+)"', html)
        if found:
            return found.group(1)
        # The tab shows its forms only on demand (?action=checkform…).
        page = get(f"{base}/docs.php?socid={result['firm']}&action=checkform&rule={result['rule_receipt']}")[1]
        return re.search(r'name="token" value="([^"]+)"', page).group(1)

    def check(name: str, ok: bool, detail: str = "") -> None:
        checks.append({"page": "web", "check": name, "ok": bool(ok), "detail": detail})

    base = "/custom/ittabelanderpdf"
    tab = f"{base}/docs.php?socid={result['firm']}"
    status, html, _ = get(tab)
    check("tab lists the documents with their state", status == 200 and "state-done" in html and "state-missing" in html and "ittabdocs-summary" in html)
    status, html, _ = post(tab, [("token", token(html)), ("action", "check"), ("rule", str(result["rule_receipt"])), ("date", "2026-11-20"),
                                 ("note", "Ausgedruckt übergeben")])
    check("tick by hand with date and note (WAF passes)", status == 200 and "Abgehakt am 20.11.2026" in html and "Ausgedruckt" in html and f'id="rule-{result["rule_receipt"]}"' in html)
    status, html, _ = post(tab, [("token", token(html)), ("action", "upload"), ("rule", str(result["rule_consent"])), ("note", "")],
                           [("docfile", "scan.pdf", b"%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n", "application/pdf")])
    check("upload of a signed scan ticks it", status == 200 and "fernwartung-einverstaendnis-unterschrieben-" in html, str(status))
    status, html, _ = post(tab, [("token", token(html)), ("action", "upload"), ("rule", str(result["rule_consent"]))],
                           [("docfile", "boese.php", b"<?php echo 1;", "text/plain")])
    check("upload of something else is refused", status == 200 and "PDF-, JPG- oder PNG-Datei" in html, str(status))
    status, html, url = post(tab, [("token", token(html)), ("action", "startsign"), ("rule", str(result["rule_receipt"]))])
    check("sign on the device opens the signing page for the customer only", status == 200 and "kind=doc" in url and html.count("<canvas") == 1, url)
    status, html, _ = get(f"/societe/card.php?socid={result['firm']}&action=presend&mode=init&ittabpdf_preselect=agb-unternehmer.pdf")
    check("send from the tab preselects the document", status == 200 and re.search(r'attachfile_\d+">.*?agb-unternehmer\.pdf', html, re.S) is not None)
    status, html, _ = get(f"/societe/card.php?socid={result['firm']}")
    check("customer card shows what is missing", status == 200 and "ittabpdf-docs-missing" in html and "docs.php?socid=" in html)
    status, html, _ = get(f"/comm/propal/card.php?id={result['propal']}")
    check("proposal card shows it too", status == 200 and "ittabpdf-docs-missing" in html)
    status, html, _ = get(f"/contrat/card.php?id={result['contract']}")
    check("contract card shows it too", status == 200 and "ittabpdf-docs-missing" in html)
    status, html, _ = get("/index.php?mainmenu=home")
    check("start page widget Offen, the old one is gone", status == 200 and "Offen (" in html and "Fehlende Unterlagen (" not in html)
    status, html, _ = get(f"{base}/admin/docrules.php")
    check("rules page lists the rules", status == 200 and "auftragsverarbeitung" in html and "products_" in html)
    status, html, _ = post(f"{base}/admin/docrules.php", [("token", token(html)), ("action", "save_rules"), ("label_new", "Datenblatt erhalten"),
                                                          ("slug_new", "firmendatenblatt"), ("action_new", "handover"), ("customertype_new", ""),
                                                          ("required_new", "1"), ("position_new", "90"), ("ITTABPDF_DOCS_CONTRACT_CHECK", "warn"),
                                                          ("ITTABPDF_DOCS_BANNER", "1")])
    check("new rule without code (WAF passes)", status == 200 and "Datenblatt erhalten" in html, str(status))

    print(json.dumps(checks, indent=2, ensure_ascii=False))
    failed = [entry for entry in checks if not entry["ok"]]
    if failed:
        raise SystemExit(f"docs check failed: {', '.join(entry['check'] for entry in failed)}")
    print(f"{len(checks)} document checks passed")


def gen() -> None:
    """Documents made for one customer (tests/gen.php), then the tab's "Erzeugen" form in the browser.

    A customer template with placeholders and input fields; required fields
    block, every placeholder is replaced, the PDF lands with the customer and
    the contract, and the state goes generated -> sent -> signed. The form is
    prefilled from last time and passes Dolibarr's WAF.
    """
    result = php("run", script="gen.php")
    checks = [dict(entry, page="php") for entry in result["checks"]]
    EXAMPLES.mkdir(parents=True, exist_ok=True)
    for name in ("vereinbarung-erzeugt.pdf", "vereinbarung-unterschrieben.pdf"):
        docker("cp", f"{WEB}:/tmp/ittpdf-out/{name}", str(EXAMPLES / name))
    opener = browser()

    def get(path: str) -> tuple:
        try:
            answer = opener.open(f"{URL}{path}", timeout=60)
            return answer.status, answer.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as error:
            return error.code, ""

    def post(path: str, fields: list) -> tuple:
        try:
            answer = opener.open(f"{URL}{path}", data=urllib.parse.urlencode(fields).encode(), timeout=120)
            return answer.status, answer.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as error:
            return error.code, ""

    def check(name: str, ok: bool, detail: str = "") -> None:
        checks.append({"page": "web", "check": name, "ok": bool(ok), "detail": detail})

    base = "/custom/ittabelanderpdf"
    tab = f"{base}/docs.php?socid={result['firm']}"
    status, html = get(tab)
    check("tab offers Erzeugen for the customer template", status == 200 and f"action=generateform&rule={result['rule']}" in unescape(html))
    status, html = get(f"{tab}&action=generateform&rule={result['rule']}")
    token = re.search(r'name="token" value="([^"]+)"><input type="hidden" name="action" value="generate">', html)
    check("form shows contract, contact and the fields, prefilled from last time", status == 200 and bool(token) and 'name="contract"' in html
          and ">Vertrag<" in unescape(html)
          and 'name="field_ansprech" class="minwidth300" value="Maria Muster"' in html and 'name="field_datenkategorien[]"' in html)
    fields = [("token", token.group(1) if token else ""), ("action", "generate"), ("rule", str(result["rule"])), ("contract", str(result["contract"])),
              ("field_datenkategorien[]", "Kundendaten"), ("field_datenkategorien_more", "Fotos; Gesundheitsdaten")]
    status, html = post(tab, fields + [("field_ansprech", "")])
    check("a missing required field keeps the form with a message", status == 200 and "Bitte ausfüllen" in html and 'value="generate"' in html, str(status))
    token = re.search(r'name="token" value="([^"]+)"', html)
    fields[0] = ("token", token.group(1) if token else "")
    status, html = post(tab, fields + [("field_ansprech", "Maria Muster & Co"), ("field_bemerkung", "Zugang über <VPN>")])
    notes = re.findall(r'jnotify\("([^"]{0,200})', html) + re.findall(r'class="(?:error|warning)[^"]*">([^<]{0,200})', html)
    check("generating through the form (WAF passes)", status == 200 and "erzeugt." in html and "state-generated" in html, f"{status} {notes} {html[:300] if not notes else ''}")
    status, html = get(f"{base}/admin/docrules.php")
    check("settings list the placeholders and the business hours", status == 200 and "__ITTAB_GESCHAEFTSZEITEN__" in html and "__ITTAB_PREIS:&lt;REF&gt;__" in html
          and 'name="ITTABPDF_GESCHAEFTSZEITEN"' in html)

    print(json.dumps(checks, indent=2, ensure_ascii=False))
    failed = [entry for entry in checks if not entry["ok"]]
    if failed:
        raise SystemExit(f"gen check failed: {', '.join(entry['check'] for entry in failed)}")
    print(f"{len(checks)} generate checks passed")


def preise() -> None:
    """The price list from the products (tests/pricelist.php), then its block in the setup.

    Sections per product category, only for sale and above 0 €, units; a
    document with __ITTAB_PREISLISTE__ is written again when a price changes,
    the archive keeps the released version. The setup form passes the WAF.
    """
    result = php("run", script="pricelist.php")
    checks = [dict(entry, page="php") for entry in result["checks"]]
    EXAMPLES.mkdir(parents=True, exist_ok=True)
    for name in ("preisliste", "preisliste-privat", "preisliste-firma"):
        docker("cp", f"{WEB}:/tmp/ittpdf-out/{name}.pdf", str(EXAMPLES / f"{name}.pdf"))
    opener = browser()

    def check(name: str, ok: bool, detail: str = "") -> None:
        checks.append({"page": "web", "check": name, "ok": bool(ok), "detail": detail})

    setup = "/custom/ittabelanderpdf/admin/setup.php"
    html = opener.open(f"{URL}{setup}", timeout=60).read().decode("utf-8", "replace")
    token = re.search(r'name="token" value="([^"]+)"><input type="hidden" name="action" value="save_pricelist">', html)
    check("setup shows the price list block", bool(token) and 'name="ITTABPDF_PRICELIST_CATEGORIES[]"' in html and "refresh_pricelist" in html)
    categories = re.findall(r'<option value="(\d+)"[^>]*>[^<]*PL (?:Reparatur|Hosting)', html)
    fields = [("token", token.group(1) if token else ""), ("action", "save_pricelist"), ("ITTABPDF_PRICELIST_AUTO", "1")]
    fields += [("ITTABPDF_PRICELIST_CATEGORIES[]", value) for value in categories]
    answer = opener.open(f"{URL}{setup}", data=urllib.parse.urlencode(fields).encode(), timeout=120)
    html = answer.read().decode("utf-8", "replace")
    check("saving the price list setup writes the documents (WAF passes)", answer.status == 200 and "mit Preisen neu erzeugt" in html, f"{answer.status} {categories}")

    print(json.dumps(checks, indent=2, ensure_ascii=False))
    failed = [entry for entry in checks if not entry["ok"]]
    if failed:
        raise SystemExit(f"price list check failed: {', '.join(entry['check'] for entry in failed)}")
    print(f"{len(checks)} price list checks passed")


def versand() -> None:
    """Sending company documents (tests/mailsend.php), then every way through the browser and Mailpit.

    The customer's mail form picks "Nachricht" or "Unterlagen zusenden"
    (Sie/Du after the customer), the subject and the list follow the
    attached documents, a template per customer is generated for the
    customer (or the form asks to fill in first and comes back), documents
    not to be sent are never offered, and what goes out has no blank fields.
    Also the documents added by hand from the tab, a contract, a proposal
    and the document card.
    """
    urllib.request.urlopen(urllib.request.Request(f"{MAILPIT_URL}/api/v1/messages", method="DELETE"), timeout=30)
    result = php("run", script="mailsend.php")
    checks = [dict(entry, page="php") for entry in result["checks"]]
    opener = browser()

    def get(path: str) -> tuple:
        try:
            answer = opener.open(f"{URL}{path}", timeout=60)
            return answer.status, answer.read().decode("utf-8", "replace"), answer.geturl()
        except urllib.error.HTTPError as error:
            return error.code, "", ""

    def post(path: str, fields: list) -> tuple:
        try:
            answer = opener.open(f"{URL}{path}", data=urllib.parse.urlencode(fields).encode(), timeout=120)
            return answer.status, answer.read().decode("utf-8", "replace"), answer.geturl()
        except urllib.error.HTTPError as error:
            return error.code, "", ""

    def check(name: str, ok: bool, detail: str = "") -> None:
        checks.append({"page": "web", "check": name, "ok": bool(ok), "detail": detail})

    def attached(html: str) -> list:
        return re.findall(r'<div id="attachfile_\d+">.*?(?:</span>|>)\s*([^<>]+?\.pdf)', html)

    def chosen_template(html: str) -> str:
        found = re.search(r'<select[^>]*id="modelmailselected".*?</select>', html, re.S)
        option = re.search(r'<option[^>]*selected[^>]*>(.*?)</option>', found.group(0), re.S) if found else None
        return unescape(re.sub(r"<[^>]+>", "", option.group(1))).strip() if option else ""

    def subject(html: str) -> str:
        found = re.search(r'name="subject"[^>]*value="([^"]*)"', html) or re.search(r'value="([^"]*)"[^>]*name="subject"', html)
        return unescape(found.group(1)) if found else ""

    def body(html: str) -> str:
        found = re.search(r'<textarea[^>]*name="message"[^>]*>(.*?)</textarea>', html, re.S)
        return unescape(found.group(1)) if found else ""

    def options(html: str, name: str) -> list:
        found = re.search(r'<select[^>]*name="' + re.escape(name) + r'\[\]"[^>]*>(.*?)</select>', html, re.S)
        return re.findall(r'<option value="([^"]*)"', found.group(1)) if found else []

    def fields_of(html: str, drop=()) -> list:
        return [entry for entry in form_fields(html, "mailform")
                if entry[0] not in drop and (not entry[0].startswith("ittabpdf_") or entry[0] in ("ittabpdf_msghash", "ittabpdf_subject"))]

    firm, private = result["firm"], result["private"]
    card = f"/societe/card.php?socid={firm}"
    # 1. The customer's mail form without a template: "Nachricht", Sie or Du, one closing.
    status, html, _ = get(f"{card}&action=presend&mode=init")
    check("company: \"Nachricht · Sie\" is chosen, greeting Sie, one closing", chosen_template(html) == "Nachricht · Sie"
          and "Guten Tag" in body(html) and "Hallo," not in body(html) and body(html).count("Mit freundlichen Grüßen") == 1,
          f"{chosen_template(html)} | {body(html)[:200]}")
    status, html, _ = get(f"/societe/card.php?socid={private}&action=presend&mode=init")
    check("private person (Du): \"Nachricht · Du\" with Hallo", chosen_template(html) == "Nachricht · Du" and "Hallo" in body(html),
          chosen_template(html))
    # 2. From the tab: one document, the template "Unterlagen zusenden", subject with its title.
    status, html, _ = get(f"{card}&action=presend&mode=init&ittabpdf_preselect=agb-unternehmer.pdf")
    check("one document: \"Unterlagen zusenden · Sie\", its title in the subject, listed with what to do",
          chosen_template(html) == "Unterlagen zusenden · Sie" and subject(html).startswith("AGB für Unternehmer von")
          and "AGB für Unternehmer" in body(html) and "bestätigen Sie" in body(html) and "agb-unternehmer.pdf" in attached(html),
          f"{chosen_template(html)} | {subject(html)} | {attached(html)}")
    general, generate = options(html, "ittabpdf_unterlagen"), options(html, "ittabpdf_gen")
    check("the choice: templates per customer apart, nothing blank or internal among the general ones",
          "gen-test-vereinbarung" in generate and "gen-test-vereinbarung.pdf" not in general and "preisliste-intern-test.pdf" not in general
          and "qs-checklisten.pdf" not in general and "agb-unternehmer.pdf" in general, f"{generate} {general}")
    other = next((name for name in general if name != "agb-unternehmer.pdf"), "")
    # 3. A second general document and the template per customer: subject and list follow.
    status, html, _ = post(card, fields_of(html) + [("addfile", "Beilegen"), ("ittabpdf_unterlagen[]", other), ("ittabpdf_gen[]", "gen-test-vereinbarung")])
    names = attached(html)
    made = [name for name in names if name.startswith("gen-test-vereinbarung-")]
    check("several: plural subject, every document listed, the template generated for the customer (WAF passes)",
          status == 200 and subject(html).startswith("Ihre Unterlagen von") and other in names and made
          and "für Sie ausgefüllt" in body(html) and body(html).count("<li") >= 3, f"{status} {subject(html)} {names}")
    # 4. A text changed by hand stays; the form says so.
    fields = [(key, value + "<p>Eigener Satz.</p>" if key == "message" else value) for key, value in fields_of(html)]
    status, edited, _ = post(card, fields + [("addfile", "Beilegen")])
    check("a text changed by hand stays and the form offers to rebuild it", "Eigener Satz." in body(edited) and "ittabpdf_retext" in edited)
    # 5. Sent: Mailpit has subject, list and the attachments; no blank fields in the generated one.
    fields = [entry for entry in fields_of(html, ("sendto", "fromtype"))]
    status, sent_html, _ = post(card, fields + [("sendto", "office@musterfirma.example"), ("fromtype", "company"), ("sendmail", "Senden")])
    time.sleep(2)
    sent = [mailpit(f"message/{item['ID']}") for item in mailpit("messages?limit=50").get("messages", [])]
    mail = sent[0] if len(sent) == 1 else {}
    files = sorted(entry["FileName"] for entry in mail.get("Attachments") or [])
    check("the e-mail goes out with subject, list and every document, one closing", status == 200 and mail.get("Subject", "").startswith("Ihre Unterlagen von")
          and "AGB für Unternehmer" in re.sub(r"\s+", " ", unescape(mail.get("HTML") or "")) and "agb-unternehmer.pdf" in files and any(name.startswith("gen-test-vereinbarung-") for name in files)
          and re.sub(r"\s+", " ", unescape(mail.get("HTML") or "")).count("Mit freundlichen Grüßen") == 1, f"{status} {mail.get('Subject')} {files}")
    blanks = []
    for entry in mail.get("Attachments") or []:
        if entry["FileName"].startswith("gen-test-vereinbarung-"):
            data = urllib.request.urlopen(f"{MAILPIT_URL}/api/v1/message/{mail['ID']}/part/{entry['PartID']}", timeout=30).read()
            target = EXAMPLES / "versand-erzeugt.pdf"
            EXAMPLES.mkdir(parents=True, exist_ok=True)
            target.write_bytes(data)
            text = subprocess.run(["pdftotext", str(target), "-"], capture_output=True, text=True, encoding="utf-8", errors="replace").stdout \
                if shutil.which("pdftotext") else ""
            blanks.append(("____" in text, len(text)))
    check("the generated PDF in the e-mail has no blank lines", blanks and not any(blank for blank, _ in blanks), str(blanks))
    status, html, _ = get(f"/custom/ittabelanderpdf/docs.php?socid={firm}")
    check("the checklist marks the documents sent", status == 200 and "state-sent" in html)
    # 6. A template whose required field has no value yet: fill in first, back into the mail form.
    status, html, _ = get(f"{card}&action=presend&mode=init")
    status, html, _ = post(card, fields_of(html) + [("addfile", "Beilegen"), ("ittabpdf_gen[]", "gen-test-pflicht")])
    link = re.search(r'href="([^"]*action=generateform[^"]*mailback=[^"]*)"', html)
    check("missing required field: the form asks to fill in first", bool(link) and not any(name.startswith("gen-test-pflicht") for name in attached(html)))
    if link:
        status, form_html, _ = get(unescape(link.group(1)).replace(URL, ""))
        token = re.search(r'name="token" value="([^"]+)"><input type="hidden" name="action" value="generate">', form_html)
        rule = re.search(r'value="generate"><input type="hidden" name="rule" value="(\d+)"', form_html)
        back = re.search(r'name="mailback" value="([^"]*)"', form_html)
        status, html, url = post(f"/custom/ittabelanderpdf/docs.php?socid={firm}", [("token", token.group(1) if token else ""), ("action", "generate"),
                                 ("rule", rule.group(1) if rule else ""), ("mailback", unescape(back.group(1)) if back else ""), ("field_geraet", "Notebook X1")])
        check("after filling in, back in the mail form with the document attached", "action=presend" in url
              and any(name.startswith("gen-test-pflicht-") for name in attached(html)), f"{url} {attached(html)}")
    # 7. Added by hand: from the tab, a contract, a proposal and the document card.
    tab = f"/custom/ittabelanderpdf/docs.php?socid={private}"
    status, html, _ = get(tab)
    token = re.search(r'name="token" value="([^"]+)"><input type="hidden" name="action" value="addmanual">', html)
    status, html, url = post(tab, [("token", token.group(1) if token else ""), ("action", "addmanual"), ("slug", "agb-unternehmer"), ("doaction", ""), ("required", "1")])
    check("tab: a document added by hand is a line with its badge and a remove button", status == 200 and "von Hand hinzugefügt" in unescape(html) and "action=removemanual" in unescape(html))
    for name, path in (("contract", f"/contrat/card.php?id={result['contract']}"), ("proposal", f"/comm/propal/card.php?id={result['propal']}")):
        status, html, _ = get(path)
        found = re.search(r'href="([^"]*docs\.php\?socid=\d+&(?:amp;)?action=pickdoc&(?:amp;)?(?:contract|propal)=\d+[^"]*)"', html)
        check(f"{name} card: button to make a document", bool(found))
        if found:
            status, html, _ = get(unescape(found.group(1)).replace(URL, ""))
            check(f"{name}: the tab opens the form with the {name} kept", status == 200 and 'value="addmanual"' in html
                  and re.search(r'name="(?:contract|propal)" value="\d+"', html) is not None)
    status, html, _ = get(f"/custom/ittabelanderpdf/unterlage_card.php?id={result['template']}&action=askcustomer")
    check("document card: generate for a customer, with the customer choice", status == 200 and 'name="socid"' in html and 'value="forcustomer"' in html)
    token = re.search(r'name="token" value="([^"]+)"><input type="hidden" name="action" value="forcustomer">', html)
    status, html, url = post(f"/custom/ittabelanderpdf/unterlage_card.php?id={result['template']}", [("token", token.group(1) if token else ""),
                                                                                                  ("action", "forcustomer"), ("socid", str(firm))])
    check("…and on to the customer's tab with the document chosen", "docs.php" in url and "slug=gen-test-vereinbarung" in url, url)
    # 8. 1.8.1: recipient, greeting of the chosen contact, no "file required", layout, history, choices.
    status, html, _ = get(f"{card}&action=presend&mode=init&ittabpdf_preselect=agb-unternehmer.pdf")
    receiver = re.search(r'<select[^>]*name="receiver\[\]".*?</select>', html, re.S)
    selected = re.findall(r'<option value="([^"]*)"[^>]*selected', receiver.group(0)) if receiver else []
    check("one recipient is preselected (the third party), never several", len(selected) == 1, str(selected))
    fields = [entry for entry in fields_of(html) if entry[0] != "receiver[]"]
    status, html, _ = post(card, fields + [("addfile", "Beilegen"), ("receiver[]", str(result["contact"]))])
    check("the chosen contact is greeted by name", "Guten Tag Frau Muster," in body(html), body(html)[:300])
    check("attaching without a file shows no error", "ist erforderlich" not in unescape(html) and "erforderlich" not in "".join(re.findall(r'jnotify\("([^"]*)', html)))
    check("the choices are a table, labels left", "ittabpdf-unterlagen-table" in html and html.count("ittabpdf-unterlagen-label") >= 2)
    status, html, _ = get(f"/custom/ittabelanderpdf/docs.php?socid={firm}")
    history = html.split("ittabdocs-history", 1)[1] if "ittabdocs-history" in html else ""
    check("the history names documents by their title", "AGB für Unternehmer" in unescape(history) and ">agb-unternehmer<" not in history)
    pick = html.split('value="addmanual"', 1)[1] if 'value="addmanual"' in html else ""
    check("\"Weitere Unterlage\" offers only what may be sent", "preisliste-intern-test" not in pick and "agb-unternehmer" in pick)
    check("the line keeps one main action and a menu", "ittabdocs-actions" in html and "dropdown" not in html.split("ittabdocs-list", 1)[-1].split("</table>", 1)[0])
    # 9. "Alle fehlenden zusenden": one mail with every open required document.
    status, html, _ = get(f"/custom/ittabelanderpdf/docs.php?socid={firm}")
    check("the tab offers to send all missing documents", "ittabpdf_preselect_missing=1" in html)
    status, html, _ = get(f"{card}&action=presend&mode=init&ittabpdf_preselect_missing=1")
    names = attached(html)
    check("all missing: the open documents attached, the list in the text", status == 200 and len(names) >= 1
          and chosen_template(html).startswith("Unterlagen zusenden") and body(html).count("<li") >= len(names), f"{names} {chosen_template(html)}")
    # 8. The setup offers only what may be sent.
    status, html, _ = get("/custom/ittabelanderpdf/admin/setup.php")
    block = html.split("ITTABPDF_DOCS_", 1)[1] if "ITTABPDF_DOCS_" in html else ""
    check("setup defaults offer neither templates per customer nor internal blocks", "gen-test-vereinbarung.pdf" not in block and "preisliste-intern-test.pdf" not in block)

    print(json.dumps(checks, indent=2, ensure_ascii=False))
    failed = [entry for entry in checks if not entry["ok"]]
    if failed:
        raise SystemExit(f"versand check failed: {', '.join(entry['check'] for entry in failed)}")
    print(f"{len(checks)} sending checks passed")


def playwright_module() -> str:
    """Playwright of the website (web/node_modules) of this checkout or a sibling one, '' when none is installed."""
    for root in (ROOT.parents[1], *ROOT.parents[2].glob("IT-Tabelander*")):
        candidate = root / "web" / "node_modules" / "playwright"
        if candidate.is_dir():
            return str(candidate)
    return ""


def editor() -> None:
    """The module's templates in Dolibarr's editor (tests/editor.php, scripts/editor_roundtrip.cjs).

    CKEditor loads each template and saves it unchanged, as a person would;
    afterwards the text must have the same blocks and words and no empty
    block more (the old orange line turned into one). Needs Playwright of
    the website; without it the stage says so and fails.
    """
    prepared = php("prepare", script="editor.php")
    module = playwright_module()
    if not module or not shutil.which("node"):
        raise SystemExit("editor check needs node and Playwright (npm ci in web/)")
    rowids = ",".join(str(rowid) for rowid in prepared["rowids"])
    run = subprocess.run(["node", str(Path(__file__).with_name("editor_roundtrip.cjs")), module, URL, str(LOGIN), rowids],
                         capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=600)
    if run.returncode != 0:
        raise SystemExit("editor round trip failed: " + (run.stderr or run.stdout)[-1500:])
    result = php("compare", script="editor.php")
    checks = result["checks"]
    print(json.dumps(checks, indent=2, ensure_ascii=False))
    failed = [entry for entry in checks if not entry["ok"]]
    if failed:
        raise SystemExit(f"editor check failed: {', '.join(entry['check'] for entry in failed)}")
    print(f"{len(checks)} editor checks passed")


def agenda() -> None:
    """The history in Dolibarr's agenda (tests/agenda.php), then the agenda tabs and the counter of the tab."""
    result = php("run", script="agenda.php")
    checks = [dict(entry, page="php") for entry in result["checks"]]
    opener = browser()

    def get(path: str) -> str:
        return unescape(opener.open(f"{URL}{path}", timeout=60).read().decode("utf-8", "replace"))

    def check(name: str, ok: bool, detail: str = "") -> None:
        checks.append({"page": "web", "check": name, "ok": bool(ok), "detail": detail})

    html = get(f"/societe/agenda.php?socid={result['firm']}")
    check("third party agenda shows the document events", "Unterlage hinzugefügt" in html and "Unterlage abgehakt" in html)
    html = get(f"/contrat/agenda.php?id={result['contract']}")
    check("contract agenda shows the event of its document", "Unterlage abgehakt" in html)
    html = get(f"/societe/messaging.php?socid={result['firm']}")
    titles = [re.sub(r"<[^>]+>", "", title).strip() for title in re.findall(r'class="messaging-title[^"]*">(.*?)</div>', html, re.S)]
    ours = [title for title in titles if "Unterlage " in title]
    check("timeline of the third party: the type by name, not the code AC_ITTAB_DOC", bool(ours) and not any("AC_ITTAB" in title for title in titles)
          and all(title.startswith("Unterlage - ") for title in ours), "; ".join(ours[:3]))
    html = get(f"/societe/card.php?socid={result['firm']}")
    tab = re.search(r'id="ittabpdfdocs"[^>]*>(.*?)</a>', html, re.S) or re.search(r'Unterlagen<span class="badge[^"]*">(\d+)</span>', html)
    check("the tab Unterlagen carries the number of open documents", bool(tab), html[html.find("ittabpdfdocs") - 200:html.find("ittabpdfdocs") + 300] if "ittabpdfdocs" in html else "")

    print(json.dumps(checks, indent=2, ensure_ascii=False))
    failed = [entry for entry in checks if not entry["ok"]]
    if failed:
        raise SystemExit(f"agenda check failed: {', '.join(entry['check'] for entry in failed)}")
    print(f"{len(checks)} agenda checks passed")


def erinnerung() -> None:
    """Open items and reminders (tests/remind.php), then the mail in Mailpit and the widget on the start page."""
    urllib.request.urlopen(urllib.request.Request(f"{MAILPIT_URL}/api/v1/messages", method="DELETE"), timeout=30)
    result = php("run", script="remind.php")
    checks = [dict(entry, page="php") for entry in result["checks"]]

    def check(name: str, ok: bool, detail: str = "") -> None:
        checks.append({"page": "web", "check": name, "ok": bool(ok), "detail": detail})

    time.sleep(2)
    sent = [mailpit(f"message/{item['ID']}") for item in mailpit("messages?limit=50").get("messages", [])]
    reminder = [detail for detail in sent if detail["Subject"].startswith("Erinnerung:")]
    files = [entry["FileName"] for detail in reminder for entry in detail.get("Attachments") or []]
    text = re.sub(r"\s+", " ", unescape(reminder[0].get("HTML") or "")) if reminder else ""
    check("one reminder with the document and the list", len(reminder) == 1 and "widerruf.pdf" in files and "Rückmeldung" in text and "<li" in text,
          f"{[d['Subject'] for d in sent]} {files}")
    opener = browser()
    home = unescape(opener.open(f"{URL}/index.php?mainmenu=home", timeout=60).read().decode("utf-8", "replace"))
    check("start page shows the widget Offen", "Offen (" in home)

    print(json.dumps(checks, indent=2, ensure_ascii=False))
    failed = [entry for entry in checks if not entry["ok"]]
    if failed:
        raise SystemExit(f"erinnerung check failed: {', '.join(entry['check'] for entry in failed)}")
    print(f"{len(checks)} reminder checks passed")


def betrieb() -> None:
    """System check, help and texts outside the module (tests/betrieb.php), then the three setup tabs in the browser."""
    result = php("run", script="betrieb.php")
    checks = [dict(entry, page="php") for entry in result["checks"]]
    opener = browser()

    def get(path: str) -> str:
        return unescape(opener.open(f"{URL}{path}", timeout=60).read().decode("utf-8", "replace"))

    def check(name: str, ok: bool, detail: str = "") -> None:
        checks.append({"page": "web", "check": name, "ok": bool(ok), "detail": detail})

    base = "/custom/ittabelanderpdf/admin"
    html = get(f"{base}/check.php")
    check("system check page lists the checks with a way to fix them", "Systemcheck" in html and "check-cron" in html and "beheben" in html)
    html = get(f"{base}/inbetriebnahme.php")
    check("setup checklist tab shows what is on and the steps to tick off", "Inbetriebnahme" in html and "setup-modules" in html
          and "setup-ticket" in html and "setup-manual-label" in html and "Abhaken" in html and "setup-summary" in html)
    html = get(f"{base}/help.php")
    check("help tab explains the daily work", "Unterlagen an einen Kunden schicken" in html and "Wenn etwas nicht geht" in html)
    html = get(f"{base}/rollout.php")
    check("rollout tab shows the texts and their state", "TICKET_MESSAGE_MAIL_INTRO" in html and "Mahnwesen - 1. Mahnung" in html and "askrollout" in html)
    for path in ("check.php", "inbetriebnahme.php", "help.php", "rollout.php", "setup.php", "docrules.php", "werkstatt.php"):
        html = get(f"{base}/{path}")
        check(f"{path}: no dropdown menus", "dropdown-holder" not in html)

    print(json.dumps(checks, indent=2, ensure_ascii=False))
    failed = [entry for entry in checks if not entry["ok"]]
    if failed:
        raise SystemExit(f"betrieb check failed: {', '.join(entry['check'] for entry in failed)}")
    print(f"{len(checks)} operation checks passed")


def kundenbereich() -> None:
    """The customer area's documents over the REST API (tests/portal_docs.php), as the website calls them.

    An API user with only "Unterlagen lesen" lists the firm's documents,
    downloads them (never another customer's or a blank template), confirms
    the AGB and signs the agreement made for the firm, the image as base64
    without "data:" and "=" like the website sends it; Dolibarr's WAF lets it
    pass. Refusals: unknown customer or document, wrong Stand, bad image,
    nothing to confirm or sign, no right.
    """
    import base64

    keys = php("enable", script="portal_docs.php")
    result = php("run", script="portal_docs.php")
    checks = []
    firm, slug = result["firm"], result["slug"]

    def check(name: str, ok: bool, detail: str = "") -> None:
        checks.append({"page": "api", "check": name, "ok": bool(ok), "detail": detail})

    def api(method: str, path: str, body: dict | None = None, key: str = keys["apikey"]) -> tuple:
        data = json.dumps(body).encode() if body is not None else None
        request = urllib.request.Request(f"{URL}/api/index.php/ittabelanderpdf/{path}", data=data, method=method,
                                         headers={"DOLAPIKEY": key, "Accept": "application/json", "Content-Type": "application/json"})
        try:
            with urllib.request.urlopen(request, timeout=120) as answer:
                return answer.status, json.loads(answer.read().decode("utf-8") or "null")
        except urllib.error.HTTPError as error:
            return error.code, {}

    def row(listed, wanted: str) -> dict:
        return next((entry for entry in listed if entry.get("slug") == wanted), {}) if isinstance(listed, list) else {}

    status, listed = api("GET", f"kunden/{firm}/unterlagen")
    agb, deal = row(listed, "agb-unternehmer"), row(listed, slug)
    check("the website's user lists the firm's documents", status == 200 and bool(agb) and bool(deal),
          f"{status} {[entry.get('slug') for entry in listed or []] if isinstance(listed, list) else listed}")
    check("nothing of another customer type", status == 200 and not row(listed, "nutzungsbedingungen"))
    check("AGB to confirm, general PDF", agb.get("can_confirm") is True and agb.get("can_sign") is False and agb.get("pdf") == "general"
          and agb.get("stand") == result["agb_stand"], json.dumps(agb, ensure_ascii=False))
    check("the agreement to sign, made for the firm", deal.get("can_sign") is True and deal.get("can_confirm") is False and deal.get("pdf") == "generated"
          and deal.get("state") == "generated" and deal.get("files", {}).get("generated") is True, json.dumps(deal, ensure_ascii=False))
    check("only what the page needs", set(agb) == {"slug", "title", "label", "stand", "state", "action", "required", "can_confirm", "can_sign",
                                                   "waiting_countersign", "done", "pdf", "files"}, str(sorted(agb)))

    status, pdf = api("GET", f"kunden/{firm}/unterlagen/agb-unternehmer/pdf")
    check("AGB as PDF", status == 200 and base64.b64decode(pdf.get("content", "")).startswith(b"%PDF") and pdf.get("filename") == "agb-unternehmer.pdf", str(status))
    status, pdf = api("GET", f"kunden/{firm}/unterlagen/{slug}/pdf")
    check("the agreement as made for the firm, not the blank template", status == 200 and pdf.get("filename", "").startswith(f"{slug}-")
          and base64.b64decode(pdf.get("content", "")).startswith(b"%PDF"), f"{status} {pdf.get('filename')}")
    for path, why in ((f"kunden/{firm}/unterlagen/nutzungsbedingungen/pdf", "a document that is not the firm's"),
                      (f"kunden/{firm}/unterlagen/..%2F..%2Fconf/pdf", "a path instead of a slug"),
                      ("kunden/999999/unterlagen", "an unknown customer"),
                      (f"kunden/{result['private']}/unterlagen/{slug}/pdf", "the firm's document for someone else")):
        status, _ = api("GET", path)
        check(f"{why} is not there", status == 404, str(status))
    status, _ = api("GET", f"kunden/{firm}/unterlagen", key=keys["apikey_without"])
    check("without the right Unterlagen lesen: refused", status == 403, str(status))

    who = {"name": "Maria Muster", "email": "office@musterfirma.example", "ip": "203.0.113.7"}
    confirm = f"kunden/{firm}/unterlagen/agb-unternehmer/bestaetigen"
    status, _ = api("POST", confirm, {**who, "version": "2001-01-01"})
    check("a confirmation of an older Stand is refused", status == 409, str(status))
    status, _ = api("POST", confirm, {**who, "email": "kein-mail", "version": result["agb_stand"]})
    check("a confirmation without a valid e-mail is refused", status == 400, str(status))
    status, _ = api("POST", confirm, {**who, "name": "<b>x</b>", "version": result["agb_stand"]})
    check("a name with markup is refused", status == 400, str(status))
    status, _ = api("POST", f"kunden/{firm}/unterlagen/{slug}/bestaetigen", {**who, "version": result["stand"]})
    check("a document to sign cannot just be confirmed", status == 409, str(status))
    status, answer = api("POST", confirm, {**who, "version": result["agb_stand"]})
    check("AGB confirmed (WAF passes)", status == 200 and answer.get("state") == "done" and answer.get("can_confirm") is False
          and (answer.get("done") or {}).get("source") == "portal", f"{status} {answer}")
    status, _ = api("POST", confirm, {**who, "version": result["agb_stand"]})
    check("confirming twice is refused", status == 409, str(status))

    # A drawn line, base64 without "data:" and "=" like the website's pad sends it.
    drawn = docker("exec", WEB, "php", "-r", "$i=imagecreatetruecolor(420,120);imagesavealpha($i,true);"
                   "imagefill($i,0,0,imagecolorallocatealpha($i,255,255,255,127));imagesetthickness($i,4);"
                   "imageline($i,10,90,400,30,imagecolorallocate($i,27,51,72));ob_start();imagepng($i);echo rtrim(base64_encode(ob_get_clean()),'=');")
    png = drawn.stdout.strip()
    sign = f"kunden/{firm}/unterlagen/{slug}/unterschreiben"
    signer = {"name": "Maria Muster", "email": "office@musterfirma.example", "ip": "198.51.100.24", "version": result["stand"]}
    status, _ = api("POST", sign, {**signer, "png": "data:image/png;base64," + png})
    check("a data: URL is refused", status in (400, 403), str(status))
    status, _ = api("POST", sign, {**signer, "png": base64.b64encode(b"GIF89a nicht wirklich").decode().rstrip("=")})
    check("something else than a PNG is refused", status == 400, str(status))
    status, _ = api("POST", f"kunden/{firm}/unterlagen/agb-unternehmer/unterschreiben", {**signer, "png": png, "version": result["agb_stand"]})
    check("a document to confirm cannot be signed", status == 409, str(status))
    status, answer = api("POST", sign, {**signer, "png": png})
    check("the customer signs (WAF passes); the counter signature follows", status == 200 and answer.get("state") == "signing"
          and answer.get("waiting_countersign") is True and answer.get("can_sign") is False, f"{status} {answer}")
    status, _ = api("POST", sign, {**signer, "png": png})
    check("signing twice is refused", status == 409, str(status))

    verified = php("check", script="portal_docs.php")
    checks += [dict(entry, page="php") for entry in verified["checks"]]
    status, pdf = api("GET", f"kunden/{firm}/unterlagen/{slug}/pdf")
    check("after the counter signature the customer gets the signed file", status == 200 and f"{slug}-unterschrieben-" in pdf.get("filename", ""),
          f"{status} {pdf.get('filename')}")
    EXAMPLES.mkdir(parents=True, exist_ok=True)
    docker("cp", f"{WEB}:/tmp/ittpdf-out/kundenbereich-unterschrieben.pdf", str(EXAMPLES / "kundenbereich-unterschrieben.pdf"), check=False)

    print(json.dumps(checks, indent=2, ensure_ascii=False))
    failed = [entry for entry in checks if not entry["ok"]]
    if failed:
        raise SystemExit(f"kundenbereich check failed: {', '.join(entry['check'] for entry in failed)}")
    print(f"{len(checks)} customer area checks passed")


def monatsbericht() -> None:
    """Monthly report for maintenance customers (tests/report.php), then the setup tab and its preview in the browser.

    Test data inside the month, Sie and Du from the customer, an empty month,
    the sample customer only in memory, many entries over pages. The tab
    opens the preview as PDF, for a chosen customer too; an unknown customer
    is refused. Nothing is filed or sent.
    """
    result = php("run", script="report.php")
    checks = [dict(entry, page="php") for entry in result["checks"]]
    EXAMPLES.mkdir(parents=True, exist_ok=True)
    for name in ("monatsbericht-sie.pdf", "monatsbericht-du.pdf", "monatsbericht-leer.pdf"):
        docker("cp", f"{WEB}:/tmp/ittpdf-out/{name}", str(EXAMPLES / name))
    opener = browser()

    def get(path: str) -> tuple:
        try:
            answer = opener.open(f"{URL}{path}", timeout=120)
            return answer.status, answer.headers.get("Content-Type", ""), answer.read()
        except urllib.error.HTTPError as error:
            return error.code, "", b""

    def check(name: str, ok: bool, detail: str = "") -> None:
        checks.append({"page": "web", "check": name, "ok": bool(ok), "detail": detail})

    page = "/custom/ittabelanderpdf/admin/monatsbericht.php"
    status, _, body = get(page)
    html = unescape(body.decode("utf-8", "replace"))
    token = re.search(r'name="token" value="([^"]+)"><input type="hidden" name="action" value="preview">', html)
    check("setup tab Monatsbericht with customer, month and year", status == 200 and bool(token) and 'name="socid"' in html
          and 'name="month"' in html and 'name="year"' in html and "Vorschau mit Testdaten" in html and "dropdown-holder" not in html, str(status))
    status, _, body = get("/custom/ittabelanderpdf/admin/help.php")
    check("the tab is in the setup head and in the help", status == 200 and body.decode("utf-8", "replace").count("admin/monatsbericht.php") >= 2 and "Monatsbericht für Wartungskunden" in unescape(body.decode("utf-8", "replace")))
    query = f"{page}?token={token.group(1) if token else ''}&action=preview&month=11&year=2026"
    status, kind, body = get(query)
    check("preview with the sample customer is a PDF", status == 200 and kind.startswith("application/pdf") and body.startswith(b"%PDF-"), f"{status} {kind}")
    status, kind, body = get(f"{query}&socid={result['private']}")
    check("preview for a customer from Dolibarr is a PDF", status == 200 and kind.startswith("application/pdf") and body.startswith(b"%PDF-"), f"{status} {kind}")
    status, kind, body = get(f"{query}&socid=999999")
    check("an unknown customer is refused", not kind.startswith("application/pdf") and (status == 403 or "Zugriff verweigert" in body.decode("utf-8", "replace")), f"{status} {kind}")

    print(json.dumps(checks, indent=2, ensure_ascii=False))
    failed = [entry for entry in checks if not entry["ok"]]
    if failed:
        raise SystemExit(f"monatsbericht check failed: {', '.join(entry['check'] for entry in failed)}")
    print(f"{len(checks)} monthly report checks passed")


def main() -> int:
    for stream in (sys.stdout, sys.stderr):  # a Windows console is cp1252
        if hasattr(stream, "reconfigure"):
            stream.reconfigure(errors="replace")
    steps = {"up": up, "install": install, "fixtures": fixtures, "pdf": pdf, "mails": mails, "rollout": rollout, "ui": ui,
             "tickets": tickets, "unterlagen": unterlagen, "qs": qs, "sign": sign, "docs": docs, "gen": gen, "preise": preise, "versand": versand, "editor": editor, "agenda": agenda, "erinnerung": erinnerung, "betrieb": betrieb, "kundenbereich": kundenbereich, "monatsbericht": monatsbericht, "down": down}
    wanted = sys.argv[1:] or ["all"]
    if wanted[0] == "pdf" and len(wanted) == 2:
        pdf(wanted[1])
        return 0
    for step in wanted:
        if step == "all":
            for name in ("up", "install", "fixtures", "pdf", "mails", "rollout", "ui", "tickets", "unterlagen", "qs", "sign", "docs", "gen", "preise", "versand", "editor", "agenda", "erinnerung", "betrieb", "kundenbereich", "monatsbericht"):
                steps[name]()
        elif step in steps:
            steps[step]()
        else:
            raise SystemExit(f"unknown step {step}; choose from {', '.join(steps)} or all")
    return 0


if __name__ == "__main__":
    sys.exit(main())
