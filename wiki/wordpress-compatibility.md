# WordPress Compatibility, Roadmap & Security Audits

> Part of the [PressVitals Site Auditor LLM Wiki](index.md).

## 1. Compatibility Overview

PressVitals Site Auditor supports WordPress versions from **6.0 through 7.1.5 (Current Stable)** and is proactively audited against **WordPress 7.2 RC1** (scheduled release: December 8, 2026).

Local multi-version Docker environments in [`docker-compose.yml`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/docker-compose.yml) validate both **forward compatibility** and **proactive update-required alerts** across current, pre-release, and outdated branches:

| Container | Port | Image | Purpose | Expected `core_update_available` Verdict |
| :--- | :---: | :--- | :--- | :--- |
| `wp-next` | `8072` | `wordpress:beta` (WP 7.2 RC) | Forward compatibility with WP 7.2 RC | `PASS` |
| `wp-latest` | `8083` | `wordpress:7.1.5-php8.3-apache` | Current stable & security-patched baseline | `PASS` |
| `wp-71-outdated` | `8071` | `wordpress:7.1.4-php8.3-apache` | Unpatched point release (`7.1.4 → 7.1.5`) | `FAIL` (urgent security update) |
| `wp-70` *(compat)* | `8070` | `wordpress:7.0-php8.3-apache` | Previous branch (`7.0.x`) | `WARN` (if `7.0.9`) / `FAIL` (if `< 7.0.9`) |
| `wp-69` *(compat)* | `8069` | `wordpress:6.9-php8.2-apache` | Abilities API baseline (`6.9.x`) | `WARN` (if `6.9.12`) / `FAIL` (if `< 6.9.12`) |
| `wp-68` *(compat)* | `8068` | `wordpress:6.8-php8.2-apache` | Bcrypt baseline (`6.8.x`) | `WARN` (if `6.8.12`) / `FAIL` (if `< 6.8.12`) |
| `wp-legacy` *(compat)* | `8074` | `wordpress:6.0-php7.4-apache` | Minimum supported (`Requires at least: 6.0`) | `FAIL` (legacy branch + PHP 7.4 EOL) |
| `wp-ionos` *(compat)* | `8084` | `.docker/ionos` | Decoupled Web PHP 8.3 vs CLI PHP 8.0 | `WARN` differential runtime |

---

## 2. WordPress 6.8 – 7.2 Roadmap & Security Audit (Verified 2026-11-19)

| WordPress Shift / Advisory | Impact Analysis & Mitigation in PressVitals | Status |
| :--- | :--- | :---: |
| **WP 7.1.5 (20 fixes, Nov 18, 2026) & 7.1.4 (22 fixes, Oct 28, 2026)** | `check_core_update_available()` enforces a filterable minimum security-patched map (`pvsa_wp_core_min_secure_versions`: `6.8→6.8.12`, `6.9→6.9.12`, `7.0→7.0.9`, `7.1→7.1.5`), flagging unpatched installs as `FAIL` even before `update_core` refreshes. | PASS |
| **Core Auto-Updates for Urgent Patches (7.0.2 wp2shell, 7.1.4, 7.1.5)** | Added `core_auto_updates_enabled` probe (Security, Tier 2) to alert when `AUTOMATIC_UPDATER_DISABLED` or `WP_AUTO_UPDATE_CORE === false` blocks minor security auto-updates. | PASS |
| **ImageMagick + Ghostscript RCE (`CVE-2026-65640`, WP 7.0.4)** | Added `imagick_ghostscript_policy` probe (Security, Tier 2) inspecting `Imagick::queryFormats()` for exposed `PS`/`EPS`/`PDF`/`XPS` delegates. | PASS |
| **XML-RPC Batched Pingback DoS (WP 7.1.5)** | Enhanced `xmlrpc_status` warning detail to highlight batched pingback DoS alongside brute-force amplification. | PASS |
| **Abilities API (WP 6.9+)** | Added conditional [`includes/class-pvsa-abilities.php`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/includes/class-pvsa-abilities.php) registering read-only `pressvitals/get-health` and `pressvitals/run-audit` abilities (gated by `manage_options`) when `wp_register_ability()` exists. | PASS |
| **WP 7.2 RC1 (Dec 8, 2026)** | Zero Dashicons dependencies (all inline SVGs), zero custom Gutenberg blocks affected by iframed editor / React 19, no dependency on the reverted Secrets API (postponed to WP 7.3). | PASS |
| **Bcrypt Password Hashing (WP 6.8+)** | Audited via `password_hashes_modern` probe. | PASS |
| **Modern Image Formats (WP 6.5+ / 7.1 Client-Side Media)** | Audited via `modern_image_formats` probe (WebP/AVIF). | PASS |

---

## 3. CI Matrix Coverage (`.github/workflows/tests.yml`)

- **PHP versions:** `7.4`, `8.0`, `8.2`, `8.3`, `8.4`
- **WordPress versions:** `6.3`, `6.4`, `6.5`, `6.6`, `6.7`, `6.8`, `6.9`, `7.0`, `7.1`, `latest`, `nightly`
- **GitHub Actions runtime:** Updated to `actions/checkout@v5` (Node 24 native, eliminating Node 20 deprecation warnings).
