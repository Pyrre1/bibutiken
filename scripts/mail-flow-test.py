#!/usr/bin/env python3
"""End-to-end mail flow against the local dev stack and Mailpit:
order -> confirmation -> arrival -> reminder -> unsubscribe (browser + one-click)
-> arrival and reminder still sent for the open order (unsubscribe stops season mail only)
-> re-subscribe: button on the unsubscribe page, signed link in the next order confirmation
-> reminder form double opt-in: form mails a link, the customer exists only after confirming.

Run from anywhere: python3 scripts/mail-flow-test.py [--keep]
  --keep  leave test rows and Mailpit messages, to look at the mails in Mailpit.
          The next run removes them first.

Needs the bibdev stack running and the order form open (preorder_enabled = 1).
Step 7 closes the form for a few seconds to reach the reminder form, then opens it again.
Only touches its own customers (mailflow-*@example.invalid), except:
the admin arrival/reminder buttons mail ALL matching dev orders, so other
undelivered dev orders also get mail (in Mailpit) and their sent-timestamps change.
Stdlib only. Exit code 1 if any check fails.
"""

import argparse
import hashlib
import hmac
import http.cookiejar
import json
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

PROJECT_DIR = Path(__file__).resolve().parent.parent
SITE_URL = "http://localhost:8082"
MAILPIT_API = "http://localhost:8025/api/v1"
COMPOSE = [
    "docker", "compose", "--env-file", "docker/dev/dev.env",
    "-f", "docker-compose.yml", "-f", "compose.dev.yml",
]
DB_CLIENT = ["exec", "-T", "mariadb", "mariadb", "--default-character-set=utf8mb4",
             "-ubibdev", "-pbibdev_local", "bibdev", "-N", "-B", "-e"]
ADMIN_USER, ADMIN_PASSWORD = "dev", "dev-password"

TEST_EMAIL_LIKE = "mailflow-%@example.invalid"
# "&" checks HTML escaping, "Å/Ö" checks UTF-8
BROWSER_CUSTOMER = {"email": "mailflow-browser@example.invalid", "name": "Åsa & Test"}
ONE_CLICK_CUSTOMER = {"email": "mailflow-oneclick@example.invalid", "name": "Örjan Test"}
REMINDER_CUSTOMER = {"email": "mailflow-reminder@example.invalid", "name": "Rut Påminnelse"}
DEV_ENV_FILE = PROJECT_DIR / "docker" / "dev" / "dev.env"
ROLE = "vinterfoder"
# PreOrderController::MIN_SECONDS_BEFORE_SUBMIT is 10
FORM_WAIT_SECONDS = 11
MAIL_DELIVERY_WAIT_SECONDS = 1
REMINDER_MIN_DAYS = 7
MAX_BATCH_CLICKS = 300  # one mail per click (BulkMailSender::BATCH_SIZE): more orders than dev holds
# A bit over dev.env's MAIL_SEND_INTERVAL_SECONDS, so clicks are not held back as too soon
BATCH_CLICK_PAUSE_SECONDS = 1.1
ARRIVAL_TEMPLATE = "arrival"  # mail_templates.system_key
REMINDER_TEMPLATE = "reminder"
LEFTOVER_PLACEHOLDER = re.compile(r"\{[^{}]*\}")

failures: list[str] = []


# ── checks ─────────────────────────────────────────────────

def check(condition: bool, label: str) -> None:
    print(("  ok   " if condition else "  FAIL ") + label)
    if not condition:
        failures.append(label)


# ── database (via docker compose, like .scratch/repro.py) ──

def sql(query: str) -> str:
    result = subprocess.run(COMPOSE + DB_CLIENT + [query], cwd=PROJECT_DIR,
                            capture_output=True, text=True, check=True)
    return result.stdout.strip()


def sql_quote(value: str) -> str:
    # Test-controlled constants only; still escape so a quote can never break the query
    return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"


def customer_id(email: str) -> int:
    return int(sql(f"SELECT id FROM customers WHERE email = {sql_quote(email)}"))


def has_role(cid: int, role: str) -> bool:
    return sql(
        "SELECT COUNT(*) FROM customer_role_assignments ra JOIN customer_roles r ON r.id = ra.role_id "
        f"WHERE ra.customer_id = {cid} AND r.name = {sql_quote(role)}"
    ) == "1"


def template(key: str) -> tuple[str, str]:
    row = sql(f"SELECT HEX(amne), HEX(brodtext) FROM mail_templates WHERE system_key = {sql_quote(key)}")
    if not row:
        sys.exit(f"Mail template with system_key '{key}' missing in mail_templates (run db/024)")
    # HEX: the batch client would escape newlines and tabs in the raw text
    subject_hex, body_hex = row.split("\t")
    return bytes.fromhex(subject_hex).decode(), bytes.fromhex(body_hex).decode()


# ── HTTP ───────────────────────────────────────────────────

class NoRedirect(urllib.request.HTTPRedirectHandler):
    """Returns a redirect as an HTTPError with its status, so the test can check it."""

    def redirect_request(self, *args, **kwargs) -> None:
        return None


class Browser:
    """One cookie jar = one session, like one browser."""

    def __init__(self) -> None:
        cookies = urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
        self.opener = urllib.request.build_opener(cookies)
        self.no_redirect_opener = urllib.request.build_opener(cookies, NoRedirect())

    def request(self, url: str, data: dict | None = None, raw_body: bytes | None = None,
                follow_redirects: bool = True) -> tuple[int, str]:
        body = raw_body if raw_body is not None else (
            urllib.parse.urlencode(data, doseq=True).encode() if data is not None else None)
        full_url = url if url.startswith("http") else SITE_URL + url
        opener = self.opener if follow_redirects else self.no_redirect_opener
        try:
            with opener.open(full_url, body) as response:
                return response.status, response.read().decode()
        except urllib.error.HTTPError as error:
            return error.code, error.read().decode()

    def csrf_token(self, html: str) -> str:
        match = re.search(r'name="csrf_token"\s+value="?([0-9a-f]+)', html)
        if not match:
            sys.exit("No csrf_token in page")
        return match.group(1)


# ── Mailpit ────────────────────────────────────────────────

def mailpit(path: str, method: str = "GET") -> dict:
    with urllib.request.urlopen(urllib.request.Request(MAILPIT_API + path, method=method)) as response:
        body = response.read().decode()
        return json.loads(body) if body.strip().startswith("{") else {}


def messages_to(email: str) -> list[dict]:
    time.sleep(MAIL_DELIVERY_WAIT_SECONDS)
    query = urllib.parse.quote(f"to:{email}")
    summaries = mailpit(f"/search?query={query}&limit=50")["messages"]
    return [mailpit(f"/message/{summary['ID']}") for summary in summaries]


def headers_of(message: dict) -> dict:
    return mailpit(f"/message/{message['ID']}/headers")


def delete_messages_to(email: str) -> None:
    mailpit(f"/search?query={urllib.parse.quote('to:' + email)}", method="DELETE")


# ── setup / cleanup ────────────────────────────────────────

def remove_test_data() -> None:
    like = sql_quote(TEST_EMAIL_LIKE)
    sql(f"DELETE FROM mail_log WHERE recipient LIKE {like};"
        f"DELETE o FROM pre_orders o JOIN customers c ON c.id = o.customer_id WHERE c.email LIKE {like};"
        f"DELETE FROM customers WHERE email LIKE {like};")
    sql(f"DELETE FROM reminder_confirm_sent WHERE email_hmac = '{reminder_throttle_key(REMINDER_CUSTOMER['email'])}'")
    for customer in (BROWSER_CUSTOMER, ONE_CLICK_CUSTOMER, REMINDER_CUSTOMER):
        delete_messages_to(customer["email"])


def reminder_throttle_key(email: str) -> str:
    """Same as ReminderConfirmation::emailHmac: without removing it, a rerun within 7 days gets no mail."""
    secret_key = next(line.split("=", 1)[1].strip() for line in DEV_ENV_FILE.read_text().splitlines()
                      if line.startswith("MAIL_SECRET_KEY="))
    return hmac.new(secret_key.encode(), f"reminder-throttle:{email}".encode(), hashlib.sha256).hexdigest()


def remove_own_rate_limit_rows(last_id_before_run: int) -> None:
    """The 2 test orders count toward the 5-per-hour IP limit; without this a 3rd run in an hour is blocked.
    Rows from other requests in the same seconds are removed too: fine on dev."""
    sql(f"DELETE FROM preorder_rate_limit WHERE id > {last_id_before_run}")


def preflight() -> None:
    try:
        urllib.request.urlopen(SITE_URL + "/")
        mailpit("/messages?limit=1")
    except OSError as error:
        sys.exit(f"Stack not reachable ({error}). Start it first (see CLAUDE.md).")
    if sql("SELECT value FROM settings WHERE `key` = 'preorder_enabled'") != "1":
        sys.exit("Order form is closed (preorder_enabled != 1). Open it in admin first.")
    if sql("SELECT COUNT(*) FROM mail_batches WHERE open_type IS NOT NULL") != "0":
        sys.exit("A mail batch is open (Beställningar: \"Utskick pågår\"). Finish or cancel it in admin first.")


# ── flow steps ─────────────────────────────────────────────

def place_orders(product_id: int) -> dict[str, dict]:
    """Both forms are shown first, so the 10 s anti-bot wait runs once."""
    sessions = {}
    for customer in (BROWSER_CUSTOMER, ONE_CLICK_CUSTOMER):
        browser = Browser()
        _, html = browser.request("/vinterfoder")
        sessions[customer["email"]] = (browser, browser.csrf_token(html))
    time.sleep(FORM_WAIT_SECONDS)

    orders = {}
    for customer in (BROWSER_CUSTOMER, ONE_CLICK_CUSTOMER):
        browser, token = sessions[customer["email"]]
        # Post/Redirect/Get: the POST answers 303, the page with the order number is a GET (F5-safe).
        status, _ = browser.request("/vinterfoder", {
            "csrf_token": token, "website": "",
            "customer_name": customer["name"], "customer_email": customer["email"],
            "product_id[]": str(product_id), "quantity[]": "2",
        }, follow_redirects=False)
        _, page = browser.request("/vinterfoder")
        cid = customer_id(customer["email"])
        order_id, order_number = sql(
            f"SELECT id, order_number FROM pre_orders WHERE customer_id = {cid}").split("\t")
        orders[customer["email"]] = {"customer_id": cid, "order_id": int(order_id),
                                     "order_number": order_number, "http_status": status, "page": page}
    return orders


def order_again(customer: dict, product_id: int) -> None:
    browser = Browser()
    _, html = browser.request("/vinterfoder")
    time.sleep(FORM_WAIT_SECONDS)
    browser.request("/vinterfoder", {
        "csrf_token": browser.csrf_token(html), "website": "",
        "customer_name": customer["name"], "customer_email": customer["email"],
        "product_id[]": str(product_id), "quantity[]": "1",
    })


def sign_up_for_reminder(customer: dict) -> Browser:
    """The reminder form only shows while ordering is closed."""
    sql("UPDATE settings SET value = '0' WHERE `key` = 'preorder_enabled'")
    try:
        browser = Browser()
        _, html = browser.request("/vinterfoder")
        time.sleep(FORM_WAIT_SECONDS)
        browser.request("/vinterfoder", {
            "csrf_token": browser.csrf_token(html), "website": "", "reminder_submit": "",
            "reminder_name": customer["name"], "reminder_email": customer["email"],
        })
    finally:
        sql("UPDATE settings SET value = '1' WHERE `key` = 'preorder_enabled'")
    return browser


def check_mail(message: dict, customer: dict, order: dict, product_name: str, label: str) -> None:
    text, html, subject = message["Text"], message["HTML"], message["Subject"]
    check(not LEFTOVER_PLACEHOLDER.search(subject + text + html), f"{label}: no {{placeholder}} left in subject/text/HTML")
    check(customer["name"] in text, f"{label}: name in plain text")
    check(customer["name"].replace("&", "&amp;") in html, f"{label}: name HTML-escaped in HTML")
    check(f"{product_name} × 2 st" in text, f"{label}: product line in plain text")
    check(f"/avregistrera?id={order['customer_id']}&roll={ROLE}&token=" in text, f"{label}: unsubscribe link in plain text")
    check("/avregistrera?id=" in html, f"{label}: unsubscribe link in HTML")
    headers = headers_of(message)
    one_click = headers.get("List-Unsubscribe", [""])[0]
    check("/avregistrera/direkt?id=" in one_click, f"{label}: List-Unsubscribe header")
    check(headers.get("List-Unsubscribe-Post") == ["List-Unsubscribe=One-Click"], f"{label}: List-Unsubscribe-Post header")
    log_rows = sql(f"SELECT COUNT(*) FROM mail_log WHERE recipient = {sql_quote(customer['email'])} "
                   f"AND subject = {sql_quote(subject)} AND role = '{ROLE}' AND order_id = {order['order_id']} "
                   f"AND customer_id = {order['customer_id']} AND success = 1")
    check(log_rows == "1", f"{label}: one successful mail_log row")


def admin_login() -> tuple[Browser, str]:
    admin = Browser()
    _, html = admin.request("/admin/login")
    admin.request("/admin/login", {"csrf_token": admin.csrf_token(html),
                                   "username": ADMIN_USER, "password": ADMIN_PASSWORD})
    _, html = admin.request("/admin/ordrar")
    if "/admin/logout" not in html:
        sys.exit(f"Admin login as '{ADMIN_USER}' failed")
    return admin, admin.csrf_token(html)


def send_arrival(admin: Browser, token: str) -> int:
    subject, body = template(ARRIVAL_TEMPLATE)
    return send_batch(admin, token, {"action": "send_info_mail", "exclude_sent": "1",
                                     "mail_subject": subject, "mail_body": body})


def send_reminder(admin: Browser, token: str) -> int:
    subject, body = template(REMINDER_TEMPLATE)
    return send_batch(admin, token, {"action": "send_reminder_mail", "min_days": str(REMINDER_MIN_DAYS),
                                     "mail_subject": subject, "mail_body": body})


def send_batch(admin: Browser, token: str, fields: dict) -> int:
    """One send click, then "Fortsätt utskick" at the send pace until the batch is done (one mail per click).
    Returns the status of the first click: 303 when a batch was sent (PRG), 200 for a form error."""
    status, _ = admin.request("/admin/ordrar", {"csrf_token": token, **fields}, follow_redirects=False)
    for _ in range(MAX_BATCH_CLICKS):
        batch_id = sql("SELECT id FROM mail_batches WHERE open_type IS NOT NULL LIMIT 1")
        if not batch_id:
            return status
        time.sleep(BATCH_CLICK_PAUSE_SECONDS)
        admin.request("/admin/ordrar", {"csrf_token": token, "action": "continue_mail_batch", "batch_id": batch_id},
                      follow_redirects=False)
    sys.exit(f"Mail batch still open after {MAX_BATCH_CLICKS} clicks: sends keep failing?")


def backdate_own_orders(order_ids: str, days: int) -> None:
    sql(f"UPDATE pre_orders SET info_sent_at = DATE_SUB(NOW(), INTERVAL {days} DAY), "
        f"paminnelse_sent_at = IF(paminnelse_sent_at IS NULL, NULL, DATE_SUB(NOW(), INTERVAL {days} DAY)) "
        f"WHERE id IN ({order_ids})")


def count_new(email: str, before: int) -> int:
    return len(messages_to(email)) - before


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--keep", action="store_true", help="keep test data and mails for a look in Mailpit")
    args = parser.parse_args()

    preflight()
    remove_test_data()
    product_id, product_name = sql("SELECT id, name FROM products WHERE active = 1 ORDER BY id LIMIT 1").split("\t")
    customers = (BROWSER_CUSTOMER, ONE_CLICK_CUSTOMER)
    last_rate_limit_id = int(sql("SELECT COALESCE(MAX(id), 0) FROM preorder_rate_limit"))

    print("1. Order -> confirmation mail")
    orders = place_orders(int(product_id))
    for customer in customers:
        order = orders[customer["email"]]
        check(order["http_status"] == 303, f"{customer['email']}: order form answered 303 (got {order['http_status']})")
        check(order["order_number"] in order["page"], f"{customer['email']}: page after redirect shows order number")
        mails = messages_to(customer["email"])
        check(len(mails) == 1, f"{customer['email']}: exactly 1 confirmation mail (got {len(mails)})")
        if mails:
            check(order["order_number"] in mails[0]["Text"], "confirmation: order number in plain text")
            check_mail(mails[0], customer, order, product_name, "confirmation")
    order_ids = ",".join(str(orders[c["email"]]["order_id"]) for c in customers)

    print("2. Arrival mail (two clicks)")
    admin, token = admin_login()
    check(send_arrival(admin, token) == 303, "arrival send answers 303 (Post/Redirect/Get)")
    send_arrival(admin, token)
    for customer in customers:
        mails = messages_to(customer["email"])
        check(len(mails) == 2, f"{customer['email']}: exactly 1 arrival mail after 2 clicks (total {len(mails)}, want 2)")
        arrival = [m for m in mails if m["Subject"] == template(ARRIVAL_TEMPLATE)[0]]
        if arrival:
            check_mail(arrival[0], customer, orders[customer["email"]], product_name, "arrival")
    check(sql(f"SELECT COUNT(*) FROM pre_orders WHERE id IN ({order_ids}) AND info_sent_at IS NOT NULL") == "2",
          "arrival: info_sent_at set on both orders")

    print("3. Reminder mail")
    before = {c["email"]: len(messages_to(c["email"])) for c in customers}
    send_reminder(admin, token)
    for customer in customers:
        check(count_new(customer["email"], before[customer["email"]]) == 0,
              f"{customer['email']}: no reminder right after arrival")
    backdate_own_orders(order_ids, REMINDER_MIN_DAYS + 1)
    send_reminder(admin, token)
    send_reminder(admin, token)
    for customer in customers:
        mails = messages_to(customer["email"])
        reminders = [m for m in mails if m["Subject"] == template(REMINDER_TEMPLATE)[0]]
        check(len(reminders) == 1, f"{customer['email']}: exactly 1 reminder after 2 clicks (got {len(reminders)})")
        if reminders:
            # The seeded reminder has no {varor}; check the generic parts only
            text = reminders[0]["Text"]
            check(not LEFTOVER_PLACEHOLDER.search(reminders[0]["Subject"] + text + reminders[0]["HTML"]),
                  "reminder: no {placeholder} left")
            check(customer["name"] in text, "reminder: name in plain text")
            check("/avregistrera?id=" in text, "reminder: unsubscribe link in plain text")
    check(sql(f"SELECT COUNT(*) FROM pre_orders WHERE id IN ({order_ids}) AND reminders_count = 1") == "2",
          "reminder: reminders_count = 1 on both orders")

    print("4a. Unsubscribe in browser (GET shows form, POST unsubscribes)")
    browser_cid = orders[BROWSER_CUSTOMER["email"]]["customer_id"]
    link = re.search(r"http\S+/avregistrera\?\S+", messages_to(BROWSER_CUSTOMER["email"])[0]["Text"]).group(0)
    visitor = Browser()
    status, html = visitor.request(link)
    check(status == 200 and "csrf_token" in html, "GET unsubscribe link: 200 with confirm form")
    check(has_role(browser_cid, ROLE), "GET alone keeps the role")
    query = dict(urllib.parse.parse_qsl(urllib.parse.urlparse(link).query))
    status, done_page = visitor.request("/avregistrera", {**query, "csrf_token": visitor.csrf_token(html)})
    check(status == 200, "POST confirm: 200")
    check('action="/prenumerera"' in done_page, "unsubscribe page offers a re-subscribe button")
    check(not has_role(browser_cid, ROLE), "POST confirm removes the role")
    check(sql(f"SELECT COUNT(*) FROM customer_role_unsubscribed WHERE customer_id = {browser_cid}") == "1",
          "POST confirm writes customer_role_unsubscribed")

    print("4b. One-click unsubscribe (List-Unsubscribe header)")
    one_click_cid = orders[ONE_CLICK_CUSTOMER["email"]]["customer_id"]
    header_url = headers_of(messages_to(ONE_CLICK_CUSTOMER["email"])[0])["List-Unsubscribe"][0].strip("<>")
    mail_client = Browser()
    status, _ = mail_client.request(header_url)
    check(status == 405 and has_role(one_click_cid, ROLE), "GET one-click URL: 405, role kept")
    status, _ = mail_client.request(header_url, raw_body=b"List-Unsubscribe=One-Click")
    check(status == 200, "POST one-click URL: 200")
    check(not has_role(one_click_cid, ROLE), "POST one-click removes the role")

    print("5. Open order still gets arrival + reminder after unsubscribing (transactional mail)")
    before = {c["email"]: len(messages_to(c["email"])) for c in customers}
    sql(f"UPDATE pre_orders SET info_sent_at = NULL, paminnelse_sent_at = NULL WHERE id IN ({order_ids})")
    send_arrival(admin, token)
    backdate_own_orders(order_ids, REMINDER_MIN_DAYS + 1)
    send_reminder(admin, token)
    for customer in customers:
        check(count_new(customer["email"], before[customer["email"]]) == 2,
              f"{customer['email']}: 1 arrival + 1 reminder after unsubscribe")

    print("6. Re-subscribe link in the next order confirmation")
    before = len(messages_to(BROWSER_CUSTOMER["email"]))
    order_again(BROWSER_CUSTOMER, int(product_id))
    mails = messages_to(BROWSER_CUSTOMER["email"])
    new_mails = mails[:len(mails) - before]  # newest first
    check(len(new_mails) == 1, f"unsubscribed customer: 1 new confirmation (got {len(new_mails)})")
    match = re.search(r"http\S+/prenumerera\?\S+", new_mails[0]["Text"]) if new_mails else None
    check(match is not None, "confirmation has a re-subscribe link")
    if match:
        status, html = visitor.request(match.group(0))
        check(status == 200 and "csrf_token" in html, "GET re-subscribe link: 200 with confirm form")
        check(not has_role(browser_cid, ROLE), "GET alone adds no role")
        query = dict(urllib.parse.parse_qsl(urllib.parse.urlparse(match.group(0)).query))
        status, _ = visitor.request("/prenumerera", {**query, "csrf_token": visitor.csrf_token(html)})
        check(status == 200 and has_role(browser_cid, ROLE), "POST confirm adds the role back")

    print("7. Reminder form: double opt-in")
    reminder_email = REMINDER_CUSTOMER["email"]
    visitor = sign_up_for_reminder(REMINDER_CUSTOMER)
    check(sql(f"SELECT COUNT(*) FROM customers WHERE email = {sql_quote(reminder_email)}") == "0",
          "sign-up alone creates no customer")
    mails = messages_to(reminder_email)
    check(len(mails) == 1, f"exactly 1 confirmation mail (got {len(mails)})")
    match = re.search(r"http\S+/paminnelse/bekrafta\?\S+", mails[0]["Text"]) if mails else None
    check(match is not None, "confirmation mail has the confirm link")
    if mails:
        check(REMINDER_CUSTOMER["name"] in mails[0]["Text"], "confirmation: name in plain text")
        check("/avregistrera" not in mails[0]["Text"], "confirmation: no unsubscribe footer")
    if match:
        status, html = visitor.request(match.group(0))
        check(status == 200 and "csrf_token" in html, "GET confirm link: 200 with confirm form")
        check(sql(f"SELECT COUNT(*) FROM customers WHERE email = {sql_quote(reminder_email)}") == "0",
              "GET alone creates no customer")
        query = dict(urllib.parse.parse_qsl(urllib.parse.urlparse(match.group(0)).query))
        status, _ = visitor.request("/paminnelse/bekrafta", {**query, "csrf_token": visitor.csrf_token(html)})
        check(status == 200 and has_role(customer_id(reminder_email), ROLE), "POST confirm creates customer with role")

    remove_own_rate_limit_rows(last_rate_limit_id)
    if args.keep:
        print("\n--keep: test data and mails left in place. Mailpit: http://localhost:8025")
    else:
        remove_test_data()

    print(f"\n{'FAILED: ' + str(len(failures)) + ' check(s)' if failures else 'All checks passed.'}")
    sys.exit(1 if failures else 0)


if __name__ == "__main__":
    main()
