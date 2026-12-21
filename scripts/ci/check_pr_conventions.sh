#!/usr/bin/env bash
# Vérifie les conventions de git-and-reviews.md sur une PR :
#   - titre  : « (recette - )?ticket - gitmoji description »  → erreur
#   - commits: « type(scope): gitmoji description »            → avertissement
#   - taille : diff > 400 lignes (hors lockfile/vendor/external/min.js) → avertissement
#
# Env : PR_TITLE (titre de la PR), BASE_SHA (commit de base). Passés par `env:`
#       et jamais interpolés dans le shell (le titre est contrôlé par l'auteur).
set -uo pipefail
export LC_ALL=C.UTF-8 # nécessaire à `grep -P` pour traiter les gitmojis en UTF-8

title="${PR_TITLE:-}"
base="${BASE_SHA:?BASE_SHA manquant}"
max_lines=400
errors=0

# gitmoji : emoji Unicode ou code « :nom: », suivi d'une description.
gitmoji='(:[a-z0-9_+-]+:|[^\x00-\x7F])\S*\s+\S'
title_regex="^(recette - )?\\S+ - ${gitmoji}"
commit_regex="^(feat|fix|refactor|test|docs|chore|perf|style|build|ci|revert|wip)(\\([^)]+\\))?!?: ${gitmoji}"

# Échappe une valeur d'annotation GitHub.
escape() {
	local value="$1"
	value="${value//'%'/'%25'}"
	value="${value//$'\r'/'%0D'}"
	value="${value//$'\n'/'%0A'}"
	printf '%s' "$value"
}

# --- Titre de la PR ----------------------------------------------------
if ! grep -qP "$title_regex" <<< "$title"; then
	echo "::error title=Titre de PR::$(escape "Titre « ${title} » non conforme. Format attendu : « (recette - )?ticket - 👷 description » (ex. « PROJ-123 - ✨ ajoute l'authentification OAuth2 »).")"
	errors=$((errors + 1))
fi

# --- Commits (hors merges) --------------------------------------------
while IFS=$'\t' read -r sha author subject; do
	[ -z "$sha" ] && continue
	grep -qP "$commit_regex" <<< "$subject" && continue
	echo "::warning title=Message de commit::$(escape "Commit ${sha:0:8} de ${author} : « ${subject} » ne respecte pas « type(scope): gitmoji description ».")"
done < <(git log --no-merges --format='%H%x09%an%x09%s' "${base}..HEAD")

# --- Taille de la PR ---------------------------------------------------
changed_lines="$(git diff --numstat "$base" HEAD -- . \
	':(exclude)package-lock.json' ':(exclude,glob)**/*.min.js' \
	':(exclude,glob)**/vendor/**' ':(exclude,glob)**/external/**' \
	| awk '$1 ~ /^[0-9]+$/ { total += $1 + $2 } END { print total + 0 }')"
if [ "$changed_lines" -gt "$max_lines" ]; then
	echo "::warning title=Taille de la PR::$(escape "${changed_lines} lignes modifiées (recommandé : < ${max_lines}). Envisager de découper la PR.")"
fi

if [ "$errors" -gt 0 ]; then
	exit 1
fi
echo "✅ Conventions de PR respectées (${changed_lines} lignes modifiées)."
