#!/usr/bin/env python3
"""Elimina archivos residuales *:Zone.Identifier en Python puro (compatible 3.8+)."""

from __future__ import annotations

import argparse
import os
import sys
from pathlib import Path
from typing import List, Optional, Tuple

EXCLUDED_DIRS = frozenset({".git", "node_modules", "vendor", ".metrics"})
ZONE_SUFFIX = ":Zone.Identifier"


def configure_stdout() -> None:
    """Fuerza UTF-8 en stdout para evitar errores de codificacion en PowerShell 5.1."""
    try:
        if hasattr(sys.stdout, "reconfigure"):
            sys.stdout.reconfigure(encoding="utf-8", errors="replace")
    except Exception:
        pass


def find_zone_identifiers(root: Path) -> List[Path]:
    """Recorre root podando directorios excluidos y lista archivos *:Zone.Identifier."""
    matches: List[Path] = []
    for current_root, dirs, files in os.walk(str(root)):
        dirs[:] = [d for d in dirs if d not in EXCLUDED_DIRS]
        for filename in files:
            if filename.endswith(ZONE_SUFFIX):
                matches.append(Path(current_root) / filename)
    return sorted(matches)


def clean_zone_identifiers(
    root: Path, dry_run: bool = False
) -> Tuple[List[Path], List[Tuple[Path, str]]]:
    """Lista o elimina archivos *:Zone.Identifier bajo root."""
    targets = find_zone_identifiers(root)
    errors: List[Tuple[Path, str]] = []
    if dry_run:
        return targets, errors

    removed: List[Path] = []
    for target in targets:
        try:
            os.remove(str(target))
            removed.append(target)
        except OSError as exc:
            errors.append((target, str(exc)))
    return removed, errors


def parse_args(argv: Optional[List[str]] = None) -> argparse.Namespace:
    """Analiza los argumentos de linea de comandos."""
    default_root = Path(__file__).resolve().parent.parent
    parser = argparse.ArgumentParser(
        description="Limpia archivos NTFS *:Zone.Identifier sin usar find inline."
    )
    parser.add_argument(
        "--root",
        type=Path,
        default=default_root,
        help="Directorio raiz a inspeccionar (default: raiz del repositorio).",
    )
    parser.add_argument(
        "--dry-run",
        action="store_true",
        help="Muestra los archivos que se eliminarian sin borrarlos.",
    )
    parser.add_argument(
        "--quiet",
        action="store_true",
        help="Reduce la salida al resumen final.",
    )
    return parser.parse_args(argv)


def main(argv: Optional[List[str]] = None) -> int:
    """Punto de entrada principal del script."""
    configure_stdout()
    args = parse_args(argv)
    root = args.root.resolve()

    if not root.is_dir():
        print(f"ERROR: El directorio raiz no existe: {root}", file=sys.stderr)
        return 1

    processed, errors = clean_zone_identifiers(root, dry_run=args.dry_run)
    mode_label = "DRY-RUN" if args.dry_run else "CLEAN"

    if not args.quiet:
        for path in processed:
            action = "Detectado" if args.dry_run else "Eliminado"
            print(f"[{mode_label}] {action}: {path}")
        for path, err in errors:
            print(f"[ERROR] No se pudo eliminar {path}: {err}", file=sys.stderr)

    print(
        f"[{mode_label}] Raiz: {root} | Archivos *:Zone.Identifier: {len(processed)} | Errores: {len(errors)}"
    )
    return 1 if errors else 0


if __name__ == "__main__":
    raise SystemExit(main())
