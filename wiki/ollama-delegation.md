# Secondary Model Delegation & Context Governance (`ai-router`)

> Part of the [PressVitals Site Auditor LLM Wiki](index.md).

## 1. Política Vigente de Enrutamiento

Para maximizar la eficiencia de tokens, reducir latencia y preservar el contexto del agente principal, toda tarea mecánica, repetitiva o aislada **MUST** delegarse mediante el punto de entrada único:

- **`ai-router` → `delegar_ia(prompt, task_type, sensitive)`**

### Matriz de Proveedores y Fallbacks

| Tipo de Tarea | Proveedor Primario | Modelo | Fallback Único |
| :--- | :--- | :--- | :--- |
| **Copy, wiki, docs, resúmenes, diffs, boilerplate (sin secretos)** | **`groq-cloud`** | `openai/gpt-oss-120b` (`gpt-oss-20b` formato simple) | `nvidia-nim` (`lightning`) |
| **Arquitectura, priorización P0–P3, contexto largo** | **`nvidia-nim`** | `lightning` | `groq-cloud` (`openai/gpt-oss-120b`) |
| **Visión / capturas / mockups** | **`nvidia-nim`** | `super_vl` | Ninguno |
| **Secretos (`.env`, tokens, llaves SSH, PII) u offline (≤ 1.5 KB)** | **`ollama-local`** | `qwen3:8b-agent` (`offline_only=True`) | **Ninguno (fail-closed)** |

---

## 2. Matriz de Delegación Obligatoria ("MUST")

| Tipo de Tarea | Acción Requerida | Ruta / Proveedor |
| :--- | :---: | :--- |
| **Docstrings, comentarios y anotaciones de tipo (sin secretos)** | **MUST DELEGATE** | `ai-router` → `groq-cloud` (`openai/gpt-oss-120b`) |
| **Boilerplate repetitivo y formateo de estructuras (sin secretos)** | **MUST DELEGATE** | `ai-router` → `groq-cloud` (`openai/gpt-oss-120b` / `gpt-oss-20b`) |
| **Limpieza de Markdown, regex, diffs y resúmenes (sin secretos)** | **MUST DELEGATE** | `ai-router` → `groq-cloud` (`openai/gpt-oss-120b`) |
| **Traducciones y redacción aislada (sin secretos)** | **MUST DELEGATE** | `ai-router` → `groq-cloud` (`openai/gpt-oss-120b`) |
| **Arquitectura aislada, priorización P0–P3 o visión** | **MUST DELEGATE** | `ai-router` → `nvidia-nim` (`lightning` / `super_vl`) |
| **Secretos (`.env`, tokens, llaves SSH, PII) u offline (≤ 1.5 KB)** | **MUST DELEGATE** | `ai-router` → `ollama-local` (`qwen3:8b-agent`, `offline_only=True`, fail-closed) |
| **Decisiones de arquitectura con contexto multi-archivo** | **DO NOT DELEGATE** | Agente Principal (Antigravity) |
| **Refactorizaciones que tocan múltiples archivos** | **DO NOT DELEGATE** | Agente Principal (Antigravity) |
| **Operaciones de Git, CI/CD y despliegues** | **DO NOT DELEGATE** | Agente Principal (Antigravity) |
| **Políticas de WordPress.org, seguridad y auditorías** | **DO NOT DELEGATE** | Agente Principal (Antigravity) |

---

## 3. Control de Historial (Eficiencia de Contexto)

1. Mantener **1 sola fase por conversación**: no mezclar auditoría, Docker, CI/CD, releases y SEO en un mismo hilo.
2. Al cambiar de fase, generar un handoff ≤ 2 KB con el estado verificado y ejecutar `/compact` o abrir una conversación nueva.

---

## 4. Regla PowerShell 5.1 → WSL (Anti-Quoting)

- Queda prohibido pasar comillas dobles anidadas o pipes `|` inline dentro de `wsl.exe -- bash -c`.
- Ejecutar siempre scripts `.py` o `.sh` dedicados con `timeout <N>s ... < /dev/null`.

---

## 5. Scripts Operativos del Repositorio

- **`scripts/mcp_budget_ledger.py`**: Consolida telemetría local (`.metrics/ai_telemetry.jsonl`) y global (`/mnt/c/Users/lenin/AppData/Local/Xeon-Nexus-Sentinel/logs/agent-telemetry.jsonl` o su ruta Windows equivalente), calculando `Fallo %`, `P95`, alertas de cuota (`≤ 20%`), `ALERTA ESTABILIDAD` (`> 10%` fallos con `≥ 3` llamadas) y `ALERTA ROUTING` (`ollama-local > 25%` en tareas no-sensibles).
  - Uso: `python3 scripts/mcp_budget_ledger.py --summary-md`
- **`scripts/clean_ntfs_zones.py`**: Elimina archivos residuales `*:Zone.Identifier` en Python puro (3.8+) excluyendo `.git`, `node_modules`, `vendor` y `.metrics`, sin usar `find` inline.
  - Uso: `python3 scripts/clean_ntfs_zones.py --dry-run`
