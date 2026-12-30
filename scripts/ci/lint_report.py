#!/usr/bin/env python3
"""Convertit la sortie d'un linter en annotations GitHub et en fragment Markdown.

Usage :
    lint_report.py eslint <sortie.json> [options]
    lint_report.py php    <sortie.txt>  [options]
    lint_report.py phpstan <sortie.json> [options]

Options :
    --markdown FICHIER   écrit le fragment Markdown (commentaire de PR)
    --base SHA           ne rend BLOQUANTES que les erreurs situées sur des lignes
                         modifiées depuis SHA ; les autres (ancien code) deviennent
                         des warnings visibles mais non bloquants
    --ignore-all         plus rien de bloquant (label d'échappement de la PR)
    --fail-on-blocking   code retour 1 s'il reste au moins une erreur bloquante

- eslint : sortie de `eslint -f json`.
- php    : sortie concaténée de `php -d display_errors=1 -l <fichier>`.
- phpstan : sortie de `phpstan analyse --error-format=json` (toute entrée est une erreur).

Effets :
- annotations `::error` (bloquant) / `::warning` sur stdout : GitHub les affiche
  à la ligne concernée dans « Files changed » (10 de chaque par étape au plus) ;
- un résumé lisible dans le log ;
- avec --markdown : un fragment listant les entrées (tronqué à MAX_MD_ENTRIES),
  destiné au commentaire de PR ; le fichier n'est pas créé s'il n'y a rien à signaler.

Sans --fail-on-blocking le code retour est 0 : l'étape appelante garde alors le
verdict du linter. Le fragment est publié par un job sans droit sur le code ; il
est construit pour ne contenir aucun Markdown actif (valeurs entre backticks).
"""
import argparse
import json
import os
import re
import subprocess
import sys

MAX_ANNOTATIONS = 200
MAX_MD_ENTRIES = 50
MAX_MESSAGE_LENGTH = 200

PHP_LINE = re.compile(
    r"^(?:PHP )?(Parse error|Fatal error|Warning|Deprecated|Notice):\s+(.*) in (.+) on line (\d+)\s*$"
)
HUNK = re.compile(r"^@@ -\d+(?:,\d+)? \+(\d+)(?:,(\d+))? @@")

REASON_LEGACY = "hors lignes modifiées"
REASON_IGNORED = "ignoré par le label de la PR"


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


def parse_phpstan(path):
    if not os.path.isfile(path) or os.path.getsize(path) == 0:
        print("PHPStan n'a produit aucun rapport JSON (erreur de configuration ?).")
        return []
    with open(path, encoding="utf-8") as handle:
        report = json.load(handle)

    findings = []
    for file, details in report.get("files", {}).items():
        for message in details.get("messages", []):
            findings.append({
                "level": "error",
                "file": relative_path(file),
                "line": message.get("line") or 1,
                "col": 1,
                "rule": message.get("identifier") or "phpstan",
                "message": message.get("message", ""),
            })
    # Erreurs globales (configuration, fichier introuvable…) : non rattachées à une ligne.
    for text in report.get("errors", []):
        findings.append({
            "level": "error",
            "file": "phpstan.neon.dist",
            "line": 1,
            "col": 1,
            "rule": "configuration",
            "message": str(text),
        })
    return findings


def changed_lines(base, file):
    """Ensemble des numéros de lignes ajoutées/modifiées dans `file` depuis `base`.

    Retourne None si la comparaison est impossible (base inconnue…) : l'appelant
    considère alors que tout est modifié, ce qui reste le comportement le plus strict.
    """
    try:
        result = subprocess.run(
            ["git", "diff", "-U0", "--no-color", "--no-ext-diff", base, "HEAD", "--", file],
            capture_output=True, text=True, check=True,
        )
    except (OSError, subprocess.CalledProcessError):
        return None

    lines = set()
    for raw_line in result.stdout.splitlines():
        match = HUNK.match(raw_line)
        if not match:
            continue
        start = int(match.group(1))
        count = 1 if match.group(2) is None else int(match.group(2))
        lines.update(range(start, start + count))
    return lines


def classify(findings, base, ignore_all):
    """Ajoute `blocking` (bool) et `reason` (str ou None) à chaque entrée."""
    cache = {}
    for finding in findings:
        finding["reason"] = None
        if finding["level"] != "error":
            finding["blocking"] = False
            continue
        if ignore_all:
            finding["blocking"], finding["reason"] = False, REASON_IGNORED
            continue
        finding["blocking"] = True
        if base:
            file = finding["file"]
            if file not in cache:
                cache[file] = changed_lines(base, file)
            touched = cache[file]
            if touched is not None and finding["line"] not in touched:
                finding["blocking"], finding["reason"] = False, REASON_LEGACY


def sort_key(finding):
    return (not finding["blocking"], finding["level"] != "error", finding["file"], finding["line"])


def emit_annotations(tool, findings):
    for finding in findings[:MAX_ANNOTATIONS]:
        level = "error" if finding["blocking"] else "warning"
        title = f"{tool} {finding['rule']}"
        if finding["reason"]:
            title += f" ({finding['reason']})"
        print(
            f"::{level} file={escape_property(finding['file'])},"
            f"line={finding['line']},col={finding['col']},"
            f"title={escape_property(title)}::{escape_data(finding['message'])}"
        )


def counts(findings):
    blocking = sum(1 for f in findings if f["blocking"])
    return blocking, len(findings) - blocking


def print_summary(tool, findings):
    blocking, other = counts(findings)
    print(f"{tool} : {blocking} bloquant(s), {other} non bloquant(s)")
    for finding in findings:
        tag = "BLOQUANT" if finding["blocking"] else (finding["reason"] or finding["level"])
        print(
            f"  {finding['file']}:{finding['line']}:{finding['col']}  "
            f"[{tag}] {finding['rule']}  {finding['message']}"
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
    blocking, other = counts(findings)
    lines = [f"#### {tool} — {blocking} bloquant(s), {other} non bloquant(s)", ""]
    for finding in findings[:MAX_MD_ENTRIES]:
        icon = "❌" if finding["blocking"] else "⚠️"
        suffix = f" _({finding['reason']})_" if finding["reason"] else ""
        lines.append(
            f"- {icon} {code(finding['file'] + ':' + str(finding['line']))} — "
            f"{code(finding['rule'])} : {code(finding['message'])}{suffix}"
        )
    hidden = len(findings) - MAX_MD_ENTRIES
    if hidden > 0:
        lines += ["", f"… et {hidden} autre(s) (voir les annotations et le log du job)."]
    os.makedirs(os.path.dirname(path) or ".", exist_ok=True)
    with open(path, "w", encoding="utf-8") as handle:
        handle.write("\n".join(lines) + "\n")


TOOLS = {
    "eslint": ("ESLint", parse_eslint),
    "php": ("PHP", parse_php),
    "phpstan": ("PHPStan", parse_phpstan),
}


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("tool", choices=["eslint", "php", "phpstan"])
    parser.add_argument("input")
    parser.add_argument("--markdown")
    parser.add_argument("--base", default="")
    parser.add_argument("--ignore-all", action="store_true")
    parser.add_argument("--fail-on-blocking", action="store_true")
    args = parser.parse_args()

    label, parse = TOOLS[args.tool]
    try:
        findings = parse(args.input)
    except (OSError, ValueError, KeyError) as error:
        print(f"::warning::Rapport {label} illisible : {escape_data(str(error))}")
        return 0

    classify(findings, args.base, args.ignore_all)
    findings.sort(key=sort_key)
    emit_annotations(label, findings)
    print_summary(label, findings)
    if args.markdown:
        write_markdown(label, findings, args.markdown)

    if args.fail_on_blocking and any(f["blocking"] for f in findings):
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
