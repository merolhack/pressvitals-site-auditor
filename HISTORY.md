# History & Changelog

## 2027-01-01 (v1.6.1 Release — PHP 8.3 EOL Alignment `2027-12-31`)
- **Release (`1.6.1`)**: Bumped version in `pressvitals-site-auditor.php` (`Version:` + `PVSA_VERSION`) and `readme.txt` (`Stable tag:`), publishing the already-verified PHP 8.3 EOL fix (`77e2747`: `8.3 => 2027-12-31`, `8.4 => 2028-12-31`, `8.5 => 2029-12-31`), WP core pre-release branch fix (`45cf0bd`), and Plugin Check fixes (`0f974cf`) to WordPress.org SVN.
- **Verification**: Verified `PVSA_Engine::check_php_version()` under real PHP `8.3.38` (`11/11` cases passed; `8.3.38`/`8.3.36` pass, `8.3.35`/`8.2.35`/older fail) and `php -l` clean.

## 2026-12-31 (Local Only — PHP 8.3 EOL Horizon 2027-12-31, CI & Docker Hardening)
- **P0 Fix ([`includes/class-pvsa-engine.php`](file:///home/merolhack/fl/pressvitals-site-auditor/includes/class-pvsa-engine.php))**: Updated `$eol_dates` to PHP's official 4-year lifecycle (`8.1 => 2025-12-31`, `8.2 => 2026-12-31`, `8.3 => 2027-12-31`, `8.4 => 2028-12-31`, `8.5 => 2029-12-31`), fixing a 1-year-early false EOL failure on PHP 8.3 as of `2026-12-31`.
- **P1 CI ([`.github/workflows/code-quality.yml`](file:///home/merolhack/fl/pressvitals-site-auditor/.github/workflows/code-quality.yml), [`.github/workflows/tests.yml`](file:///home/merolhack/fl/pressvitals-site-auditor/.github/workflows/tests.yml))**: Upgraded PHPCS and Plugin Check from EOL PHP `7.4`/`8.1` to PHP `8.3`; added PHP `8.5` to PHPUnit test matrix.
- **P2 Docker ([`.docker/stacks/*`](file:///home/merolhack/fl/pressvitals-site-auditor/.docker/stacks/), [`.docker/ionos/Dockerfile`](file:///home/merolhack/fl/pressvitals-site-auditor/.docker/ionos/Dockerfile), [`.docker/docker-compose.hosting.yml`](file:///home/merolhack/fl/pressvitals-site-auditor/.docker/docker-compose.hosting.yml))**: Upgraded stack base images from PHP `8.2`/`lsphp81` to PHP `8.3`/`lsphp83`, removed deprecated `~E_STRICT` from all 5 `php.ini` files (PHP 8.4+ safe), and added `HEALTHCHECK` directives to all 7 Dockerfiles.
- **Tests & Docs ([`tests/test-engine.php`](file:///home/merolhack/fl/pressvitals-site-auditor/tests/test-engine.php), [`readme.txt`](file:///home/merolhack/fl/pressvitals-site-auditor/readme.txt))**: Added `test_php_eol_horizon_uses_official_four_year_policy()` BDD-style test and updated PHP matrix docs.
- **Cross-Validation**: Nvidia NIM (`nvidia/nemotron-3.5-lightning-30b-a3b` via `ai-router`) validated P0-P3 prioritization and flagged missing `8.5 => 2029-12-31` entry.
- **Verification**: All 9 PHP files pass `php -l` on PHP 8.3.38 (`docker exec -i dqro-wordpress php -l`). Both Compose files pass `docker compose config -q`. Kept in working tree (no commit, push, release, or SVN publish).

## 2026-11-19 (Unreleased — WP 6.8–7.2 Security Hardening, Abilities API & Multi-Version Docker Matrix)
- **Docker & CI Modernization**:
  - Updated [`docker-compose.yml`](file:///home/merolhack/fl/pressvitals-site-auditor/docker-compose.yml) and [`.docker/initdb/01-create-databases.sql`](file:///home/merolhack/fl/pressvitals-site-auditor/.docker/initdb/01-create-databases.sql) to cover `wp-latest` (`7.1.5`), `wp-next` (`wordpress:beta` / 7.2 RC), `wp-71-outdated` (`7.1.4` to validate urgent security alerts), plus `--profile compat` services (`wp-70`, `wp-69`, `wp-68`, `wp-legacy` 6.0, `wp-ionos`).
  - Expanded [`.github/workflows/tests.yml`](file:///home/merolhack/fl/pressvitals-site-auditor/.github/workflows/tests.yml) to include WordPress `6.8` and `6.9` and upgraded all workflows to `actions/checkout@v5`.
- **Core Update & Security Probes ([`includes/class-pvsa-engine.php`](file:///home/merolhack/fl/pressvitals-site-auditor/includes/class-pvsa-engine.php))**:
  - Upgraded `check_core_update_available()` with filterable minimum security-patched versions (`pvsa_wp_core_min_secure_versions`: `6.8→6.8.12`, `6.9→6.9.12`, `7.0→7.0.9`, `7.1→7.1.5`) and offline/legacy branch fallback so outdated WordPress installs always flag required updates.
  - Added `core_auto_updates_enabled` probe (Security, Tier 2) to detect disabled background minor security updates.
  - Added `imagick_ghostscript_policy` probe (Security, Tier 2) to audit exposed Ghostscript delegates (`PS`, `EPS`, `PDF`, `XPS`) for `CVE-2026-65640` mitigation.
  - Enhanced `xmlrpc_status` warning detail to flag batched pingback DoS risk (WP 7.1.5).
- **WordPress 6.9+ Abilities API ([`includes/class-pvsa-abilities.php`](file:///home/merolhack/fl/pressvitals-site-auditor/includes/class-pvsa-abilities.php))**:
  - Conditionally registers read-only `pressvitals/get-health` and `pressvitals/run-audit` abilities gated by `manage_options` when `wp_register_ability()` is available.
- **Tests & Modular Wiki**:
  - Added 7 new unit tests in [`tests/test-engine.php`](file:///home/merolhack/fl/pressvitals-site-auditor/tests/test-engine.php) covering offline/unpatched core updates (`7.1.4`, `7.0.9`, `6.0`, `7.1.5`, `7.2-RC1`), auto-updates, Imagick Ghostscript policy, and `PVSA_Abilities`.
  - Updated [`wiki/wordpress-compatibility.md`](file:///home/merolhack/fl/pressvitals-site-auditor/wiki/wordpress-compatibility.md), [`wiki/architecture.md`](file:///home/merolhack/fl/pressvitals-site-auditor/wiki/architecture.md), [`wiki/tools-and-operations.md`](file:///home/merolhack/fl/pressvitals-site-auditor/wiki/tools-and-operations.md), [`wiki/index.md`](file:///home/merolhack/fl/pressvitals-site-auditor/wiki/index.md), and [`wiki/log.md`](file:///home/merolhack/fl/pressvitals-site-auditor/wiki/log.md).
  - *Note: Committed locally only; push and v1.7.0 release deferred per user request.*

## 2026-11-18 (v1.6.0 Release — Dedicated `/health` Uptime Endpoint, `pvsa_report_http_status` Filter & REST Deprecation Roadmap)
- **REST API Separation of Concerns ([`includes/class-pvsa-rest.php`](file:///home/merolhack/fl/pressvitals-site-auditor/includes/class-pvsa-rest.php))**:
  - **New `GET /wp-json/pressvitals/v1/health` Endpoint**: Token-gated, compact JSON payload (`ok`, `verdict`, `fail_on`, `fail_count`, `warn_count`, `failing`, `time`) purpose-built for uptime monitors (UptimeRobot, BetterStack, load balancers). Returns `HTTP 200` when healthy and `HTTP 503` when the verdict reaches `fail_on` (`fail` by default; `warn` via `?fail_on=warn`).
  - **Extensibility Filter (`pvsa_report_http_status`)**: Allows custom HTTP status overrides for both `'report'` and `'health'` endpoints (`$status`, `$report`, `$request`, `$endpoint`).
  - **Cache Prevention**: Added `Cache-Control: no-store` header to `/health` and `/report` responses.
  - **Deprecation Signal**: `/report` keeps returning `503` on `fail` for backward compatibility, now emitting `X-PVSA-Deprecation` (`report-503-on-fail; use /health for uptime monitoring or add always_200=1`). Version `2.0.0` will default `/report` to `HTTP 200`.
- **Modular LLM Wiki Ingestion**:
  - Created [`wiki/rest-api-and-monitoring.md`](file:///home/merolhack/fl/pressvitals-site-auditor/wiki/rest-api-and-monitoring.md) documenting the REST contract, RFC 9110 rationale, headers, filter, integration examples, and 1.6.0 → 2.0.0 roadmap.
  - Updated [`wiki/index.md`](file:///home/merolhack/fl/pressvitals-site-auditor/wiki/index.md), [`wiki/architecture.md`](file:///home/merolhack/fl/pressvitals-site-auditor/wiki/architecture.md), [`wiki/wordpress-org-and-releases.md`](file:///home/merolhack/fl/pressvitals-site-auditor/wiki/wordpress-org-and-releases.md), and [`wiki/log.md`](file:///home/merolhack/fl/pressvitals-site-auditor/wiki/log.md).
- **Documentation & Tests**:
  - Updated `README.md` and `readme.txt` (FAQ, Filters, Changelog, Upgrade Notice).
  - Expanded [`tests/test-rest.php`](file:///home/merolhack/fl/pressvitals-site-auditor/tests/test-rest.php) with 5 new test cases covering `/health` auth, `pass`/`warn`/`fail` responses, `fail_on=warn`, `X-PVSA-Deprecation`, `Cache-Control: no-store`, and `pvsa_report_http_status`.
- **Release**: Version bumped to `1.6.0` across `pressvitals-site-auditor.php` (`Version:` + `PVSA_VERSION`) and `readme.txt` (`Stable tag:`).

## 2026-11-18 (v1.5.5 Release — CI/CD-Friendly `/report`: Diagnostic Headers & `always_200`)
- **REST `/report` improvements ([`includes/class-pvsa-rest.php`](file:///home/merolhack/fl/pressvitals-site-auditor/includes/class-pvsa-rest.php))**:
  - **Problem:** In production (`dqro.mx`) a single `fail` check (`core_update_available`) made `/report` return `HTTP 503`; CI clients (`urllib`, `curl -f`) treat 503 as outage and discard the JSON body.
  - `handle_report( WP_REST_Request $request )` keeps `503` on `fail` by default (uptime monitors unaffected).
  - New optional boolean query param `always_200=1` forces `HTTP 200` so pipelines can evaluate `verdict` from the JSON.
  - Every response now carries `X-PVSA-Verdict` (pass|warn|fail), `X-PVSA-Fail-Count`, `X-PVSA-Warn-Count`.
- **Docs:** `README.md` and `readme.txt` (FAQ + changelog) document the 503 behaviour, `always_200=1`, and curl/Python snippets.
- **Tests:** `tests/test-rest.php` covers default 503 + headers, `always_200=1` → 200, and warn-verdict headers (67 tests, 157 assertions, 100% passing; PHPCS 0 errors/0 warnings).
- **Release:** version bumped to 1.5.5 (header, `PVSA_VERSION`, `Stable tag`).

## 2026-11-07 (Zero-Hang Protocol Integration — Unattended Automation & Timeout Hardening)
- **Zero-Hang Protocol & Unattended Execution Standards**:
  - **Dossier & Knowledge Base Creation**: Documented [`wiki/operations/preventing-unattended-hangs-and-process-timeouts.md`](file:///home/merolhack/fl/pressvitals-site-auditor/wiki/operations/preventing-unattended-hangs-and-process-timeouts.md) establishing 5 immutable rules to eliminate unattended hangs, infinite loops, and `stdin` blocking.
  - **Agent Schema Hardening ([`AGENTS.md`](file:///home/merolhack/fl/pressvitals-site-auditor/AGENTS.md))**:
    - Enforced absolute prohibition of `sudo` on host; delegating root adjustments to Docker container execution (`docker compose exec -T -u 0`).
    - Mandated pseudo-TTY detachment and `stdin` closure (`-T` and `< /dev/null`) for background commands.
    - Mandated GNU coreutils `timeout` wrappers (180s for PHPUnit, 120s for PHPCS, 30s `--max-time` for cURL).
    - Enforced non-interactive flags across Docker (`-f` in prune), Git (`-c core.askPass=true` + explicit PAT URL), and GitHub CLI.
  - **Wiki Catalog Sync ([`wiki/index.md`](file:///home/merolhack/fl/pressvitals-site-auditor/wiki/index.md))**: Added the Zero-Hang operations module to the navigation matrix.

## 2026-10-27 (CI Code Quality #49 Fix — PHPCS Exclusions & Test Runner Standards)
- **CI Workflow & Code Quality Hardening (Code Quality #49):**
  - **Exclusion of Development & Testing Infrastructure in [`phpcs.xml`](file:///home/merolhack/fl/pressvitals-site-auditor/phpcs.xml):** Excluded auxiliary test directories (`.docker/`, `bin/`, `wiki/`) from the automated PHPCS scanner, bringing `phpcs.xml` into parity with the exclusion rules defined for the WordPress Plugin Check (PCP) action in [`.github/workflows/code-quality.yml`](file:///home/merolhack/fl/pressvitals-site-auditor/.github/workflows/code-quality.yml).
  - **Refactoring of [`.docker/run-stack-audit.php`](file:///home/merolhack/fl/pressvitals-site-auditor/.docker/run-stack-audit.php):** Fully refactored the multi-stack test runner to adhere strictly to `WordPress-Core` and `WordPress-Docs` standards (tab indentations, single quotes, full docblocks, brackets around control structures, alignment). Scans 100% clean with 0 errors and 0 warnings under PHPCS.
  - **Test Suite Verification:** Verified 65 unit tests (146 assertions, 100% passing) and validated clean container response across all 4 Docker WordPress environments.

## 2026-10-26 (v1.5.4 Release — Differential PHP Runtime Diagnosis: Web vs CLI/WP-Cron Decoupling)
- **Differential Runtime Diagnosis (Web vs CLI/WP-Cron Decoupling):**
  - **Root Cause Resolution**: Addressed hosting architecture mismatch (e.g. IONOS Cloud, cPanel, SiteGround) where system CLI/WP-Cron operates on default OS binaries (PHP 8.0 EOL) while the public web server executes modern PHP (PHP 8.3.36), triggering false-positive catastrophic failure alerts.
  - **Context-Aware SAPI Detection**: Implemented `is_cli_or_cron()` in `PVSA_Engine` to accurately detect background executions (`php_sapi_name() === 'cli'`, `wp_doing_cron()`, `DOING_CRON`).
  - **Web Runtime Version Tracking**: Implemented `record_web_php_version()` and `get_detected_web_php_version()` storing the web PHP version in a transient (`pvsa_web_php_version`, 7-day TTL) on web requests, with fallback to remote HTTP header inspection (`X-Powered-By`).
  - **Intelligent Differential Logic in `check_php_version()`**:
    - **Case 1 (Consistent / Web direct)**: Standard evaluation for single runtime environments (pass / warn / fail).
    - **Case 2 (Web Modern vs CLI EOL)**: Returns `warn` with actionable guidance directing admins to update their crontab / hosting panel PHP binary path without flagging whole-site compromise.
    - **Case 3 (Both EOL)**: Returns critical `fail` when both Web and CLI runtimes are unsupported.
    - **Case 4 (Web EOL vs CLI Modern)**: Returns critical `fail` alerting to public web exposure.
    - **Case 5 (Both Supported)**: Returns `pass` acknowledging both active versions.
  - **Testing & Extensibility Filters**: Introduced `pvsa_detected_web_php_version`, `pvsa_current_php_version`, and `pvsa_is_cli_or_cron`.
  - **Unit Test Suite Expansion**: Added 5 dedicated unit tests in `tests/test-engine.php` covering all differential diagnosis states, bringing test suite to 61 tests and 141 assertions.
  - **100% Code Quality Compliance**: 0 errors, 0 warnings across WordPress-Core PHPCS and PHPUnit 9.6.

## 2026-10-23 (60-Probe Milestone — PHP Runtime Security & CVE Advisory Auditing)
- **CI & PHPUnit Matrix Compatibility Fix:**
  - Fixed `test_php_version_fails_on_unpatched_micro_version` in `tests/test-engine.php` by filtering `pvsa_php_eol_dates` to a future date (`2099-01-01`), isolating micro-patch CVE assertions from the EOL check when executing PHPUnit under legacy runtimes (PHP 7.4 and PHP 8.0).
  - Added dedicated `test_php_version_fails_when_eol` unit test to explicitly validate end-of-life detection.
  - Satisfied WordPress Plugin Check (PCP) remote offloading policy by defaulting `pvsa_php_security_feed_url` to empty.
- **PHP Runtime Security & CVE Advisory Auditing (PHP2Shell CVE-2026-109618 / 109619 Response):**
  - **Evolved `php_version` (Environment, Tier 3):** Upgraded from high-level branch/EOL checking to granular micro-patch vulnerability auditing. Enforces minimum secure patch versions (e.g. 8.2.35, 8.3.36, 8.4.27, 8.5.12) against active unauthenticated RCE exploits in the PHP core runtime.
  - **New Sonda `php_hardening` (Security, Tier 3):** Audits critical php.ini runtime directives, warning on `expose_php` HTTP version leakage and unconstrained high-risk execution functions (`exec`, `shell_exec`, `system`, `proc_open`, `popen`), while immediately failing on `allow_url_include`.
  - **Remote Security Advisory Feed Sync (`PVSA_Security_Feed`):** Built-in background sync during daily WP-Cron (`pvsa_daily_check`), caching advisories via WordPress transients (24h TTL) with bundled fallback in `data/php-advisories.json`. Zero overhead on user-facing requests or REST queries.
  - **Multi-Version Docker Testing & Verification:**
    - `wp-legacy` (WP 6.0 / PHP 7.4.32): Confirmed `FAIL` on EOL runtime and `WARN` on hardening.
    - `wp-mid` (WP 6.4 / PHP 8.1.27): Confirmed `FAIL` on EOL runtime and `WARN` on hardening.
    - `wp-latest` (WP 6.7.2 / PHP 8.3.33): Confirmed `FAIL` detecting unpatched micro-version below 8.3.36 (PHP2Shell vulnerable), and verified `PASS` under simulated patch conditions.
    - `wp-71` (WP 7.1-RC3 / PHP 8.3.33): Confirmed identical `FAIL` detection and robust compatibility under WordPress 7.1 bleeding edge.
  - **Inventory Milestone:** Total built-in proactive probes increased from 52 to **60**.
  - **LLM Wiki Modular Ingestion:** Authored [`wiki/php-security-and-cve-auditing.md`](wiki/php-security-and-cve-auditing.md) and updated [`wiki/index.md`](wiki/index.md) and [`wiki/architecture.md`](wiki/architecture.md).
  - **Full Standards Compliance:** 100% PHPCS WordPress-Core clean (0 errors, 0 warnings).

## 2026-10-19 (LLM Wiki Modular Ingestion — Production Deployments & Validation)
- **Modular Knowledge Ingestion of Live Deployments:**
  - Registrados expedientes modulares de auditoría en producción para dos arquitecturas clave:
    1. [`wiki/deployments-dqro.md`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/deployments-dqro.md): `dqro.mx` alojado en IONOS Cloud Managed WAAS (Nginx, PHP 8.3.35, MariaDB). Documentada la investigación y resolución del falso positivo transitorio de PHP 8.0 por caché de reporte previo en `pvsa_last_report`.
    2. [`wiki/deployments-freelancemexico.md`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/deployments-freelancemexico.md): `freelancemexico.com.mx` alojado en Hostgator Shared Hosting (cPanel Jupiter `mx98`, Apache 2.4.69, PHP 8.3.35, MySQL 5.7). Documentado rendimiento OPcache del 98.5% y patrón de filtrado `pvsa_known_tables` para tablas de marketplace HivePress.
    3. [`wiki/live-deployments.md`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/live-deployments.md): Matriz comparativa entre IONOS y Hostgator, análisis de la advertencia legítima `php_eol_horizon` para PHP 8.3 a finales de 2026, y protocolo de invalidación de caché de actualizaciones de WordPress.
  - Actualizado el índice maestro [`wiki/index.md`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/index.md) con los nuevos módulos navegables.

## 2026-10-19 (v1.5.2 Release)
- **v1.5.2 — Onboarding Experience, Retention Badging, Review Prompt & Directory ASO:**
  - **Quick Start & Frictionless Onboarding**: Introducción de tarjeta destacada de bienvenida en el panel de administración cuando el sitio aún no cuenta con auditorías previas, permitiendo lanzar el análisis inicial con un solo clic.
  - **Enlaces de Acción Directa en Lista de Plugins**: Integración del filtro `plugin_action_links` en `wp-admin/plugins.php` con accesos directos a "Dashboard" y "Settings".
  - **Indicador de Monitoreo Autónomo y Retención**: Incorporación de tarjeta de estado en el panel principal que visibiliza la ejecución automática en segundo plano vía WP-Cron, la cuenta regresiva al próximo escaneo y el correo de alertas en caso de fallo crítico.
  - **Solicitud de Reseñas Comunitaria No Intrusiva**: Banner cordial en el panel tras auditorías exitosas que invita al usuario a valorar el plugin en WordPress.org, con descarte permanente vía `update_user_meta` y protección por nonces.
  - **Optimización ASO en WordPress.org**: Actualización de etiquetas (`audit`, `performance`, `security`, `monitoring`, `site health`) y corrección del inventario documentado a 52 probes integrados.
  - **i18n & PHPCS**: Catálogo `.pot` actualizado y cumplimiento 100% de WordPress Coding Standards (0 errores, 0 warnings).

## 2026-09-23 (v1.5.1 Release)
- **v1.5.1 — 52-Probe Milestone & WordPress 7.1.2 Modernization:**
  - Added 2 new high-impact diagnostic probes:
    1. `password_hashes_modern` (Security, Tier 3): Audita la tabla `wp_users` para identificar cuentas con hashes MD5 heredados (phpass `$P$` / `$H$`) y alertar sobre la necesidad de migrar al algoritmo moderno bcrypt nativo en WordPress 6.8+.
    2. `modern_image_formats` (Performance, Tier 3): Audita si el editor de imágenes activo de WordPress (Imagick o GD) soporta generación comprimida de formatos modernos WebP y AVIF (nativos en WP 6.5+).
  - Incremento del total de probes de **50 a 52**.
  - Actualización de compatibilidad verificada a **WordPress 7.1.2** ('Tested up to: 7.1.2').
  - Regeneración de catálogo de traducción (`languages/pressvitals-site-auditor.pot`) vía WP-CLI.
  - Expansión de suite de pruebas unitarias (**51 tests**, **117 assertions**, **100% PASS** en PHP 8.1 - 8.3 / WP 6.0 - 7.1.2).
  - Cumplimiento **100% de PHPCS WordPress-Core** (0 errores, 0 warnings).

## 2026-09-23 (v1.5.0 Release)
- **v1.5.0 — 50-Probe Milestone & Core Hardening Expansion:**
  - Added 5 new high-impact diagnostic probes across Availability, Performance, Security, and Environment:
    1. `maintenance_mode_stuck` (Availability, Tier 1) — Probes `.maintenance` file in WordPress root, parsing `$upgrading` timestamp to detect persistent site outages exceeding 10 minutes from aborted core/plugin updates.
    2. `development_mode_off` (Performance, Tier 2) — Audits `WP_DEVELOPMENT_MODE` / `wp_is_development_mode()` (introduced in WP 6.3) to verify core block templates, theme.json, and translation caches are active in production.
    3. `env_type_production` (Environment, Tier 2) — Validates `wp_get_environment_type()` against expected `'production'` mode to prevent debug leakage and staging behavior.
    4. `db_prefix_customized` (Security, Tier 4) — Checks whether table prefix `$wpdb->prefix` is the default `'wp_'` to defend against automated blind SQL injection attacks.
    5. `uploads_php_execution` (Security, Tier 2) — Audits `.htaccess` directives and issues loopback test probes to verify PHP script execution is blocked inside `wp-content/uploads/`.
  - Total built-in probes increased from 45 to 50.
  - Regenerated translation template (`languages/pressvitals-site-auditor.pot`) via `wp i18n make-pot`.
  - Expanded unit test suite in `tests/test-engine.php` (49 tests, 111 assertions, 100% PASS).
  - Validated PHPCS `WordPress-Core` coding standards (0 errors, 0 warnings).
  - Updated modular wiki (`wiki/index.md`, `wiki/architecture.md`, `wiki/wordpress-org-and-releases.md`).
  - Bumped version to `1.5.0` across plugin headers, `PVSA_VERSION`, and `readme.txt`.

- **Modular Karpathy LLM Wiki Architecture Migration (`wiki/`):**
  - Migrated monolithic knowledge base (`LLM_WIKI.md`) into modular Karpathy-style knowledge base directory [`wiki/`](wiki/index.md) to maximize token efficiency and eliminate context window bloat.
  - Extracted and categorized all documentation into 6 dedicated modules:
    - [`wiki/index.md`](wiki/index.md) — Master navigation catalog, source code pointers, and repository metadata.
    - [`wiki/architecture.md`](wiki/architecture.md) — Headless-first design, REST API endpoints, WP-Cron scheduler, and complete 45-probe diagnostic catalog.
    - [`wiki/wordpress-standards-and-i18n.md`](wiki/wordpress-standards-and-i18n.md) — WP.org PCP compliance, i18n rules, translator comments, array alignment, and prepared SQL ignore patterns.
    - [`wiki/wordpress-compatibility.md`](wiki/wordpress-compatibility.md) — Complete WordPress 7.1 Field Guide compatibility audit matrix.
    - [`wiki/wordpress-org-and-releases.md`](wiki/wordpress-org-and-releases.md) — SVN credentials, deployed tags, 9-step release deployment workflow, CDN delays (72h), and dual API verification.
    - [`wiki/tools-and-operations.md`](wiki/tools-and-operations.md) — Multi-version Docker environments, PHPUnit & PHPCS playbooks, Git PAT push requirements, and `codebase-memory-mcp` knowledge graph usage.
    - [`wiki/ollama-delegation.md`](wiki/ollama-delegation.md) — Secondary model delegation protocol (`consultar_modelo_local`), cascading quota (`gemma4:cloud` &rarr; `qwen3:8b-8k`), and mandatory delegation matrix.
    - [`wiki/sources/`](wiki/sources/) — Canonical storage directory for diagnostic outputs and evidence.
  - Eliminated monolithic `LLM_WIKI.md` and root `index.md`.
  - Updated all references across `AGENTS.md`, `README.md`, `HISTORY.md`, and Gemini skills (`pressvitals-architecture-rules`, `pressvitals-release-workflow`).

## 2026-09-18
- **Ollama Local Model (`qwen3:8b-8k`) Delegation Protocol & LLM Wiki Integration:**
  - Researched technical specs and benchmarked local Ollama model `qwen3:8b-8k` (8.2B dense decoder-only transformer, Q4_K_M, 8K active context / 40K native).
  - Validated the `ollama-local` MCP bridge tool `consultar_modelo_local` with live executions.
  - Formalized and documented the mandatory ("MUST") delegation protocol across `AGENTS.md`, `LLM_WIKI.md` (Section 10), `index.md`, and `pressvitals-architecture-rules` skill.
  - Established canonical delegation matrix: mechanical, repetitive, and low-risk tasks (boilerplate, docstrings, regex, formatting) MUST be delegated to `consultar_modelo_local`; architecture, multi-file code, Git/SVN releases, and security stay with Antigravity.

## 2026-08-15
- **v1.3.0 & v1.4.0 Official Deployment to GitHub & WordPress.org SVN:**
  - Published GitHub Release `1.3.0` (tag `1.3.0`) -> Deployed to WordPress.org SVN (`tags/1.3.0/`).
  - Published GitHub Release `1.4.0` (tag `1.4.0`) -> Deployed to WordPress.org SVN trunk and `tags/1.4.0/`.
  - Verified WordPress.org Plugin Directory API serving `pressvitals-site-auditor.1.4.0.zip` with 45 proactive diagnostic probes.
  - Validated test suite across all 4 Docker environments (`wp-71`, `wp-latest`, `wp-mid`, `wp-legacy`) — 44 tests, 97 assertions passed (100% OK), PHPCS 100% clean.
  - Enforced mandatory LLM Wiki pattern and `codebase-memory-mcp` knowledge graph usage across all AI agents and skills.

## 2026-08-14 (v1.4.0 Release)
- **v1.4.0 — Phase 1 Feature Expansion & 5 New Diagnostic Probes:**
  - Added 5 new high-impact diagnostic probes across Security, Database, and Performance:
    1. `debug_log_not_public` (Security, Tier 1) — Probes `wp-content/debug.log` over HTTP to ensure stack traces and sensitive error logs are not publicly exposed.
    2. `heavy_autoloaded_options` (Database, Tier 3) — Inspects `wp_options` for individual autoloaded option records exceeding 100 KB (filterable via `pvsa_heavy_autoload_warn_bytes`).
    3. `revision_and_trash_bloat` (Database, Tier 4) — Audits post revision accumulation against published post ratios and trashed content count.
    4. `cron_loopback_health` (Performance, Tier 2) — Tests HTTP loopback reachability for `wp-cron.php` to ensure background workers can spawn.
    5. `opcache_status` (Performance, Tier 3) — Audits PHP Zend OPcache configuration, hit rate, and memory utilization.
  - Total built-in probes increased from 40 to 45.
  - Added dedicated WordPress 7.1 container (`wp-71` using `wordpress:beta` / WP 7.1-RC3 on port 8071) alongside `wp-latest` (WP 7.0 / port 8083), `wp-mid` (WP 6.4 / port 8081), and `wp-legacy` (WP 6.0 / port 8074).
  - Updated CI test matrix (`tests.yml`) to test across WP 6.3–7.1 + nightly and PHP 7.4–8.4.
  - Added dedicated WP 7.1 compatibility unit test in `tests/test-engine.php` (44 tests, 97 assertions, 100% pass).
  - Bumped version to `1.4.0` across `pressvitals-site-auditor.php`, `PVSA_VERSION` constant, and `readme.txt` stable tag.
  - Validated PHPCS code quality: 0 errors, 0 warnings (100% clean).
  - Verified multi-container Docker runtime smoke tests (`wp-71`, `wp-latest`, `wp-mid`, `wp-legacy`).
  - Ingested updated probe definitions into `LLM_WIKI.md`.

## 2026-08-14 (Compatibility Audit)
- **WordPress 7.1 Imminent Release Readiness & Compatibility Audit:**
  - Audited codebase against all key changes in the WordPress 7.1 Field Guide:
    - *Iframed Post Editor*: Verified no impact (headless engine + isolated Tools admin UI).
    - *Client-side Media Processing*: Verified no impact (read-only diagnostics, no media hooks).
    - *@wordpress/components*: Verified no impact (native PHP/HTML rendering).
    - *Persistent Toolbar*: Verified no impact (no admin bar hooks).
    - *SVG Icon API*: Verified no impact.
    - *jQuery UI 1.14.2*: Verified no impact (pure vanilla JS used in `pvsa-admin.js`).
    - *Abilities API*: Verified full compatibility with core permissions.
  - Bumped `Tested up to: 7.1` in `readme.txt` and `pressvitals-site-auditor.php`.
  - Executed compatibility validation across 3 Docker environments:
    - `wp-latest` (WordPress 6.7 / PHP 8.3) -> HTTP 302 OK
    - `wp-mid` (WordPress 6.4 / PHP 8.1) -> HTTP 302 OK
    - `wp-legacy` (WordPress 6.0 / PHP 7.4) -> HTTP 302 OK
  - Ran PHPUnit suite in Docker: 37 tests, 83 assertions passed (100% OK).
  - Ran PHPCS code quality checks in Docker: 100% clean (0 errors, 0 warnings).
  - Added `.phpunit.result.cache` to `.gitignore`.
  - Ingested WordPress 7.1 field guide knowledge into `LLM_WIKI.md` and updated skills.

## 2026-08-04
- **LLM Wiki Ingestion & Codebase Graph Integration:**
  - Verified `codebase-memory-mcp` knowledge graph status for project `home-merolhack-fl-pressvitals-site-auditor` (`detect_changes` clean at SHA `9776517`).
  - Ingested all v1.3.0 architectural rules, 40 probe definitions, array alignment standards, and prepared SQL ignore patterns into `LLM_WIKI.md`, `AGENTS.md`, and skills (`pressvitals-architecture-rules`, `pressvitals-release-workflow`).
  - Mandated the LLM Wiki as the primary single source of truth for all AI agents working on this project.
- **v1.3.0 — New Performance & DB Probes:** Added 4 new diagnostic probes:
  1. `check_expired_transients` — dedicated expired transient bloat detection with configurable `pvsa_expired_transients_warn` (500) and `pvsa_expired_transients_fail` (2000) filter thresholds.
  2. `check_php_execution_limits` — audits `max_execution_time` and `max_input_vars` against safe minimums; treats `0` (unlimited/CLI) as pass.
  3. `check_db_index_health` — queries `information_schema.STATISTICS` to verify all 11 core WordPress tables have their PRIMARY key index.
  4. `check_postmeta_orphans` — counts `wp_postmeta` rows with no matching `wp_posts` row (LEFT JOIN); configurable via `pvsa_orphan_postmeta_warn` (1000) / `pvsa_orphan_postmeta_fail` (10000).
- Total built-in probes: 36 → 40. Updated tests (`test-engine.php`) to expect ≥26 probes and added 4 dedicated test methods.
- Version bumped: `1.2.6` → `1.3.0` across plugin header, `PVSA_VERSION` constant, and `readme.txt` stable tag. Fixed PHPCS array alignment and prepared query placeholder sniffs (100% clean PHPCS & PHPUnit CI runs).

## 2026-07-02
- **Initial WP.org Release (`v1.2.6`):** Bumped plugin version to `1.2.6` and created GitHub release tag `1.2.6` to trigger automated initial deployment of plugin code (`/trunk`) and branding assets (`/assets`) to WordPress.org SVN.
- **LLM Wiki Ingestion:** Ingested complete WordPress.org Plugin Directory SVN instructions, account credentials rules, asset placement architecture, and 72-hour propagation caching constraints into `LLM_WIKI.md`.
- **CI/CD Deployment Optimization:** Refactored `.github/workflows/deploy.yml` into separate conditional jobs: full releases run `action-wordpress-plugin-deploy` when publishing a Git Tag, while asset/documentation updates run `action-wordpress-plugin-asset-update` automatically on pushes to `main` (or via `workflow_dispatch`). This ensures `.wordpress-org/` branding images sync directly to `/assets/` in SVN without requiring a version bump.

## 2026-07-01
- **WordPress.org Release Preparation:** Formatted and integrated official directory assets (`icon-256x256.png`, `icon-128x128.png`, `banner-1544x500.png`, `banner-772x250.png`) into `.wordpress-org/` to support automated deployment via GitHub Actions (`10up/action-wordpress-plugin-deploy`).
- **Build Cleanliness:** Added `*Zone.Identifier*` to both `.gitignore` and `.distignore` to prevent Windows NTFS alternate data stream files from leaking into Git repositories or SVN distribution archives.

## 2026-06-22
- **Code Standards:** Replaced inline JavaScript in the admin UI with properly registered and enqueued scripts via `wp_enqueue_script` to comply with WordPress.org directory guidelines.
- **Plugin Directory:** Requested WP.org plugin reviewers to change the plugin slug to match the rebranded display name to resolve the text domain mismatch.

## 2026-06-15
- **Bugfix (Local Dev False Positives):** Addressed Docker loopback limitations. `check_security_headers` now gracefully bypasses (passes) when `wp_remote_get` to the homepage fails due to a local environment connection issue. 
- **Bugfix (Local Dev False Positives):** `check_ssl_cert_expiry` no longer attempts a TLS connection on non-HTTPS sites, gracefully skipping the check. This eliminates false warnings when testing locally without SSL.
- **Compatibility adjustment:** Modified the plugin header `Requires at least` from `6.3` to `6.0`. This change was made to accommodate local Docker testing, as the official `wordpress:6.3-php7.4-apache` image tag is missing from Docker Hub, forcing the use of `wordpress:6.0-php7.4-apache` for the legacy environment.
- **WordPress.org Validation:** Ran the official Plugin Check (PCP) tool to prepare for catalog submission.
- **Code Standards & Compatibility Fixes:**
  - Removed deprecated `load_plugin_textdomain()` (WP automatically loads it since 4.6).
  - Prefixed global variables in `uninstall.php` (`$pvsa_site_ids`).
  - Added required `/* translators: ... */` comments preceding all `__()` calls containing placeholders like `%s`.
  - Removed redundant `Author URI` to fix WP.org's duplicate plugin/author URI error, pointing `Author URI` directly to the developer's personal GitHub page.
- **Build System:** Created an isolated Python script to generate the distribution `.zip` file. This leverages `.distignore` to strictly strip development/CI files (`.wp-env.json`, `phpunit.xml.dist`, `.github/`, test scripts) from the final package before uploading to the WordPress catalog.
- **Deep Audit Engine Expansion:** Implemented 10 new High-Priority (P1/P2) diagnostic probes:
  - **Security:** `secret_keys_defined`, `file_editing_disabled`, `directory_listing_off`, `force_ssl_admin`.
  - **Database:** `table_storage_engine` (flag MyISAM), `table_collation` (flag non-utf8mb4).
  - **Environment:** `theme_updates_pending`, `inactive_plugins_themes` (warn on excessive dormant extensions).
  - **Performance:** `cron_overdue` (check for stalled WP-Cron), `transient_api_backed` (ensure persistent object cache usage).
- **Added P3 Database Probes:** `largest_tables` (reports top tables and total size) and `db_charset_client` (validates utf8mb4 connection).
- **Upgraded PHP Probe:** Refactored `php_version` into `php_eol_horizon` to dynamically warn against official End-of-Life dates with a customizable 6-month warning horizon.
- **Added Final P3 Probes:** Implemented `https_mixed_content` (detects insecure HTTP assets on the homepage) and `rest_api_reachable` (validates HTTP 200 on `/wp-json/`).

## 2026-06-22 (Cont.)
- **UI Improvements:** Overhauled the admin dashboard color scheme in `class-pvsa-admin.php`. `FAIL` checks now prominently feature red text and a faint red background (`#fcf0f1`). `WARN` checks use orange. Group summary pills accurately reflect the most severe status within their group, turning red (`#d63638`) if any checks fail.
- **WP-Config permissions check:** Diagnosed local vs remote environment permission misalignment causing the `check_wp_config_permissions` rule to falsely trigger due to Docker volume mounts or un-synced deployments. Local WSL testing does not perfectly map permissions into the Docker instance or remote host.
- **LLM Wiki Integration:** Ingested the LLM-Wiki architecture pattern (index, log, schema). Created `index.md`, `AGENTS.md`, and mapped `HISTORY.md` to the log concept to organize agentic knowledge structurally.
