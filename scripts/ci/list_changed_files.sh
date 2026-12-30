#!/usr/bin/env bash
# Liste les fichiers modifiés (hors supprimés) correspondant à une regex.
#
# Usage : list_changed_files.sh <regex_ERE> <fichier_sortie>
# Env   : BASE_SHA — voir resolve_base.sh (la base réellement utilisée est le merge-base).
#
# La sortie est séparée par des NUL (compatible `xargs -0`) : aucun nom de
# fichier n'est jamais interprété par le shell.
set -euo pipefail

regex="${1:?regex manquante}"
output="${2:?fichier de sortie manquant}"
base="$("$(dirname "${BASH_SOURCE[0]}")/resolve_base.sh")"

git diff -z --diff-filter=d --name-only "$base" HEAD \
	| { grep -zE "$regex" || true; } > "$output"

count="$(tr -cd '\0' < "$output" | wc -c)"
echo "📄 ${count} fichier(s) concerné(s) :"
tr '\0' '\n' < "$output"
