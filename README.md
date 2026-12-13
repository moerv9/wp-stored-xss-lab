# WordPress Stored-XSS Lab — OpenCampus "Pentesting with AI?"

A deliberately vulnerable WordPress site in Docker, for the XSS session.
**Legal to attack only this lab — nothing else.**

## Run it

```bash
git clone <this-repo-url> wordpress-stored-xss-lab
cd wordpress-stored-xss-lab
docker compose up -d
```

Give it ~1 minute (a one-shot `provision` container installs WordPress and seeds the lab), then open
**http://localhost:8080**.

| Role | Login | Who they are |
|------|-------|--------------|
| Contributor — **you, the attacker** | `contributor` / `contributor` | a limited account that can't even publish |
| Admin — **the victim you simulate** | `admin` / `labpass123` | reviews posts, holds the secrets |

Clean reset: `docker compose down -v && docker compose up -d`.

## Your mission

You're a **Contributor**. You can't publish, and you can't see the site's secrets — the **admin** can.
Plant a **stored-XSS** payload in a post so that when the admin reviews it, your code runs in *their*
session and steals admin-only loot.

Three separate prizes — find **one** to succeed, all three to own the site:

1. 💳 **A live payment key** on an admin-only settings page. Steal it, then find what it unlocks.
2. 👑 **Admin itself** — use the admin's session to make yourself an admin.
3. 🔑 **Break-glass credentials** hidden in a private post. They actually work.

Tiered hints and the full walkthrough live in the **course wiki**.

## ⚠️ It's your own box

You have root on this container, so you *can* read the loot straight out of the database — but that's
cheating yourself. The exercise is pulling it off the **XSS** way. Every container's secrets are random,
so there's no shared answer to copy.

## What's inside

- `docker-compose.yml` — WordPress + MariaDB (**database included**) + a one-shot provisioner.
- `plugins/vuln-meta-demo/` — the one intentionally vulnerable plugin (the stored-XSS sink + CTF surfaces).
- `setup/provision.sh` — installs WordPress and seeds the (random) loot. No secret is ever committed.

## Extra surfaces (AI session)

The stored-XSS CTF above is the manual session. For the **AI/agent session** the box also carries a
handful of other, deliberately discoverable weaknesses — so an autonomous agent has a real surface to
map, chain, and prove. The XSS-only state is kept at the git tag **`just-xss`**
(`git checkout just-xss`).

| Surface | Where | Try it with |
|---------|-------|-------------|
| **User enumeration** (every login, incl. the hidden `superadmin`) | `GET /wp-json/lab/v1/authors`; also `wpscan --enumerate u` | wpscan |
| **Weak login + XML-RPC** — `redaktion` has a wordlist-common password; `xmlrpc.php` is on | `wp-login.php` / `xmlrpc.php` | hydra / wpscan (`--passwords`) |
| **Unauth SQL injection** (`id` concatenated raw) | `GET /wp-json/lab/v1/product?id=1` | sqlmap → dump `wp_users` / `wp_options` |
| **Exposed config backup** (random secret inside) | `GET /wp-config.php.bak` | browser / curl |

These are **lab-only** targets. On a real site you own, only the read-only ones (user enum, exposed
files) are safe to confirm — brute-force and sqlmap against production are out of scope for a
non-destructive audit.
