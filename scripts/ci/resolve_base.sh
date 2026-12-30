#!/usr/bin/env bash
# Affiche le commit de base à comparer avec HEAD : la CI ne doit voir que le
# travail de la PR (ou du push), jamais celui des autres.
#
# Pourquoi pas BASE_SHA tel quel : sur une PR, github.event.pull_request.base.sha
# est figé dans l'événement. Après un « Re-run jobs », ou si la branche cible a
# avancé depuis, le checkout (merge de la PR dans la cible À JOUR) contient des
# commits que BASE_SHA ne connaît pas : un diff direct les attribuerait à la PR.
#
# Règles, dans l'ordre :
#   1. PR (checkout = commit de merge GitHub) : HEAD^1, pointe actuelle de la
#      branche cible. HEAD^1..HEAD = exactement les changements de la PR, dans
#      les numéros de ligne du checkout.
#   2. Sinon, BASE_SHA connu : merge-base(BASE_SHA, HEAD), comme l'onglet
#      « Files changed » (BASE_SHA seul si l'historique est incomplet).
#   3. Sinon (push initial, branche neuve, usage local) : HEAD~1, ou l'arbre vide.
#
# Usage : base="$(scripts/ci/resolve_base.sh)"
# Env   : BASE_SHA, GITHUB_EVENT_NAME (fournie par GitHub Actions).
set -euo pipefail

zeros="0000000000000000000000000000000000000000"
base="${BASE_SHA:-}"

if [ "${GITHUB_EVENT_NAME:-}" = "pull_request" ] && git rev-parse --verify -q 'HEAD^2' > /dev/null; then
	git rev-parse 'HEAD^1'
elif [ -n "$base" ] && [ "$base" != "$zeros" ]; then
	git merge-base "$base" HEAD 2> /dev/null || echo "$base"
else
	git rev-parse --verify -q 'HEAD~1' || git hash-object -t tree /dev/null
fi
