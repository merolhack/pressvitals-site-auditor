# PressVitals Site Auditor — Change Log & Development Journal

## 2026-12-31: PHP 8.3 EOL Horizon (2027-12-31) Audit, Docker & CI Hardening (2 Iterations, Local Only)

### Summary
Completed 2 autonomous audit/fix iterations targeting PHP 8.3 security EOL (`2027-12-31`). Fixed a critical 1-year-early EOL table bug in `includes/class-pvsa-engine.php` (`8.3` was `2026-12-31`, now `2027-12-31`; added `8.5 => 2029-12-31`), upgraded CI linters (`code-quality.yml`) from EOL PHP `7.4`/`8.1` to `8.3`, added PHP `8.5` to `tests.yml`, upgraded `.docker/stacks/` base images from PHP `8.2`/`lsphp81` to `8.3`/`lsphp83`, removed deprecated `~E_STRICT` from all 5 `php.ini` files, and added `HEALTHCHECK` to all 7 Dockerfiles. Added `test_php_eol_horizon_uses_official_four_year_policy()` in `tests/test-engine.php`.

### Verification
- `php -l` on PHP 8.3.38: 9/9 PHP files OK.
- `docker compose config -q`: exit 0 for both `docker-compose.yml` and `.docker/docker-compose.hosting.yml`.
- Cross-validation: `ai-router` → Nvidia NIM (`nemotron-3.5-lightning-30b-a3b`).
- No publish/push/release performed per hard limits.

## 2026-10-27: CI Code Quality #49 Fix — PHPCS Exclusions & Test Runner Standards

### Summary
Resolved GitHub Actions CI failure on the Code Quality workflow (Run #49). The scanner failed with 119 errors and 7 warnings because PHPCS was evaluating `.docker/run-stack-audit.php`, which lacked WPCS indentation (spaces instead of tabs) and file-level docblocks, and was not excluded in `phpcs.xml`.

### Remediation Applied
1. **PHPCS Ruleset Alignment ([`phpcs.xml`](file:///home/merolhack/fl/pressvitals-site-auditor/phpcs.xml))**:
   - Added exclusion patterns for auxiliary development directories: `/\.docker/`, `/bin/`, `/wiki/`.
   - Aligned `phpcs.xml` with `.github/workflows/code-quality.yml` plugin-check exclusions.
2. **WPCS Refactoring of Multi-Stack Runner ([`.docker/run-stack-audit.php`](file:///home/merolhack/fl/pressvitals-site-auditor/.docker/run-stack-audit.php))**:
   - Refactored all inline control structures into braced blocks.
   - Converted indentations from spaces to WordPress-standard tabs.
   - Added full docblocks and `@package` tags for mocked WordPress core functions.
   - Validated direct PHPCS execution against the file: 0 errors, 0 warnings.
3. **Verification**:
   - Local Docker PHPCS: 100% clean (5/5 files scanned, 0 errors, 0 warnings).
   - PHPUnit Suite: 65 tests, 146 assertions, 100% passing.
   - Docker container health: All 4 environments (`wp-71`, `wp-latest`, `wp-mid`, `wp-legacy`) responding HTTP 302 OK.

## 2026-10-26: Release 1.5.4 — Differential PHP Runtime Diagnosis (Web vs CLI/WP-Cron)

### Summary
Resolved runtime version divergence between Web/FPM servers and background CLI/WP-Cron environments. On managed and shared hosting platforms like IONOS Cloud, cPanel, and SiteGround, system CLI default binaries often point to legacy OS PHP versions (e.g., PHP 8.0.30) while the web server runs modern, supported PHP (e.g., PHP 8.3.36). Previously, WP-Cron scheduled checks triggered `[FAIL] Supported PHP version — PHP 8.0.30 is end-of-life`, causing administrative confusion and false alarm alerts.

### Architectural Additions in `PVSA_Engine`
1. **`is_cli_or_cron()`**:
   - Detects background execution via `php_sapi_name() === 'cli'`, `wp_doing_cron()`, and `DOING_CRON`.
   - Filterable via `pvsa_is_cli_or_cron`.
2. **`record_web_php_version()`**:
   - Automatically writes current `PHP_VERSION` into transient `pvsa_web_php_version` (TTL: 7 days) during standard web request lifecycle (admin, REST, frontend).
   - Skips writing when in background context or when cached value already matches.
3. **`get_detected_web_php_version()`**:
   - Reads `pvsa_web_php_version` transient.
   - Falls back to non-blocking HTTP HEAD request to `home_url('/')` inspecting `X-Powered-By` header when in CLI/Cron context without cached transient.
   - Filterable via `pvsa_detected_web_php_version`.
4. **Intelligent Differential Diagnosis in `check_php_version()`**:
   - Distinguishes between Web and CLI states when running in background with mismatched runtimes.
   - Emits `warn` (instead of critical failure) when Web PHP is modern and supported but CLI is EOL, instructing the administrator to update their crontab binary path.
   - Preserves critical `fail` when Web PHP itself is EOL or when both runtimes are EOL.


## 2026-10-26: Production Audit & Field Inspection (dqro.mx & freelancemexico.com.mx)

### Summary
Conducted end-to-end live field audit of PressVitals Site Auditor v1.5.4 across two distinct hosting architectures:
1. **IONOS Cloud WAAS (`https://dqro.mx`)**:
   - Total probes: 60 (Verdict: `WARN`, 55 PASS, 5 WARN, 0 FAIL).
   - Validated that the runtime decoupling architecture eliminated the crontab false positive `[FAIL]`.
   - Identified 5 legitimate operational warnings: `env_file_on_disk`, `object_cache` (no Redis/Memcached), `password_hashes_modern` (1 legacy hash), `php_hardening` (`expose_php` enabled), and `php_version` (preventive EOL notice for PHP 8.3 nearing Dec 2026).
2. **HostGator Shared cPanel (`https://freelancemexico.com.mx`)**:
   - Total probes: 60 (Verdict: `WARN` / transient `FAIL` during automated plugin update, 49 PASS, 10 WARN, 1 transient FAIL).
   - Diagnosed transient `https_home` HTTP 503 caused by `.maintenance` file written during a background plugin update.
   - Identified and analyzed the `orphaned_tables` warning (93 tables) as a manageable false positive resulting from HivePress, WooCommerce, and Action Scheduler custom schemas. Documented the `pvsa_known_tables` filter solution.
   - Verified that other warnings (`db_prefix_customized`, `table_collation`, `table_storage_engine`, `php_hardening`) are true positives reflecting shared hosting defaults and historical migrations.


## 2026-10-26: False-Positive Remediation & Multi-Hosting DevOps Test Matrix

### Summary
Engineered core fixes for field false positives identified during production audits on IONOS and HostGator, and established an extensive multi-hosting Docker matrix testing environment simulating top shared and dedicated hosting providers.

### False-Positive Fixes Applied to `PVSA_Engine`
1. **Scheduled Maintenance Detection in `check_https_home()`**:
   - Detects `wp_is_maintenance_mode()` and `.maintenance` files during HTTP 503 responses.
   - Automatically converts transient update-window errors from `fail` to `warn`, avoiding false downtime alarms.
   - Filterable via `pvsa_is_maintenance_mode`.
2. **Active Plugin Schema Auto-Discovery in `check_orphaned_tables()`**:
   - Implemented `get_active_plugin_table_prefixes()` detecting 9 major plugin ecosystems: Action Scheduler (`actionscheduler_`), WooCommerce (`woocommerce_`, `wc_`), HivePress (`hp_`), Yoast SEO (`yoast_`), Rank Math (`rank_math_`), Wordfence (`wf`), Redirection (`redirection_`), WPForms (`wpforms_`), and Elementor (`e_`).
   - Extended `pvsa_known_tables` to support wildcard patterns (`*`), base names without prefix, and added `pvsa_known_table_prefixes` filter.
   - Eliminates false warnings on sites running standard multi-table plugins.
3. **Plugin Description & Readme Update**:
   - Updated plugin metadata in `pressvitals-site-auditor.php` and `readme.txt` to highlight battle-tested verification across IONOS Cloud (WAAS) and HostGator (cPanel).

### Multi-Hosting Docker Matrix (`.docker/docker-compose.hosting.yml`)
Generated complete infrastructure configurations covering:
- **Shared Stacks**: cPanel Classic (`Apache 2.4 + PHP 8.2 + MySQL 8.0`), High-Performance LEMP (`Nginx + PHP-FPM 8.2 + MariaDB 10.11`), and OpenLiteSpeed (`LSPHP 8.1 + MariaDB 10.6`).
- **Dedicated Stacks**: LAMP Dedicated (`Apache 2.4 + PHP 8.3 + MySQL 8.0`), LEMP Dedicated (`Nginx + PHP-FPM 8.3 + MariaDB 11.4`), and WordPress Optimized (`Nginx + PHP-FPM 8.2 + MariaDB 10.11 + Redis 7.2`).
- **Community Stacks**: `vagkaefer/php-to-cpanel-website` and `wellwelwel/php:8-shared-based`.
- **Test Suite Results**: PHPUnit expanded to 65 tests (146 assertions, 100% pass) and PHPCS 100% clean.

### Strict Post-Release Docker Cleanup Policy
- Formatted and enforced Step 10 in the official release workflow:
  1. `docker compose down -v` across all shared/dedicated/community profiles.
  2. Total disk space reclamation: `docker rmi` of ephemeral stack images, `docker container prune -f`, `docker image prune -f`, and `docker builder prune -a -f`.
- Integrated strict requirement into `AGENTS.md` and `wiki/wordpress-org-and-releases.md`.




---

## [2026-11-18] Ingestion | REST API Separation (`/health`), `pvsa_report_http_status` Filter & Deprecation Roadmap (v1.6.0)
- **Trigger:** RFC 9110 REST best-practices review following production `dqro.mx` HTTP 503 handling on `/report`.
- **New Modular Wiki Page:** Created [`wiki/rest-api-and-monitoring.md`](rest-api-and-monitoring.md) documenting `/ping`, `/health?fail_on=fail|warn`, `/report?always_200=1`, diagnostic headers (`X-PVSA-*`, `X-PVSA-Deprecation`, `Cache-Control: no-store`), `pvsa_report_http_status` filter, and the 1.6.0 → 2.0.0 migration roadmap.
- **Cross-References Updated:** Linked from `wiki/index.md`, `wiki/architecture.md`, and `wiki/wordpress-org-and-releases.md`.
- **Code & Tests:** Implemented `/health`, `pvsa_report_http_status`, `Cache-Control: no-store`, and `X-PVSA-Deprecation` in `includes/class-pvsa-rest.php`; expanded `tests/test-rest.php` and synchronized `README.md` + `readme.txt` for v1.6.0.

---

## [2026-11-19] Ingestion | WordPress 6.8–7.2 Roadmap Audit, Core Security Probes & Abilities API
- **Research & Security Alignment:** Audited WordPress 6.8–7.1.5 security advisories (7.0.2 wp2shell, 7.0.4 Imagick/Ghostscript CVE-2026-65640, 7.1.4 RCE in updater, 7.1.5 20-fix release) and WP 7.2 RC1 roadmap (including Secrets API deferral to 7.3).
- **Engine & Abilities Additions:** Added offline/micro-patch security enforcement to `check_core_update_available()`, added `core_auto_updates_enabled` and `imagick_ghostscript_policy` probes, strengthened `xmlrpc_status`, and introduced conditional WP 6.9+ Abilities API support in `includes/class-pvsa-abilities.php`.
- **Docker & CI Matrix:** Modernized `docker-compose.yml` (`wp-latest` 7.1.5, `wp-next` 7.2 RC, `wp-71-outdated` 7.1.4, plus `--profile compat` for 7.0, 6.9, 6.8, 6.0, ionos) and added WP 6.8/6.9 + `actions/checkout@v5` to GitHub Actions.
- **Wiki Sync:** Updated `wiki/wordpress-compatibility.md`, `wiki/architecture.md`, `wiki/tools-and-operations.md`, `wiki/index.md`, and `HISTORY.md`.

## 2026-12-31 — Passive-Income Validation (Gemini Notebook, Local Only)
- Prompt saved: `wiki/passive-income-validation-prompt.md`
- Actual Notebook response saved: `wiki/passive-income-validation-response.md` (17371 chars, Notebook ID `pressvitals-site-auditor-priva`).
- Private Notebook only; no purchases, publishing, pushing, or submissions.
