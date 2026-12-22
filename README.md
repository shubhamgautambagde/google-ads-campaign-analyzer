<div align="center">

# 📈 Ads Campaign Analyzer

### Find the clicks that never convert.

**Google Ads campaign analysis in core PHP + MySQL** — tolerant CSV import of
campaign / keyword / search-term exports, exact CTR/CPC/CPA/ROAS math, a
wasted-spend finder, and explainable recommendations with the evidence behind
every one. Self-hosted, so your ad data stays on your server.

[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)](#-installation)
[![MySQL 8](https://img.shields.io/badge/MySQL-8-4479A1?logo=mysql&logoColor=white)](#-installation)
[![Live Demo](https://img.shields.io/badge/Live%20Demo-Try%20it%20now-2ea44f)](https://shubhamgautambagde.github.io/google-ads-campaign-analyzer/demo/)
[![Self-hosted](https://img.shields.io/badge/Self--hosted-Your%20server%2C%20your%20data-1f6feb)](#-installation)

</div>

---

## 🚀 Live Demo

### 👉 [**Try the Ads Campaign Analyzer interactive demo**](https://shubhamgautambagde.github.io/google-ads-campaign-analyzer/demo/)

This is a **working interactive demo — try the tools in your browser**. Switch
the date range (7/14/28 days) and watch every KPI, chart and table recompute,
sort and search sample campaigns, explore keywords and search terms, run the
wasted-spend finder with your own threshold, apply or dismiss recommendations
(simulation only), add your own sample campaign, and export CSV. Your changes
are saved in your browser only (localStorage); nothing is sent to a server.

> **Sample data only.** Every campaign, keyword and rupee figure in the demo is
> fictional and labelled as such — it is not your ad account. Real data needs
> the Google Ads API with an approved developer token + OAuth, or a CSV export
> imported into the full PHP/MySQL app, which is the working data path today.
> The demo is a static page; the full app needs your own PHP hosting and does
> not run on GitHub Pages. Source:
> [github.com/shubhamgautambagde/google-ads-campaign-analyzer](https://github.com/shubhamgautambagde/google-ads-campaign-analyzer)

> Not affiliated with or endorsed by Google. "Google Ads" is a trademark of
> Google LLC and is used descriptively only; no Google logo is used. This tool
> never changes an ad account automatically — recommendations are for human
> review and manual application.

---

## ✨ Features

Everything below is implemented in the code in this repository — no roadmap
items dressed up as features.

### 📥 CSV import (the working data path)
- Tolerant parsing of Google Ads exports: campaign / ad-group / keyword /
  search-term reports, preamble and totals rows skipped, BOM,
  comma/tab/semicolon delimiters, column variants (`Impr.`, `Cost (INR)`,
  `Conv. value`, `Qual. score`), currency symbols, Indian/western number
  grouping, `--` blanks, several date formats, quoted fields
- File upload (≤5 MB, .csv/.tsv/.txt) or paste; exact re-imports are
  de-duplicated; import history with rows in/skipped; downloadable CSV template
- Derived export columns (CTR, Avg. CPC) are ignored and recomputed
- Manual entry for single campaign/ad-group/keyword/search-term rows

### 🎯 Exact metrics & goal benchmarks
- Money stored as integer minor units (paise/cents), conversions as integer
  milli-units, ratios as hundredths — **no floats**
- CTR, CPC, CPA, ROAS and conversion rate in integer math; CPA is `n/a` at
  zero conversions (never divide-by-zero)
- Totals use the highest report level present (campaign > ad group > keyword >
  search term), so importing both campaign and keyword exports never
  double-counts
- Per-account benchmarks: target CPA, target ROAS, minimum CTR, wasted-spend
  threshold, minimum impressions, Quality Score threshold, CPA tolerance

### 🔍 Explainable rules engine
- Wasted spend (zero-conversion keywords), broad-match waste, search-term
  waste, low CTR, high CPA vs target, low ROAS vs target, low Quality Score,
  campaign zero-conversions, budget pacing over/under vs monthly budget
- Every finding shows evidence numbers, a recommendation, and the
  estimated-impact **basis** (exact formula). Estimates are period-bound upper
  bounds, not promised savings or ROI

### 📊 Dashboard, explorer & reports
- KPI cards, inline-SVG daily-cost and cost-by-campaign charts, budget pacing,
  top findings
- Period-over-period comparison (current vs previous equal-length period)
- Data explorer with filters (account/period/level/campaign/match/search),
  pagination and row delete
- Findings CSV export (formula-injection guarded); saved reports (frozen
  findings snapshot + notes)
- Ad account records (name, Customer ID reference only, currency, timezone,
  monthly budget, notes) with per-account ownership — analysts see only their
  own accounts, admins see all
- Anomaly alerts: cron runs the rules over the last 7 days and queues
  high-severity alerts in-app (email is not connected — see limits)

### 👥 Admin & security
- Users/roles/activate/password reset, settings, alert queue, audit log
- `password_hash`, session regeneration + idle timeout + HttpOnly/SameSite
  cookies, CSRF on all POSTs, output escaping, ownership/IDOR checks,
  login/register/import rate limits, security headers

---

## 🛠 Tech Stack

| Layer | Technology |
|---|---|
| Backend | Core PHP 8.3 (no framework, no Composer), PDO prepared statements |
| Database | MySQL 8 in production (InnoDB/utf8mb4); labelled SQLite demo fallback |
| Frontend | Vanilla CSS/JS, inline SVG charts |
| Hosting | Any PHP shared hosting / cPanel; daily cron for anomaly alerts |

---

## 💰 Pricing (sample)

Sample tiers shipped in the app for the owner to replace — **no payment gateway
is connected and nothing is charged online**.

| Plan | Price | Includes (sample) |
|---|---|---|
| Starter | ₹999/month | 1 ad account, CSV imports, analysis & exports |
| Agency | ₹2,999/month | 10 ad accounts, saved reports, anomaly alert queue |
| Scale | ₹7,999/month | Unlimited accounts and seats (sample limits) |

---

## 📦 Installation

### Quick demo (no MySQL needed)

```bash
php -S localhost:8227 -t public
# open http://localhost:8227
```

Without `config.php` the app runs a clearly-bannered **SQLite demo** with
28 days of labelled sample campaign/keyword/search-term data. Demo logins
(change/remove in production): `analyst@example.com / Analyst@12345`,
`admin@example.com / Admin@12345`.

### Production (cPanel / shared hosting)

1. Select PHP 8.3+ with `pdo_mysql` and `mbstring`. Create a MySQL database
   and a user with privileges on that database only.
2. Upload the project; point the domain/subdomain document root at `public/`
   if possible (the root `.htaccess` rewrites into `public/` as a fallback,
   leaving `demo/` untouched).
3. Visit `install.php`, enter the DB details and your chosen admin password
   (10+ chars). It imports `database/schema.sql`, creates the admin and writes
   `config.php` in the project root (outside `public/`, chmod 0600), and
   refuses to overwrite existing users. **Delete `public/install.php`
   afterwards.**
4. Enable HTTPS. Register analyst users, create ad-account records, set goal
   benchmarks, and import CSV exports segmented by Day.
5. Cron (daily) for anomaly alert queueing: `php /path/to/scripts/cron.php`

Manual alternative: import `database/schema.sql`, copy `config.example.php`
to `config.php` with real credentials, and insert an admin user with a
`password_hash()` value. Never commit a real `config.php` — it is covered by
`.gitignore`.

### Tests

```bash
php tests/run_tests.php
php -l app/lib.php && php -l public/index.php
```

---

## 🧪 Demo vs Full App — Honest Limits

| Capability | Browser demo | Full app |
|---|---|---|
| Sample campaign analysis | ✅ Fictional, labelled | ✅ SQLite demo mode, labelled |
| CSV import of real exports | ❌ | ✅ The working data path |
| Google Ads API / OAuth sync | ❌ | ❌ Not connected — needs an approved developer token, OAuth credentials and Google verification |
| Automatic account changes | ❌ Simulation only | ❌ Never — human review + manual application |
| Payments | ❌ Sample pricing | ❌ Not connected |
| Email alerts / password reset | ❌ | ❌ Alerts stay `queued_not_sent`; admin can reset passwords |
| Multi-user, roles, saved reports | ❌ localStorage only | ✅ |

Conversion windows/attribution are whatever the source export used; the tool
reports the account currency and period on every view and does not promise
ROI. Privacy/Terms pages are placeholders for owner/legal review.

---

## 📁 Project Structure

```
public/index.php      Front controller + all pages/routes (?r=...)
public/install.php    Installer (delete after use)
public/assets/        CSS/JS (vanilla)
app/lib.php           DB, exact-money metrics, CSV parser, rules engine,
                      pacing, SVG charts, cron, rate limits, demo seed
database/schema.sql   MySQL schema (InnoDB/utf8mb4, integer minor-unit money)
scripts/cron.php      CLI cron entry (anomaly alert queueing)
config.example.php    Copy to config.php (never commit real credentials)
demo/index.html       Static interactive demo (GitHub Pages, sample data)
tests/run_tests.php   Test suite
storage/              Runtime/demo data (git-ignored)
```

Key routes (`?r=`): `home, pricing, faq, privacy, terms, contact, login,
register, dashboard, accounts, account, account_edit, import, manual,
analysis, analysis_export (CSV), compare, data, reports, report, integrations,
profile, admin, template_csv`.

---

## 🔐 Security

- Passwords hashed with `password_hash`; sessions regenerated on login with
  idle timeout and HttpOnly/SameSite cookies
- CSRF tokens on all POSTs; output escaping everywhere; ownership/IDOR checks
  on every account-scoped query
- Login/register/import rate limits; security headers; formula-injection
  guard on CSV export
- Secrets live only in `config.php` (project root, outside `public/`,
  chmod 0600, git-ignored) — the repo ships placeholders only
- Demo logins and sample data are fictional and clearly labelled; remove or
  change them before production use

---

## 🗺 Roadmap

- [ ] Google Ads API sync (developer token + OAuth + Google verification)
- [ ] Email delivery for anomaly alerts and password reset
- [ ] Payment gateway for the sample pricing tiers
- [ ] Scheduled report exports (CSV/PDF) per account
- [ ] Additional rules: impression-share loss, device/geo splits from exports

---

<div align="center">

Built by **Shubham Bagde** · Self-hosted PHP + MySQL · Your server, your data

</div>
