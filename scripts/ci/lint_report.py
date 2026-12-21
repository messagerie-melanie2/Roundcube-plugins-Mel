#!/usr/bin/env python3
"""Convertit la sortie d'un linter en annotations GitHub et en fragment Markdown.

Usage :
    lint_report.py eslint <sortie.json> [--markdown <fragment.md>]
    lint_report.py php    <sortie.txt>  [--markdown <fragment.md>]

- eslint : sortie de `eslint -f json`.
- php    : sortie concaténée de `php -d display_errors=1 -l <fichier>`.

Effets :
- annotations `::error` / `::warning` sur stdout : GitHub les affiche à la ligne
  concernée dans « Files changed » (10 erreurs + 10 warnings par étape au plus) ;
- un résumé lisible dans le log ;
- avec --markdown : un fragment listant TOUTES les entrées (tronqué à
  MAX_MD_ENTRIES), destiné au commentaire de PR. Le fichier n'est pas créé s'il
  n'y a rien à signaler.

Le code retour est toujours 0 : c'est l'étape appelante qui conserve le verdict
du linter. Le fragment est publié par un job sans droit sur le code ; il est
construit pour ne contenir aucun Markdown actif (valeurs entre backticks).
"""
import argparse
import json
import os
import re
import sys

MAX_ANNOTATIONS = 200
MAX_MD_ENTRIES = 50
MAX_MESSAGE_LENGTH = 200

PHP_LINE = re.compile(
    r"^(?:PHP )?(Parse error|Fatal error|Warning|Deprecated|Notice):\s+(.*) in (.+) on line (\d+)\s*$"
)


def escape_data(value):
    return value.replace("%", "%25").replace("\r", "%0D").replace("\n", "%0A")


def escape_property(value):
    return escape_data(value).replace(":", "%3A").replace(",", "%2C")


def relative_path(path):
    return os.path.relpath(path) if os.path.isabs(path) else path


def parse_eslint(path):
    if not os.path.isfile(path) or os.path.getsize(path) == 0:
        print("ESLint n'a produit aucun rapport JSON (erreur de configuration ?).")
        return []
    with open(path, encoding="utf-8") as handle:
        results = json.load(handle)

    findings = []
    for result in results:
        file = relative_path(result["filePath"])
        for message in result.get("messages", []):
            text = message.get("message", "")
            if text.startswith("File ignored"):
                continue
            is_error = message.get("severity") == 2 or message.get("fatal")
            findings.append({
                "level": "error" if is_error else "warning",
                "file": file,
                "line": message.get("line") or 1,
                "col": message.get("column") or 1,
                "rule": message.get("ruleId") or "erreur-de-syntaxe",
                "message": text,
            })
    return findings


def parse_php(path):
    if not os.path.isfile(path):
        return []
    findings = []
    seen = set()
    with open(path, encoding="utf-8", errors="replace") as handle:
        for raw_line in handle:
            match = PHP_LINE.match(raw_line.rstrip("\n"))
            if not match:
                continue
            kind, text, file, line = match.groups()
            key = (kind, text, file, line)
            if key in seen:
                continue
            seen.add(key)
            findings.append({
                "level": "error" if kind in ("Parse error", "Fatal error") else "warning",
                "file": relative_path(file),
                "line": int(line),
                "col": 1,
                "rule": kind.lower().replace(" ", "-"),
                "message": text,
            })
    return findings


def sort_key(finding):
    return (finding["level"] != "error", finding["file"], finding["line"])


def emit_annotations(tool, findings):
    for finding in findings[:MAX_ANNOTATIONS]:
        title = escape_property(f"{tool} {finding['rule']}")
        print(
            f"::{finding['level']} file={escape_property(finding['file'])},"
            f"line={finding['line']},col={finding['col']},title={title}::"
            f"{escape_data(finding['message'])}"
        )


def print_summary(tool, findings):
    errors = sum(1 for f in findings if f["level"] == "error")
    warnings = len(findings) - errors
    print(f"{tool} : {errors} erreur(s), {warnings} warning(s)")
    for finding in findings:
        print(
            f"  {finding['file']}:{finding['line']}:{finding['col']}  "
            f"{finding['level']:<7} {finding['rule']}  {finding['message']}"
        )


def code(value):
    """Valeur non fiable → entre backticks, sans backtick ni retour à la ligne."""
    value = value.replace("`", "").replace("\r", " ").replace("\n", " ")
    return f"`{value[:MAX_MESSAGE_LENGTH]}`"


def write_markdown(tool, findings, path):
    if not findings:
        if os.path.exists(path):
            os.remove(path)
        return
    errors = sum(1 for f in findings if f["level"] == "error")
    warnings = len(findings) - errors
    lines = [f"#### {tool} — {errors} erreur(s), {warnings} warning(s)", ""]
    for finding in findings[:MAX_MD_ENTRIES]:
        icon = "❌" if finding["level"] == "error" else "⚠️"
        lines.append(
            f"- {icon} {code(finding['file'] + ':' + str(finding['line']))} — "
            f"{code(finding['rule'])} : {code(finding['message'])}"
        )
    hidden = len(findings) - MAX_MD_ENTRIES
    if hidden > 0:
        lines += ["", f"… et {hidden} autre(s) (voir les annotations et le log du job)."]
    os.makedirs(os.path.dirname(path) or ".", exist_ok=True)
    with open(path, "w", encoding="utf-8") as handle:
        handle.write("\n".join(lines) + "\n")


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("tool", choices=["eslint", "php"])
    parser.add_argument("input")
    parser.add_argument("--markdown")
    args = parser.parse_args()

    label, parse = ("ESLint", parse_eslint) if args.tool == "eslint" else ("PHP", parse_php)
    try:
        findings = parse(args.input)
    except (OSError, ValueError, KeyError) as error:
        print(f"::warning::Rapport {label} illisible : {escape_data(str(error))}")
        return 0

    findings.sort(key=sort_key)
    emit_annotations(label, findings)
    print_summary(label, findings)
    if args.markdown:
        write_markdown(label, findings, args.markdown)
    return 0


if __name__ == "__main__":
    sys.exit(main())
