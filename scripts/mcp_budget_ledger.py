#!/usr/bin/env python3
"""Consolida telemetria local y global de agentes MCP y genera reporte de presupuesto y alertas."""

from __future__ import annotations

import argparse
import json
import math
import os
import sys
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

SENSITIVE_CATEGORIES = frozenset(
    {"secretos_offline", "secretos", "secrets", "offline", "pii"}
)
FAIL_STATUSES = frozenset({"fail", "error"})


def configure_stdout() -> None:
    """Fuerza UTF-8 en stdout para evitar errores de codificacion en PowerShell 5.1."""
    try:
        if hasattr(sys.stdout, "reconfigure"):
            sys.stdout.reconfigure(encoding="utf-8", errors="replace")
    except Exception:
        pass


def default_global_log_path() -> Path:
    """Devuelve la ruta al log global segun el sistema operativo (Windows o WSL)."""
    if os.name == "nt":
        return Path(
            r"C:\Users\lenin\AppData\Local\Xeon-Nexus-Sentinel\logs\agent-telemetry.jsonl"
        )
    return Path(
        "/mnt/c/Users/lenin/AppData/Local/Xeon-Nexus-Sentinel/logs/agent-telemetry.jsonl"
    )


def default_local_log_path() -> Path:
    """Devuelve la ruta al log local dentro del repositorio."""
    repo_root = Path(__file__).resolve().parent.parent
    return repo_root / ".metrics" / "ai_telemetry.jsonl"


def load_jsonl(path: Path, source_name: str) -> Tuple[List[Dict[str, Any]], int]:
    """Carga un archivo JSONL ignorando lineas vacias o corruptas."""
    if not path.is_file():
        return [], 0

    records: List[Dict[str, Any]] = []
    corrupt_lines = 0
    with path.open("r", encoding="utf-8", errors="replace") as handle:
        for raw_line in handle:
            line = raw_line.strip()
            if not line:
                continue
            try:
                item = json.loads(line)
            except json.JSONDecodeError:
                corrupt_lines += 1
                continue
            if isinstance(item, dict):
                item["_source"] = source_name
                records.append(item)
            else:
                corrupt_lines += 1
    return records, corrupt_lines


def to_int(value: Any, default: int = 0) -> int:
    """Convierte un valor a entero de forma segura."""
    if value is None or isinstance(value, bool):
        return default
    try:
        return int(value)
    except (TypeError, ValueError):
        return default


def to_float(value: Any) -> Optional[float]:
    """Convierte un valor a flotante si es valido."""
    if value is None or isinstance(value, bool):
        return None
    try:
        return float(value)
    except (TypeError, ValueError):
        return None


def percentile_95(values: List[float]) -> float:
    """Calcula el percentil 95 (metodo nearest-rank)."""
    if not values:
        return 0.0
    ordered = sorted(values)
    index = max(0, math.ceil(0.95 * len(ordered)) - 1)
    return ordered[index]


def is_sensitive_record(record: Dict[str, Any]) -> bool:
    """Determina si una llamada corresponde a una tarea sensible u offline."""
    if record.get("sensitive") is True:
        return True
    category = str(record.get("category") or "").strip().lower()
    return category in SENSITIVE_CATEGORIES


def is_ollama_provider(provider: str) -> bool:
    """Indica si el proveedor corresponde a ollama-local o ollama."""
    normalized = provider.strip().lower()
    return normalized == "ollama-local" or normalized.startswith("ollama")


def analyze_records(records: List[Dict[str, Any]]) -> Dict[str, Any]:
    """Agrupa metricas por (provider, model) y evalua las reglas de alerta."""
    groups: Dict[Tuple[str, str], Dict[str, Any]] = {}
    non_sensitive_calls = 0
    non_sensitive_ollama_calls = 0

    for rec in records:
        provider = str(rec.get("provider") or "unknown").strip()
        model = str(rec.get("model") or "unknown").strip()
        calls = max(1, to_int(rec.get("calls"), 1))
        in_tokens = max(0, to_int(rec.get("est_in_tokens"), 0))
        out_tokens = max(0, to_int(rec.get("est_out_tokens"), 0))
        duration = to_float(rec.get("duration_ms"))
        status = str(rec.get("status") or "").strip().lower()
        quota_pct = to_float(rec.get("quota_remaining_pct"))
        quota_flag = bool(rec.get("quota_alert"))

        key = (provider, model)
        if key not in groups:
            groups[key] = {
                "provider": provider,
                "model": model,
                "records": 0,
                "calls": 0,
                "in_tokens": 0,
                "out_tokens": 0,
                "failures": 0,
                "durations": [],
                "last_quota_pct": None,
                "quota_alert": False,
            }

        entry = groups[key]
        entry["records"] += 1
        entry["calls"] += calls
        entry["in_tokens"] += in_tokens
        entry["out_tokens"] += out_tokens
        if status in FAIL_STATUSES:
            entry["failures"] += 1
        if duration is not None and duration >= 0:
            entry["durations"].append(duration)
        if quota_pct is not None:
            entry["last_quota_pct"] = quota_pct
        if quota_flag:
            entry["quota_alert"] = True

        if not is_sensitive_record(rec):
            non_sensitive_calls += calls
            if is_ollama_provider(provider):
                non_sensitive_ollama_calls += calls

    rows: List[Dict[str, Any]] = []
    alerts: List[str] = []

    for key in sorted(groups.keys()):
        entry = groups[key]
        rec_count = entry["records"]
        call_count = entry["calls"]
        fail_pct = (entry["failures"] / rec_count) * 100.0 if rec_count else 0.0
        p95_ms = percentile_95(entry["durations"])
        last_quota = entry["last_quota_pct"]

        rows.append(
            {
                "provider": entry["provider"],
                "model": entry["model"],
                "calls": call_count,
                "records": rec_count,
                "in_tokens": entry["in_tokens"],
                "out_tokens": entry["out_tokens"],
                "fail_pct": round(fail_pct, 1),
                "p95_ms": round(p95_ms, 1),
                "quota_remaining_pct": (
                    round(last_quota, 2) if last_quota is not None else None
                ),
            }
        )

        if last_quota is not None and last_quota <= 20.0:
            alerts.append(
                f"ALERTA CUOTA: {entry['provider']} ({entry['model']}) con cuota restante {last_quota:.2f}% (≤ 20%)."
            )
        elif entry["quota_alert"]:
            alerts.append(
                f"ALERTA CUOTA: {entry['provider']} ({entry['model']}) reporto quota_alert=true."
            )

        if max(call_count, rec_count) >= 3 and fail_pct > 10.0:
            alerts.append(
                f"ALERTA ESTABILIDAD: {entry['provider']} ({entry['model']}) con {fail_pct:.1f}% de fallos (> 10% en {rec_count} registros / {call_count} llamadas)."
            )

    ollama_non_sensitive_pct = (
        (non_sensitive_ollama_calls / non_sensitive_calls) * 100.0
        if non_sensitive_calls > 0
        else 0.0
    )
    if non_sensitive_calls > 0 and ollama_non_sensitive_pct > 25.0:
        alerts.append(
            f"ALERTA ROUTING: ollama-local recibio {ollama_non_sensitive_pct:.1f}% ({non_sensitive_ollama_calls}/{non_sensitive_calls}) de llamadas no-sensibles (> 25%)."
        )

    return {
        "rows": rows,
        "alerts": alerts,
        "non_sensitive_calls": non_sensitive_calls,
        "non_sensitive_ollama_calls": non_sensitive_ollama_calls,
        "ollama_non_sensitive_pct": round(ollama_non_sensitive_pct, 1),
    }


def render_markdown(
    summary: Dict[str, Any],
    local_path: Path,
    local_count: int,
    global_path: Path,
    global_count: int,
    corrupt_count: int,
) -> str:
    """Formatea el resumen de telemetria en Markdown."""
    lines: List[str] = [
        "## MCP Budget & Telemetry Ledger",
        "",
        f"- **Log local**: `{local_path}` ({local_count} registros)",
        f"- **Log global**: `{global_path}` ({global_count} registros)",
        f"- **Lineas corruptas ignoradas**: {corrupt_count}",
        (
            f"- **Routing no-sensible a ollama-local**: "
            f"{summary['ollama_non_sensitive_pct']:.1f}% "
            f"({summary['non_sensitive_ollama_calls']}/{summary['non_sensitive_calls']} llamadas)"
        ),
        "",
        "| Proveedor | Modelo | Llamadas | In Tokens | Out Tokens | Fallo % | P95 (ms) | Cuota % |",
        "| :--- | :--- | ---: | ---: | ---: | ---: | ---: | ---: |",
    ]

    if not summary["rows"]:
        lines.append("| (sin datos) | - | 0 | 0 | 0 | 0.0% | 0.0 | N/A |")
    else:
        for row in summary["rows"]:
            quota_str = (
                f"{row['quota_remaining_pct']:.2f}%"
                if row["quota_remaining_pct"] is not None
                else "N/A"
            )
            lines.append(
                f"| {row['provider']} | {row['model']} | {row['calls']} | "
                f"{row['in_tokens']} | {row['out_tokens']} | {row['fail_pct']:.1f}% | "
                f"{row['p95_ms']:.1f} | {quota_str} |"
            )

    lines.extend(["", "### Alertas", ""])
    if summary["alerts"]:
        for alert in summary["alerts"]:
            lines.append(f"- {alert}")
    else:
        lines.append("- Sin alertas activas.")

    return "\n".join(lines)


def parse_args(argv: Optional[List[str]] = None) -> argparse.Namespace:
    """Analiza los argumentos de linea de comandos."""
    parser = argparse.ArgumentParser(
        description="Consolida telemetria MCP local y global y evalua alertas."
    )
    parser.add_argument(
        "--local-log",
        type=Path,
        default=default_local_log_path(),
        help="Ruta al archivo JSONL local (default: .metrics/ai_telemetry.jsonl).",
    )
    parser.add_argument(
        "--global-log",
        type=Path,
        default=default_global_log_path(),
        help="Ruta al archivo JSONL global de telemetria.",
    )
    parser.add_argument(
        "--summary-md",
        action="store_true",
        help="Imprime el resumen en formato tabla Markdown (modo por defecto).",
    )
    parser.add_argument(
        "--json",
        action="store_true",
        help="Imprime el resultado estructurado en JSON.",
    )
    return parser.parse_args(argv)


def main(argv: Optional[List[str]] = None) -> int:
    """Punto de entrada principal del script."""
    configure_stdout()
    args = parse_args(argv)

    local_records, local_corrupt = load_jsonl(args.local_log, "local")
    global_records, global_corrupt = load_jsonl(args.global_log, "global")
    all_records = local_records + global_records
    summary = analyze_records(all_records)

    if args.json:
        payload = {
            "sources": {
                "local": {"path": str(args.local_log), "records": len(local_records)},
                "global": {"path": str(args.global_log), "records": len(global_records)},
                "corrupt_lines": local_corrupt + global_corrupt,
            },
            "summary": summary,
        }
        print(json.dumps(payload, indent=2, ensure_ascii=False))
    else:
        print(
            render_markdown(
                summary=summary,
                local_path=args.local_log,
                local_count=len(local_records),
                global_path=args.global_log,
                global_count=len(global_records),
                corrupt_count=local_corrupt + global_corrupt,
            )
        )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
