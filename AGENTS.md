# PressVitals Site Auditor - Agent Schema

This document defines the schema and operating rules for any LLM agent interacting with the PressVitals Site Auditor project. It follows the principles of the [LLM-Wiki pattern](https://gist.github.com/karpathy/442a6bf555914893e9891c11519de94f).

> [!IMPORTANT]
> **MANDATORY RULE FOR ALL AGENTS:** Always consult and use the LLM Wiki ([`wiki/index.md`](wiki/index.md), [AGENTS.md](AGENTS.md), and [HISTORY.md](HISTORY.md)) as the single source of truth for repository knowledge, architecture constraints, translation standards, and environment workflows.

> [!CAUTION]
> **MANDATORY DEPLOYMENT & VERIFICATION RULE:** 
> Whenever ANY code change or version bump is performed, the agent **MUST** complete the full release lifecycle to publish the update to WordPress.org Plugins via GitHub Actions and SVN, and verify its publishing status:
> 1. Run Docker test suite (`wp-71`, `wp-latest`) & verify PHPCS is 100% clean (0 errors, 0 warnings).
> 2. Synchronize versions in `pressvitals-site-auditor.php` (header + `PVSA_VERSION`) and `readme.txt` (`Stable tag:`).
> 3. Generate production `.zip` via Python `shutil.make_archive` with `.distignore`.
> 4. Commit and push `main` to GitHub using PAT URL.
> 5. Create and **publish a GitHub Release** (`gh release create <version> --title "<version>" --notes "<notes>"`).
> 6. Verify GitHub Actions workflow (`deploy.yml`) runs and deploys trunk + `tags/<version>` to WordPress.org SVN.
> 7. **Verify SVN Tags:** Check `curl -s https://plugins.svn.wordpress.org/pressvitals-site-auditor/tags/`.
> 8. **Verify Both WordPress.org APIs:**
>    - **Plugin Information API**: `https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=pressvitals-site-auditor` (confirm latest version, published version list, and download zip).
>    - **Core Update-Check API**: `https://api.wordpress.org/plugins/update-check/1.1/` (verify broadcast status and index cache state).
> 9. **MANDATORY POST-RELEASE DOCKER CLEANUP & DISK RECLAMATION:**
>    Immediately upon completing the release commit, push, and verification of a new version, the agent **MUST** execute:
>    - **Limpieza de Servicios y Volúmenes de Compose**:
>      `docker compose -f .docker/docker-compose.hosting.yml --env-file .docker/.env.hosting --profile shared --profile dedicated --profile community down -v`
>    - **Liberación Total de Espacio en Docker Desktop (Bajo Demanda)**:
>      `docker rmi -f docker-cpanel-classic docker-shared-lemp-fpm docker-litespeed docker-lamp-dedicated docker-lemp-dedicated-fpm docker-wp-redis-fpm litespeedtech/openlitespeed:1.8.2-lsphp81 wellwelwel/php:8-shared-based vagkaefer/php-to-cpanel-website:8.3 2>/dev/null; docker container prune -f && docker image prune -f && docker builder prune -a -f`
> **NEVER leave code modifications or version bumps unpushed, unreleased, or unverified on GitHub / SVN, and NEVER leave test containers, database volumes, or build caches occupying host disk space.**

---

# Codebase Context & Tool Usage Rules

1. **Prioritize Knowledge Graph:** 
   - ALWAYS query `codebase-memory` MCP tools (`search_graph`, `query_graph`, `trace`, `impact_analysis`) BEFORE reading large source files or performing global greps.
   - Use `index_status` and `detect_changes` to verify project graph freshness before starting structural tasks.

2. **WordPress Core / Site File Discovery (Freelance México):**
   - **DO NOT USE THE WP FILE MANAGER** inside the WordPress admin dashboard to browse files.
   - If you need to inspect site files, plugins, or themes from the live WordPress environment (Freelance México), check the local repository directly at:
     - Path: `\\wsl$\Ubuntu-20.04\home\merolhack\fl\freelancemexico` (or `/home/merolhack/fl/freelancemexico` in WSL).
   - Query the knowledge graph for that project using `codebase-memory-mcp` with project name:
     - `home-merolhack-fl-freelancemexico`

3. **LLM Wiki & Architecture Alignment:**
   - Always cross-reference architectural decisions with the modular wiki in [`wiki/`](wiki/index.md) and validate code relationships using graph node signatures.

4. **Post-Task Sync:**
   - After completing edits, run `detect_changes` to ensure the codebase graph reflects all newly created or modified functions/routes.

5. **Mandatory Unattended Zero-Hang Protocol [STRICT]:**
   - NEVER execute `sudo` in any command or script. If root permissions are required for files mounted from Docker, execute inside the container using `docker compose exec -T -u 0 <container> chown/chmod`.
   - ALWAYS decouple `stdin` and disable pseudo-TTY using `-T` and `< /dev/null` on background/unattended Docker commands: `docker compose exec -T <container> <cmd> < /dev/null`.
   - ALWAYS wrap commands prone to hanging (PHPUnit, PHPCS, multi-container audits) in GNU coreutils `timeout` (e.g. `timeout 180s ...`).
   - ALWAYS supply non-interactive flags (`-f` in `docker prune`, `-c core.askPass=true` and explicit PAT in `git push`, non-interactive arguments in `gh release`).
   - ALWAYS configure `--connect-timeout 10 --max-time 30` on any `curl` calls targeting WordPress.org APIs or SVN.
   - See detailed documentation in [`wiki/operations/preventing-unattended-hangs-and-process-timeouts.md`](wiki/operations/preventing-unattended-hangs-and-process-timeouts.md).

6. **Mandatory Secondary Model Delegation (`ai-router` → `delegar_ia`) [MUST]:**
   - Punto de entrada único para delegación mecánica o aislada: **`ai-router` → `delegar_ia(prompt, task_type, sensitive)`** (o el MCP directo correspondiente).
   - **Sin secretos** (copy, docs, wiki, resúmenes, diffs, boilerplate): **`groq-cloud`** (`openai/gpt-oss-120b`, o `gpt-oss-20b` para formato simple), fallback único **`nvidia-nim`** (`lightning`).
   - **Arquitectura, priorización P0–P3, contexto largo o visión**: **`nvidia-nim`** (`lightning` / `super_vl`).
   - **Secretos (`.env`, tokens, llaves SSH, PII) u offline (≤ 1.5 KB)**: `ai-router` → `delegar_ia(prompt, task_type="offline", sensitive=True)` (`ollama-local` / `qwen3:8b-agent`, fail-closed). El MCP directo `ollama-local` está `disabled: true` por defecto (`-Add ollama-local` bajo demanda). Endpoint de verificación: `http://127.0.0.1:11434`.
   - **DO NOT** consume primary agent context for low-risk, isolated mechanical tasks; conversely, core architectural decisions, multi-file refactoring, Git/SVN releases, and security/WordPress.org policy audits **MUST NOT** be delegated.
   - See matrix below and [`wiki/ollama-delegation.md`](wiki/ollama-delegation.md).

7. **Control de Historial (Eficiencia de Contexto):**
   - Mantener **1 sola fase por conversación** (no mezclar auditoría, Docker, CI/CD, releases y SEO en el mismo hilo).
   - Al cambiar de fase, generar un resumen handoff ≤ 2 KB y usar `/compact` o abrir una conversación nueva.

8. **Regla PowerShell 5.1 → WSL (Anti-Quoting):**
   - Prohibido pasar comillas dobles anidadas o pipes `|` inline dentro de `wsl.exe -- bash -c`.
   - Usar scripts `.py` o `.sh` dedicados con `timeout <N>s ... < /dev/null` (por ejemplo, `scripts/mcp_budget_ledger.py` y `scripts/clean_ntfs_zones.py`).

### 🧠 Protocolo de Delegación Obligatoria a Modelos Secundarios (`ai-router`)

Se establece como instrucción obligatoria (**"MUST"**) para **TODOS los agentes** delegar tareas mecánicas y de bajo riesgo mediante **`ai-router` → `delegar_ia(prompt, task_type, sensitive)`** según la matriz vigente:

| Tipo de Tarea | Acción | Proveedor / Modelo |
| :--- | :---: | :--- |
| **Docstrings, comentarios y anotaciones de tipo (sin secretos)** | **MUST DELEGATE** | `groq-cloud` (`openai/gpt-oss-120b`) → fallback `nvidia-nim` (`lightning`) |
| **Boilerplate repetitivo y formateo de estructuras (sin secretos)** | **MUST DELEGATE** | `groq-cloud` (`openai/gpt-oss-120b` / `gpt-oss-20b`) → fallback `nvidia-nim` (`lightning`) |
| **Limpieza de Markdown, regex, diffs y resúmenes (sin secretos)** | **MUST DELEGATE** | `groq-cloud` (`openai/gpt-oss-120b`) → fallback `nvidia-nim` (`lightning`) |
| **Traducciones y copy aislado (sin secretos)** | **MUST DELEGATE** | `groq-cloud` (`openai/gpt-oss-120b`) → fallback `nvidia-nim` (`lightning`) |
| **Arquitectura aislada, priorización P0–P3 o visión** | **MUST DELEGATE** | `nvidia-nim` (`lightning` / `super_vl`) |
| **Secretos (`.env`, tokens, llaves SSH, PII) u offline (≤ 1.5 KB)** | **MUST DELEGATE** | `ollama-local` (`qwen3:8b-agent`, `offline_only=True`, fail-closed) |
| **Decisiones de arquitectura con contexto multi-archivo** | **DO NOT DELEGATE** | Agente Principal (Antigravity) |
| **Refactorizaciones que tocan múltiples archivos** | **DO NOT DELEGATE** | Agente Principal (Antigravity) |
| **Operaciones de Git, CI/CD y despliegues** | **DO NOT DELEGATE** | Agente Principal (Antigravity) |
| **Políticas de WordPress.org, seguridad y auditorías** | **DO NOT DELEGATE** | Agente Principal (Antigravity) |

---

## Wiki Architecture
This repository implements the Karpathy LLM-Wiki structure to manage project knowledge alongside code:
1.  **[`wiki/index.md`](wiki/index.md)**: The content catalog. Agents must read this to understand the layout of the repository and the modular wiki.
2.  **[`wiki/`](wiki/)**: The modular knowledge base detailing architecture, probe registry (60 probes), localization rules, PHPCS formatting, and local environment quirks.
3.  **[HISTORY.md](HISTORY.md)**: Acts as the chronological `log.md`. Every significant session, ingestion, or structural change must be appended here.
4.  **[AGENTS.md](AGENTS.md)**: This file. It is the schema that dictates agent behavior.

---

## Operating Procedures
When answering questions, building features, or fixing bugs, agents MUST follow this workflow:

1.  **Consult the LLM Wiki:** Review [`wiki/index.md`](wiki/index.md) and its specialized modules for architectural constraints (e.g., how the 4 Docker environments function, WP.org translation rules, direct access protection, probe structure).
2.  **Query Codebase Memory First:** Before reading large files or grepping across the repository, use `codebase-memory` MCP tools (`search_graph`, `trace_path`, `get_code_snippet`, `query_graph`) to inspect the knowledge graph.
3.  **Analyze the Log:** Check [HISTORY.md](HISTORY.md) to see recent changes and ensure you don't overwrite past bugfixes or architectural improvements.
4.  **Execute Safely & Zero-Hang Compliance:**
    *   Do not test changes by running `composer` in raw WSL environment; use Docker containers with non-interactive flags and timeouts (`timeout 180s docker compose exec -T wp-71 vendor/bin/phpunit < /dev/null` or `timeout 120s docker compose exec -T wp-latest vendor/bin/phpcs < /dev/null`).
    *   NEVER use `sudo` for file permissions; adjust permissions using container root: `docker compose exec -T -u 0 wp-latest chown/chmod`.
    *   Be aware of `chmod` and file permission differences between WSL and Docker volume mounts.
5.  **Update the Wiki & History:** After solving a problem or making a significant code change, append a record of the change to `HISTORY.md`. If a new architectural rule is discovered, integrate it into the relevant module under `wiki/`.
6.  **Publish Release to WordPress.org via GitHub Actions & SVN:** 
    *   Build the release ZIP using Python `shutil.make_archive` with `.distignore`.
    *   Verify PHPCS passes with 0 errors/warnings.
    *   Commit, push to `main` with explicit PAT URL.
    *   Tag and publish GitHub Release (`gh release create <version>`).
    *   Confirm automated SVN deployment completes in GitHub Actions.
    *   **Verify Both WordPress.org APIs:**
        1. **Plugin Information API** (`https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=pressvitals-site-auditor`): Check `version`, `download_link`, and `versions`.
        2. **Core Update-Check API** (`https://api.wordpress.org/plugins/update-check/1.1/`): Check broadcast status and indexing cache state.

---

## MCP Profile Management (Windows + Antigravity IDE Only)

> [!NOTE]
> This rule applies **only on Windows using Antigravity IDE**. Other operating systems or IDEs use different MCP configuration workflows.

To avoid inflating the system prompt and duplicating processes in memory, manage active MCP servers with `C:\Users\lenin\.gemini\config\mcp_profile.ps1`:

1. **On session start or workspace/stack switch**, run in PowerShell:
   ```powershell
   powershell -ExecutionPolicy Bypass -File "C:\Users\lenin\.gemini\config\mcp_profile.ps1" -Profile auto -Workspace "<ruta_actual_del_workspace>"
   ```
   (Use `-Add <name>` or `-Remove <name>` for one-off adjustments, or an explicit `-Profile <name>` when needed.)
2. **Available profiles:** `core` / `python` (`codebase-memory`, `ai-router`), `wordpress` (`codebase-memory`, `ai-router`, `wordpress`, `chrome-devtools`), `nextjs` (`codebase-memory`, `ai-router`, `chrome-devtools`, `cloudflare`, `cloudflare-docs`), `media` (`codebase-memory`, `ai-router`, `ffmpeg-avtool`, `gemini-genmedia`), `research` (`codebase-memory`, `ai-router`, `notebooklm-mcp`), and `auto`. (For WordPress plugin/UI verification tasks in this repo, use `wordpress` when WordPress/browser tools are needed.)
3. **Reload only on change:**
   - If the script reports `OK`, continue normally without reloading.
   - If the script reports `CHANGED`, notify the user in a single line which servers were enabled/disabled and prompt them to run `Ctrl + Shift + P` → `Developer: Reload Window`.
4. **Return to lightweight profile:** When closing web, media, or research tasks, switch back to `core` or `python`.
