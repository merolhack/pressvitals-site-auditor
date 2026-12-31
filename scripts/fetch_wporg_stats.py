#!/usr/bin/env python3
"""
fetch_wporg_stats.py — Automated WordPress.org Plugin Stats Fetcher & Baseline Tracker.

Fetches REAL public metrics from the official WordPress.org Plugins Info API 1.2:
  - active_installs
  - downloaded (lifetime)
  - rating (0-100), num_ratings, ratings breakdown (1..5)
  - version, last_updated, tested, requires

Never fabricates metrics: if the API fails or a field is unavailable, records null / error status.
Maintains:
  - data/wporg-stats-latest.json
  - data/wporg-stats-history.json (append-only time-series with baselines)
  - data/wporg-stats-report.md (summary dashboard with deltas & anomaly alerts)
"""

from __future__ import annotations

import argparse
import json
import sys
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Dict, List, Optional

REPO_ROOT = Path(__file__).resolve().parent.parent
DATA_DIR = REPO_ROOT / "data"
LATEST_PATH = DATA_DIR / "wporg-stats-latest.json"
HISTORY_PATH = DATA_DIR / "wporg-stats-history.json"
REPORT_PATH = DATA_DIR / "wporg-stats-report.md"

DEFAULT_SLUGS = [
    "pressvitals-site-auditor",
    "pressvitals-pay-with-codi",
]

WPORG_API_BASE = "https://api.wordpress.org/plugins/info/1.2/"


def fetch_plugin_info(slug: str, timeout: int = 15) -> Dict[str, Any]:
    params = {
        "action": "plugin_information",
        "request[slug]": slug,
        "request[fields][downloaded]": "1",
        "request[fields][active_installs]": "1",
        "request[fields][ratings]": "1",
        "request[fields][num_ratings]": "1",
        "request[fields][rating]": "1",
        "request[fields][version]": "1",
        "request[fields][last_updated]": "1",
        "request[fields][tested]": "1",
        "request[fields][requires]": "1",
        "request[fields][short_description]": "0",
        "request[fields][sections]": "0",
    }
    url = f"{WPORG_API_BASE}?{urllib.parse.urlencode(params)}"
    req = urllib.request.Request(
        url,
        headers={
            "User-Agent": "PressVitals-Stats-Bot/1.0 (+https://wordpress.org/plugins/pressvitals-site-auditor/)",
            "Accept": "application/json",
        },
    )
    fetched_at = datetime.now(timezone.utc).isoformat()
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            status_code = resp.getcode()
            raw = resp.read().decode("utf-8", errors="replace")
        data = json.loads(raw)
        if not isinstance(data, dict) or data.get("error"):
            return {
                "slug": slug,
                "status": "error",
                "http_status": status_code,
                "fetched_at": fetched_at,
                "error": str(data.get("error", "Unexpected API response")) if isinstance(data, dict) else "Non-object JSON",
            }
        return {
            "slug": data.get("slug") or slug,
            "name": data.get("name"),
            "status": "ok",
            "http_status": status_code,
            "fetched_at": fetched_at,
            "version": data.get("version"),
            "active_installs": int(data["active_installs"]) if isinstance(data.get("active_installs"), (int, float)) else None,
            "downloaded": int(data["downloaded"]) if isinstance(data.get("downloaded"), (int, float)) else None,
            "rating": float(data["rating"]) if isinstance(data.get("rating"), (int, float)) else None,
            "num_ratings": int(data["num_ratings"]) if isinstance(data.get("num_ratings"), (int, float)) else None,
            "ratings": data.get("ratings") if isinstance(data.get("ratings"), dict) else None,
            "last_updated": data.get("last_updated"),
            "tested": data.get("tested"),
            "requires": data.get("requires"),
        }
    except urllib.error.HTTPError as exc:
        return {
            "slug": slug,
            "status": "error",
            "http_status": exc.code,
            "fetched_at": fetched_at,
            "error": f"HTTP {exc.code}: {exc.reason}",
        }
    except (urllib.error.URLError, TimeoutError, ValueError, OSError) as exc:
        return {
            "slug": slug,
            "status": "error",
            "http_status": None,
            "fetched_at": fetched_at,
            "error": f"{type(exc).__name__}: {exc}",
        }


def load_json(path: Path, default: Any) -> Any:
    if not path.is_file():
        return default
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return default


def atomic_write_text(path: Path, content: str) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(path.suffix + ".tmp")
    with open(tmp, "w", encoding="utf-8", newline="\n") as fh:
        fh.write(content)
    tmp.replace(path)


def compute_deltas_and_alerts(
    snapshot: Dict[str, Any], history: List[Dict[str, Any]]
) -> Dict[str, Any]:
    alerts: List[Dict[str, str]] = []
    deltas: Dict[str, Dict[str, Any]] = {}

    for slug, current in snapshot["plugins"].items():
        if current.get("status") != "ok":
            alerts.append(
                {
                    "severity": "warn",
                    "slug": slug,
                    "message": f"WP.org API error: {current.get('error', 'unknown')}",
                }
            )
            deltas[slug] = {"status": "unavailable"}
            continue

        prev_ok: Optional[Dict[str, Any]] = None
        baseline_ok: Optional[Dict[str, Any]] = None
        for entry in history:
            p = entry.get("plugins", {}).get(slug)
            if p and p.get("status") == "ok":
                if baseline_ok is None:
                    baseline_ok = p
                prev_ok = p

        d_info: Dict[str, Any] = {"status": "ok"}
        for metric in ("active_installs", "downloaded", "num_ratings"):
            cur_val = current.get(metric)
            prev_val = prev_ok.get(metric) if prev_ok else None
            base_val = baseline_ok.get(metric) if baseline_ok else None
            d_prev = (cur_val - prev_val) if (cur_val is not None and prev_val is not None) else None
            d_base = (cur_val - base_val) if (cur_val is not None and base_val is not None) else None
            d_info[metric] = {
                "current": cur_val,
                "previous": prev_val,
                "baseline": base_val,
                "delta_vs_prev": d_prev,
                "delta_vs_baseline": d_base,
            }
            if d_prev is not None and d_prev < 0:
                alerts.append(
                    {
                        "severity": "high",
                        "slug": slug,
                        "message": f"Regression detected: {metric} dropped from {prev_val} to {cur_val} ({d_prev})",
                    }
                )
        deltas[slug] = d_info

    return {"deltas": deltas, "alerts": alerts}


def render_markdown(
    snapshot: Dict[str, Any], analysis: Dict[str, Any], history_len: int
) -> str:
    lines = [
        "# WordPress.org Plugin Stats Report",
        "",
        f"- **Fetched UTC:** `{snapshot['fetched_at']}`",
        f"- **Snapshots in History:** `{history_len}`",
        f"- **Source:** Official `api.wordpress.org/plugins/info/1.2/` (never fabricated)",
        "",
        "| Plugin Slug | Status | Version | Active Installs | Downloads | Δ Downloads (vs prev / baseline) | Rating | Ratings Count | Last Updated | Tested WP |",
        "| :--- | :---: | :---: | :---: | :---: | :---: | :---: | :---: | :---: | :---: |",
    ]

    for slug, info in snapshot["plugins"].items():
        if info.get("status") != "ok":
            lines.append(
                f"| `{slug}` | ERROR | — | — | — | — | — | — | — | `{info.get('error', 'error')}` |"
            )
            continue
        d = analysis["deltas"].get(slug, {}).get("downloaded", {})
        dp = d.get("delta_vs_prev")
        db = d.get("delta_vs_baseline")
        delta_str = f"{dp:+d} / {db:+d}" if (dp is not None and db is not None) else "baseline"
        inst = str(info["active_installs"]) if info["active_installs"] is not None else "n/a"
        dl = str(info["downloaded"]) if info["downloaded"] is not None else "n/a"
        rating = f"{info['rating']}/100" if info["rating"] is not None else "n/a"
        rcount = str(info["num_ratings"]) if info["num_ratings"] is not None else "n/a"
        lines.append(
            f"| `{slug}` | OK | `{info.get('version') or 'n/a'}` | `{inst}` | `{dl}` | `{delta_str}` | `{rating}` | `{rcount}` | `{info.get('last_updated') or 'n/a'}` | `{info.get('tested') or 'n/a'}` |"
        )

    lines.append("")
    alerts = analysis.get("alerts", [])
    if alerts:
        lines.append("## Anomaly & Error Alerts")
        lines.append("")
        for a in alerts:
            lines.append(f"- **[{a['severity'].upper()}] `{a['slug']}`:** {a['message']}")
    else:
        lines.append("## Anomaly & Error Alerts")
        lines.append("")
        lines.append("- None. All plugins responded cleanly with no regressions.")
    lines.append("")
    return "\n".join(lines)


def main() -> int:
    parser = argparse.ArgumentParser(description="Fetch real WordPress.org plugin stats and track baselines.")
    parser.add_argument("--slugs", nargs="+", default=DEFAULT_SLUGS, help="WordPress.org plugin slugs.")
    parser.add_argument("--timeout", type=int, default=15, help="HTTP timeout in seconds.")
    parser.add_argument("--no-write", action="store_true", help="Dry run: do not write history/latest/report files.")
    parser.add_argument("--fail-on-error", action="store_true", help="Exit 1 if any plugin API call fails.")
    parser.add_argument("--history-file", type=Path, default=HISTORY_PATH, help="Path to history JSON.")
    parser.add_argument("--latest-file", type=Path, default=LATEST_PATH, help="Path to latest JSON.")
    parser.add_argument("--report-file", type=Path, default=REPORT_PATH, help="Path to Markdown report.")
    args = parser.parse_args()

    fetched_at = datetime.now(timezone.utc).isoformat()
    plugins: Dict[str, Any] = {}
    had_error = False
    for slug in args.slugs:
        info = fetch_plugin_info(slug, timeout=args.timeout)
        plugins[slug] = info
        if info.get("status") != "ok":
            had_error = True

    snapshot = {
        "fetched_at": fetched_at,
        "source": WPORG_API_BASE,
        "plugins": plugins,
    }

    raw_history = load_json(args.history_file, {"snapshots": []})
    snapshots: List[Dict[str, Any]] = raw_history.get("snapshots", []) if isinstance(raw_history, dict) else []
    analysis = compute_deltas_and_alerts(snapshot, snapshots)
    snapshot["deltas"] = analysis["deltas"]
    snapshot["alerts"] = analysis["alerts"]

    updated_snapshots = snapshots + [
        {
            "fetched_at": fetched_at,
            "plugins": {
                s: {
                    k: v
                    for k, v in p.items()
                    if k in ("slug", "status", "version", "active_installs", "downloaded", "rating", "num_ratings", "last_updated", "tested", "requires", "error")
                }
                for s, p in plugins.items()
            },
        }
    ]
    # Keep last 365 daily snapshots to stay bounded.
    if len(updated_snapshots) > 365:
        updated_snapshots = updated_snapshots[-365:]

    report_md = render_markdown(snapshot, analysis, len(updated_snapshots))
    print(report_md)

    if not args.no_write:
        atomic_write_text(args.latest_file, json.dumps(snapshot, indent=2, ensure_ascii=False) + "\n")
        atomic_write_text(
            args.history_file,
            json.dumps(
                {
                    "schema_version": 1,
                    "baseline_at": updated_snapshots[0]["fetched_at"],
                    "updated_at": fetched_at,
                    "snapshots": updated_snapshots,
                },
                indent=2,
                ensure_ascii=False,
            )
            + "\n",
        )
        atomic_write_text(args.report_file, report_md)

    if had_error and args.fail_on_error:
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
