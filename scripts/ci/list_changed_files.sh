#!/usr/bin/env bash
# Liste les fichiers modifiés (hors supprimés) correspondant à une regex.
#
# Usage : list_changed_files.sh <regex_ERE> <fichier_sortie>
# Env   : BASE_SHA — commit de base (PR : base, push : commit précédent).
#
# La sortie est séparée par des NUL (compatible `xargs -0`) : aucun nom de
# fichier n'est jamais interprété par le shell.
set -euo pipefail

regex="${1:?regex manquante}"
output="${2:?fichier de sortie manquant}"
base="${BASE_SHA:-}"

# Push initial / branche nouvelle : le « before » vaut 000…0 → on compare à HEAD~1.
if [ -z "$base" ] || [ "$base" = "0000000000000000000000000000000000000000" ]; then
	base="$(git rev-parse --verify -q HEAD~1 || git hash-object -t tree /dev/null)"
fi

git diff -z --diff-filter=d --name-only "$base" HEAD \
	| { grep -zE "$regex" || true; } > "$output"

count="$(tr -cd '\0' < "$output" | wc -c)"
echo "📄 ${count} fichier(s) concerné(s) :"
tr '\0' '\n' < "$output"
