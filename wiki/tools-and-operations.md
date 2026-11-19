# Tools, Operations & Testing Playbooks

> Part of the [PressVitals Site Auditor LLM Wiki](index.md).

## 1. Codebase Knowledge Graph (`codebase-memory-mcp`)

This project integrates `codebase-memory-mcp` for structural codebase queries.

> [!IMPORTANT]
> **Code Discovery Priority Order:**
> BEFORE reading large source files or performing global `grep` searches across the repository, agents **MUST** query the knowledge graph first using MCP tools:
> 1. `search_graph` — Find functions, classes, routes by name pattern (e.g. `search_graph(project="home-merolhack-fl-pressvitals-site-auditor", name_pattern=".*check_.*")`).
> 2. `trace_path` — Trace caller/callee relationships.
> 3. `get_code_snippet` — Fetch exact source code for a symbol by `qualified_name`.
> 4. `query_graph` — Run Cypher queries for complex structural dependencies.

### WordPress File Inspection & Live Site Analysis
- **DO NOT USE WP FILE MANAGER** in the WordPress browser admin to inspect files.
- All WordPress core, plugin, and theme files from the live environment (Freelance México) are available locally in the synchronized repository:
  - Local Path: `\\wsl$\Ubuntu-20.04\home\merolhack\fl\freelancemexico` (or `/home/merolhack/fl/freelancemexico` in WSL).
- To inspect code structures, functions, and plugin architecture of the live site, query the codebase memory knowledge graph directly with:
  - Project: `home-merolhack-fl-freelancemexico` (e.g. `search_graph(project="home-merolhack-fl-freelancemexico", name_pattern=".*")`).

---

## 2. Environment & Docker Operations

Running Composer or PHPCS directly in the raw WSL environment can fail due to PHP extension discrepancies. Always use the provided multi-version Docker containers:

### Docker Testing Commands
```bash
# Start core test set: wp-latest (7.1.5), wp-next (7.2 RC), wp-71-outdated (7.1.4)
docker compose up -d

# Start full compatibility & update-alert matrix (adds 7.0, 6.9, 6.8, 6.0, ionos)
docker compose --profile compat up -d

# Run PHPUnit test suite inside latest stable container (Zero-Hang Protocol)
timeout 180s docker compose exec -T -w /var/www/html/wp-content/plugins/pressvitals-site-auditor wp-latest vendor/bin/phpunit < /dev/null

# Run PHPCS checks (WordPress-Core ruleset)
timeout 120s docker compose exec -T -w /var/www/html/wp-content/plugins/pressvitals-site-auditor wp-latest vendor/bin/phpcs < /dev/null
```

### Multi-Hosting Architecture Test Matrix (`.docker/docker-compose.hosting.yml`)
To emulate and test against real-world shared, dedicated, and community hosting stacks (Hostinger, SiteGround, HostGator, DreamHost, Liquid Web, TMDHosting, etc.):

```bash
# Shared Hosting: cPanel Classic (8090), LEMP FPM (8091), OpenLiteSpeed (8092)
docker compose -f .docker/docker-compose.hosting.yml --env-file .docker/.env.hosting --profile shared up -d

# Dedicated Hosting: LAMP Dedicated (8093), LEMP MariaDB 11 (8094), WP Redis (8095)
docker compose -f .docker/docker-compose.hosting.yml --env-file .docker/.env.hosting --profile dedicated up -d

# Community Shared Stacks: vagkaefer/cpanel (8096), wellwelwel/shared (8097)
docker compose -f .docker/docker-compose.hosting.yml --env-file .docker/.env.hosting --profile community up -d

# Tear down all test stacks and volumes
docker compose -f .docker/docker-compose.hosting.yml --env-file .docker/.env.hosting --profile shared --profile dedicated --profile community down -v
```

### Mandatory Post-Release Docker Cleanup Protocol [STRICT]
Immediately upon completing the release commit, push, and verification of a new version, agents **MUST** execute:
1. **Limpieza de Servicios y Volúmenes de Compose**:
   ```bash
   docker compose -f .docker/docker-compose.hosting.yml --env-file .docker/.env.hosting --profile shared --profile dedicated --profile community down -v
   ```
2. **Liberación Total de Espacio en Docker Desktop (Bajo Demanda)**:
   ```bash
   docker rmi -f docker-cpanel-classic docker-shared-lemp-fpm docker-litespeed docker-lamp-dedicated docker-lemp-dedicated-fpm docker-wp-redis-fpm litespeedtech/openlitespeed:1.8.2-lsphp81 wellwelwel/php:8-shared-based vagkaefer/php-to-cpanel-website:8.3 2>/dev/null
   docker container prune -f
   docker image prune -f
   docker builder prune -a -f
   ```
This prevents disk saturation on Windows / WSL2 host environments while guaranteeing test idempotency.


### Git Push Authentication Constraint
The local terminal environment can hang indefinitely on interactive credential prompts. Always use the explicit PAT URL when pushing to GitHub:
```bash
git push https://merolhack:<PAT>@github.com/merolhack/pressvitals-site-auditor.git main
```

---

## 3. Testing & CI/CD Pipeline

### Local Unit Testing (PHPUnit)
- Tests reside in `tests/test-engine.php`.
- **Mocking External HTTP**: Do **NOT** make live external network requests for probes such as `check_security_headers`, `check_stray_files`, or `check_homepage_indexable`. Always use WordPress core's `pre_http_request` filter to mock HTTP responses deterministically.

### Continuous Integration Workflows
Located in `.github/workflows/`:
1. `tests.yml`: Runs PHPUnit across WordPress matrix versions (6.3 through latest).
2. `code-quality.yml`: Executes PHPCS and official `wordpress/plugin-check-action@v1`.
3. `deploy.yml`: Pushes tags to WordPress.org SVN upon GitHub Release publication.
