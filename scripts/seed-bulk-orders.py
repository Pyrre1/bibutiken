#!/usr/bin/env python3
"""Seed many undelivered test orders on the dev stack, to try bulk arrival/reminder mail
paced over many parts in the browser (one mail per MAIL_SEND_INTERVAL_SECONDS, 1 s on dev).

  python3 scripts/seed-bulk-orders.py --count 120   add 120 customers, one order each
  python3 scripts/seed-bulk-orders.py --cleanup     remove them, their mail_log rows and Mailpit mail

Addresses are bulk-seed-<n>@example.invalid (never deliverable; dev mail goes to Mailpit anyway).
Seeding first removes an earlier seed, so runs don't pile up.
While seeded, every bulk send on dev (also scripts/mail-flow-test.py) mails these orders too,
at the same pace: --cleanup before running the mail-flow test.
Stdlib only.
"""
import argparse
import subprocess
import sys
import urllib.parse
import urllib.request
from pathlib import Path

PROJECT_DIR = Path(__file__).resolve().parent.parent
MAILPIT_API = "http://localhost:8025/api/v1"
COMPOSE = [
    "docker", "compose", "--env-file", "docker/dev/dev.env",
    "-f", "docker-compose.yml", "-f", "compose.dev.yml",
]
DB_CLIENT = ["exec", "-T", "mariadb", "mariadb", "--default-character-set=utf8mb4",
             "-ubibdev", "-pbibdev_local", "bibdev", "-N", "-B", "-e"]
EMAIL_LIKE = "bulk-seed-%@example.invalid"
ORDER_NUMBER_PREFIX = "SEED"
MAILPIT_QUERY = "to:bulk-seed-"
MAX_COUNT = 1000


def sql(query: str) -> str:
    result = subprocess.run(COMPOSE + DB_CLIENT + [query], cwd=PROJECT_DIR,
                            capture_output=True, text=True, check=True)
    return result.stdout.strip()


def cleanup() -> None:
    like = f"'{EMAIL_LIKE}'"
    sql(f"DELETE FROM mail_log WHERE recipient LIKE {like};"
        # pre_order_items and mail_batch_orders go with the order (ON DELETE CASCADE)
        f"DELETE o FROM pre_orders o JOIN customers c ON c.id = o.customer_id WHERE c.email LIKE {like};"
        f"DELETE FROM customers WHERE email LIKE {like};")
    query = urllib.parse.urlencode({"query": MAILPIT_QUERY})
    urllib.request.urlopen(urllib.request.Request(f"{MAILPIT_API}/search?{query}", method="DELETE"))


def seed(count: int) -> None:
    product_id = sql("SELECT MIN(id) FROM products WHERE active = 1")
    if product_id in ("", "NULL"):
        sys.exit("No active product on dev: add one in admin first.")
    statements = []
    for n in range(1, count + 1):
        email = f"bulk-seed-{n}@example.invalid"
        statements.append(
            f"INSERT INTO customers (name, email) VALUES ('Bulk Seed {n}', '{email}');"
            f"INSERT INTO pre_orders (order_number, customer_id) VALUES ('{ORDER_NUMBER_PREFIX}-{n}', LAST_INSERT_ID());"
            f"INSERT INTO pre_order_items (pre_order_id, product_id, quantity, unit_price_ore)"
            f" VALUES (LAST_INSERT_ID(), {product_id}, 1, 100);"
        )
    sql("".join(statements))


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    group = parser.add_mutually_exclusive_group(required=True)
    group.add_argument("--count", type=int, help=f"orders to add (1-{MAX_COUNT})")
    group.add_argument("--cleanup", action="store_true", help="remove the seeded data")
    args = parser.parse_args()

    cleanup()
    if args.cleanup:
        print("Seeded orders removed.")
        return
    if not 1 <= args.count <= MAX_COUNT:
        sys.exit(f"--count must be 1-{MAX_COUNT}")
    seed(args.count)
    print(f"Seeded {args.count} undelivered orders ({ORDER_NUMBER_PREFIX}-1..{args.count}). "
          f"Remove with --cleanup.")


if __name__ == "__main__":
    main()
