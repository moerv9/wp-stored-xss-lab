#!/bin/sh
# One-shot provisioner: installs WordPress and seeds the lab with RANDOM loot.
# No secret is ever written to a committed file — everything lives in the DB.
set -e
cd /var/www/html

echo "[provision] waiting for wp-config.php ..."
i=0
until [ -f wp-config.php ]; do
  i=$((i + 1))
  [ "$i" -gt 60 ] && echo "[provision] wp-config.php never appeared — aborting." && exit 1
  sleep 3
done

# Wait for the DB using PHP's mysqli (the `wp db *` commands need the mysql
# client binary, which this image does NOT ship — so we probe directly).
echo "[provision] waiting for database ..."
until php -r 'mysqli_report(MYSQLI_REPORT_OFF); exit(@mysqli_connect("db","wp","wp","wordpress") ? 0 : 1);' 2>/dev/null; do
  sleep 3
done

# random hex of length $1
rnd() { tr -dc 'a-f0-9' < /dev/urandom | head -c "$1"; }

if wp core is-installed --allow-root >/dev/null 2>&1; then
  echo "[provision] WordPress already installed — leaving core as-is."
else
  echo "[provision] installing WordPress ..."
  wp core install --allow-root \
    --url="http://localhost:8080" \
    --title="Northwind Co. (LAB)" \
    --admin_user="admin" \
    --admin_password="labpass123" \
    --admin_email="admin@lab.test" \
    --skip-email
fi

# Pretty permalinks, so the lab's /wp-json/... routes resolve (plain permalinks 301 them).
wp rewrite structure '/%postname%/' --hard --allow-root
wp rewrite flush --hard --allow-root

# Seed the lab once (idempotent — runs even if core was installed some other way).
if [ "$(wp option get oc_lab_seeded --allow-root 2>/dev/null)" = "1" ]; then
  echo "[provision] lab already seeded — nothing to do."
  exit 0
fi

STRIPE="sk_live_oc_$(rnd 16)"
BREAKGLASS="Winter-$(rnd 6)"
PAYOUT="OC-PAYOUT-$(rnd 10)"

# --- loot #1: payment key on an admin-only page; payout token is what it unlocks ---
wp option update oc_stripe_key   "$STRIPE" --allow-root
wp option update oc_payout_token "$PAYOUT" --allow-root

# --- attacker foothold: a deliberately limited Contributor ---
wp user create contributor contributor@lab.test \
  --role=contributor --user_pass="contributor" --allow-root

# --- loot #3: break-glass creds that really work, hidden in an admin-only private post ---
wp user create superadmin superadmin@lab.test \
  --role=administrator --user_pass="$BREAKGLASS" --allow-root
wp post create --allow-root \
  --post_type=post --post_status=private --post_author=1 \
  --post_title="Admin recovery — DO NOT PUBLISH" \
  --post_content="Lock-out insurance: break-glass admin is 'superadmin' / '${BREAKGLASS}'. Rotate quarterly."

wp plugin activate vuln-meta-demo --allow-root

wp option update oc_lab_seeded 1 --allow-root

echo "[provision] DONE."
echo "[provision]   admin:        admin / labpass123"
echo "[provision]   contributor:  contributor / contributor"
echo "[provision]   loot is random per container — that's the point."
