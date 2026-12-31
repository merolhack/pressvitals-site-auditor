# PressVitals Site Auditor LLM Wiki & Knowledge Base

> **MANDATORY DIRECTIVE FOR ALL AI AGENTS & SKILLS**:
> Always consult this Karpathy-style LLM Wiki ([`wiki/index.md`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/index.md)) and the **codebase-memory-mcp** knowledge graph tools (`search_graph`, `trace_path`, `get_code_snippet`, `get_architecture`, `query_graph`) as the primary, single source of truth for plugin architecture, probe definitions, WordPress coding standards (PHPCS / i18n), local Docker workflows, WordPress 7.1 compatibility, and WordPress.org SVN release deployments before executing any tasks or modifying code.

---

## 1. Wiki Navigation & Core Modules

This LLM Wiki is structured according to the [Karpathy LLM Wiki Architecture](https://gist.github.com/karpathy/442a6bf555914893e9891c11519de94f) to provide structured, interconnected modular knowledge for both autonomous AI agents and human engineers.

| Document | Purpose & Key Topics |
| :--- | :--- |
| [**architecture.md**](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/architecture.md) | Headless-first diagnostic philosophy, scheduled WP-Cron alerting mechanism, token-gated REST API endpoints (`/ping`, `/health`, `/report`), check anatomy (`duration_ms`, `tier`), and full catalog of the 60 built-in probes across 8 functional groups. |
| [**rest-api-and-monitoring.md**](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/rest-api-and-monitoring.md) | REST API contract (`/ping`, `/health?fail_on=fail\|warn`, `/report?always_200=1`), RFC 9110 HTTP status semantics, `X-PVSA-*` diagnostic headers, `Cache-Control: no-store`, `pvsa_report_http_status` filter, CI/CD & uptime monitor integration patterns, and the 1.6.0 → 2.0.0 deprecation roadmap. |
| [**php-security-and-cve-auditing.md**](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/php-security-and-cve-auditing.md) | PHP2Shell (CVE-2026-109618/109619) incident dossier, micro-patch version enforcement, PHP runtime hardening probe (`php_hardening`), remote security advisory synchronization (`PVSA_Security_Feed`), and Docker validation evidence across PHP 7.4 through 8.4. |
| [**wordpress-standards-and-i18n.md**](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/wordpress-standards-and-i18n.md) | Strict WordPress.org Plugin Check (PCP) & PHPCS compliance rules: translation functions (`__()`, `esc_html__()`), mandatory `/* translators: ... */` comments on preceding lines, associative array alignment standards, prepared SQL placeholder ignore patterns, and POT file generation. |
| [**wordpress-compatibility.md**](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/wordpress-compatibility.md) | Comprehensive compatibility audit against WordPress 7.1.2 Field Guide: bcrypt password hashing (WP 6.8+), modern image formats (AVIF/WebP), zero post editor iframe impact, zero Gutenberg dependencies, client-side media isolation, vanilla JS admin architecture without jQuery UI, and multi-container Docker test matrix. |
| [**wordpress-org-and-releases.md**](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/wordpress-org-and-releases.md) | Official WordPress.org plugin directory info, SVN credentials & tags (1.2.6, 1.3.0, 1.4.0, 1.5.0, 1.5.1), mandatory 9-step release workflow, asset propagation delays (72h), and dual API verification (`plugin_information` + `update-check` 15-60m cache delay). |
| [**tools-and-operations.md**](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/tools-and-operations.md) | Operational playbooks: multi-version Docker containers (`wp-71`, `wp-latest`, `wp-mid`, `wp-legacy`), PHPUnit & PHPCS execution inside containers, Git PAT push URL requirements, and `codebase-memory-mcp` knowledge graph discovery (including live Freelance México local codebase inspection). |
| [**operations/preventing-unattended-hangs-and-process-timeouts.md**](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/operations/preventing-unattended-hangs-and-process-timeouts.md) | Zero-Hang Protocol: 5 immutable rules to prevent unattended agent freezes, stdin blocking, sudo prohibition, mandatory timeouts, -T / < /dev/null stdin decoupling, and WordPress HTTP/Cron defense. |
| [**live-deployments.md**](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/live-deployments.md) | Master directory and comparative synthesis of live production environments (`dqro.mx` on IONOS vs `freelancemexico.com.mx` on Hostgator), cross-stack performance comparison, PHP 8.3 EOL horizon analysis, and diagnostic cache invalidation protocols. |
| [**deployments-dqro.md**](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/deployments-dqro.md) | Dedicated site dossier for `dqro.mx` (Directorio Querétaro) hosted on IONOS Cloud Managed WAAS: Nginx, PHP 8.3.35, OPcache status, legacy password hash resolution, and PHP 8.0 false positive investigation. |
| [**deployments-freelancemexico.md**](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/deployments-freelancemexico.md) | Dedicated site dossier for `freelancemexico.com.mx` hosted on Hostgator Shared Hosting (cPanel Jupiter `mx98`): Apache, PHP 8.3.35, 98.5% OPcache hit rate, HivePress non-core tables whitelisting with `pvsa_known_tables`, and collation modernization. |
| [**ollama-delegation.md**](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/ollama-delegation.md) | Secondary model delegation and context governance via `ai-router` → `delegar_ia(prompt, task_type, sensitive)`: `groq-cloud` (`openai/gpt-oss-120b` / `gpt-oss-20b`), `nvidia-nim` (`lightning` / `super_vl`), `ollama-local` (`qwen3:8b-agent` fail-closed ≤ 1.5 KB), 1-phase-per-chat rule, and anti-quoting scripts. |
| [**sources/**](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/sources/) | Directory containing raw diagnostic reports, audit outputs, and historical validation artifacts. |

---

## 2. Project Source & Automation Pointers

- **Main Plugin Entrypoint**: [`pressvitals-site-auditor.php`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/pressvitals-site-auditor.php)
- **Core Diagnostic Engine**: [`includes/class-pvsa-engine.php`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/includes/class-pvsa-engine.php)
- **Admin UI Rendering**: [`includes/class-pvsa-admin.php`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/includes/class-pvsa-admin.php)
- **Scheduled Alerts (WP-Cron)**: [`includes/class-pvsa-cron.php`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/includes/class-pvsa-cron.php)
- **REST API Endpoints**: [`includes/class-pvsa-rest.php`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/includes/class-pvsa-rest.php)
- **Agent Behavioral Schema**: [`AGENTS.md`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/AGENTS.md)
- **Changelog & Ingestion History**: [`HISTORY.md`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/HISTORY.md) and [`wiki/log.md`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/wiki/log.md)
- **Human-Facing Documentation**: [`README.md`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/README.md) and [`readme.txt`](file:///ubuntu-20.04/home/merolhack/fl/pressvitals-site-auditor/readme.txt)

---

## 3. Quick Repository Metadata

- **Plugin Slug**: `pressvitals-site-auditor`
- **Current Version**: `1.6.0`
- **WordPress.org Directory URL**: [https://wordpress.org/plugins/pressvitals-site-auditor](https://wordpress.org/plugins/pressvitals-site-auditor)
- **SVN Repository URL**: `https://plugins.svn.wordpress.org/pressvitals-site-auditor`
- **Codebase Memory Graph**: `home-merolhack-fl-pressvitals-site-auditor`
- **Local WordPress Environments**:
  - `wp-next`: `http://localhost:8072` (WordPress 7.2 RC / Beta)
  - `wp-latest`: `http://localhost:8083` (WordPress 7.1.5 Latest Stable + PHP 8.3)
  - `wp-71-outdated`: `http://localhost:8071` (WordPress 7.1.4 — validates urgent `7.1.5` security update `FAIL`)
  - `wp-70` *(compat)*: `http://localhost:8070` (WordPress 7.0.x + PHP 8.3)
  - `wp-69` *(compat)*: `http://localhost:8069` (WordPress 6.9.x + PHP 8.2 — Abilities API baseline)
  - `wp-68` *(compat)*: `http://localhost:8068` (WordPress 6.8.x + PHP 8.2 — bcrypt baseline)
  - `wp-legacy` *(compat)*: `http://localhost:8074` (WordPress 6.0 Minimum Supported + PHP 7.4)
  - `wp-ionos` *(compat)*: `http://localhost:8084` (IONOS WAAS Emulation: Web PHP 8.3 + CLI PHP 8.0)

## Income Automation & Passive-Income Validation
- [passive-income-validation-prompt.md](passive-income-validation-prompt.md) — Validation prompt (`2026-12-31`)
- [passive-income-validation-response.md](passive-income-validation-response.md) — Grounded Gemini Notebook validation response (`2026-12-31`)
