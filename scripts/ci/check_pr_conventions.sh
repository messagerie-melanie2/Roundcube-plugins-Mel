#!/usr/bin/env bash
# Vérifie les conventions de git-and-reviews.md sur une PR :
#   - titre  : « (recette - )?référence - gitmoji description » → erreur, où la référence
#              est un ticket Mantis (7 chiffres) OU un numéro d'issue GitHub (#123)
#   - commits: « type(scope): gitmoji description »                            → avertissement
#   - taille : diff > 400 lignes (hors lockfile/vendor/external/min.js)         → avertissement
#
# Env : PR_TITLE     titre de la PR
#       BASE_SHA     commit de base
#       SIZE_VALIDATED  « true » si la PR porte le label ci:taille-validee
#                    (l'avertissement de taille devient une simple notice)
#       COMMENT_FILE (optionnel) fichier où écrire le rapport Markdown destiné au
#                    commentaire de la PR ; il ne contient que le marqueur si tout
#                    est conforme. Il est posté par un job séparé (voir ci.yml).
# Les valeurs contrôlées par l'auteur de la PR (titre, sujets, auteurs) passent
# par `env:` et ne sont jamais interpolées dans le shell.
set -uo pipefail
export LC_ALL=C.UTF-8 # nécessaire à `grep -P` pour traiter les gitmojis en UTF-8

title="${PR_TITLE:-}"
base="$("$(dirname "${BASH_SOURCE[0]}")/resolve_base.sh")"
comment_file="${COMMENT_FILE:-}"
max_lines=400
size_label='ci:taille-validee' # label posé par un mainteneur : la taille est normale
max_commit_rows=20 # borne la taille du commentaire (limite de l'API : 65 536 caractères)
marker='<!-- bnum-pr-conventions -->'

# gitmoji : emoji Unicode ou code « :nom: », suivi d'une description.
# `[^ ]*` et non `\S*` : certains emojis (♻️ ✏️ ⚡️) portent un sélecteur de
# variation U+FE0F que `\S` ne reconnaît pas avec grep -P.
gitmoji='(:[a-z0-9_+-]+:|[^\x00-\x7F])[^ ]*\s+\S'
title_regex="^(recette - )?([0-9]{7}|#[0-9]+) - ${gitmoji}"
commit_regex="^(feat|fix|refactor|test|docs|chore|perf|style|build|ci|revert|wip)(\\([^)]+\\))?!?: ${gitmoji}"

title_error=""
commit_shas=()
commit_authors=()
commit_subjects=()
size_note=""

# Échappe une valeur d'annotation GitHub.
escape() {
	local value="$1"
	value="${value//'%'/'%25'}"
	value="${value//$'\r'/'%0D'}"
	value="${value//$'\n'/'%0A'}"
	printf '%s' "$value"
}

# Neutralise une valeur non fiable pour du Markdown : mise entre backticks
# (aucune @mention, lien ou HTML actif), sans backtick, retour ligne ni « | ».
md_code() {
	local value="$1" backtick='`'
	value="${value//"$backtick"/}"
	value="${value//|/¦}"
	value="${value//$'\r'/ }"
	value="${value//$'\n'/ }"
	printf '`%s`' "$value"
}

# --- Titre de la PR ----------------------------------------------------
if ! grep -qP "$title_regex" <<< "$title"; then
	title_error="yes"
	echo "::error title=Titre de PR::$(escape "Titre « ${title} » non conforme. Format attendu : « (recette - )?0009700 - 🐛 description » ou « (recette - )?#712 - 🐛 description » (ticket Mantis à 7 chiffres OU numéro d'issue #N, puis gitmoji).")"
fi

# --- Commits (hors merges) --------------------------------------------
while IFS=$'\t' read -r sha author subject; do
	[ -z "$sha" ] && continue
	grep -qP "$commit_regex" <<< "$subject" && continue
	commit_shas+=("${sha:0:8}")
	commit_authors+=("$author")
	commit_subjects+=("$subject")
	echo "::warning title=Message de commit::$(escape "Commit ${sha:0:8} de ${author} : « ${subject} » ne respecte pas « type(scope): gitmoji description ».")"
done < <(git log --no-merges --format='%H%x09%an%x09%s' "${base}..HEAD")

# --- Taille de la PR ---------------------------------------------------
changed_lines="$(git diff --numstat "$base" HEAD -- . \
	':(exclude)package-lock.json' ':(exclude,glob)**/*.min.js' \
	':(exclude,glob)**/vendor/**' ':(exclude,glob)**/external/**' \
	| awk '$1 ~ /^[0-9]+$/ { total += $1 + $2 } END { print total + 0 }')"
if [ "$changed_lines" -gt "$max_lines" ]; then
	if [ "${SIZE_VALIDATED:-false}" = "true" ]; then
		echo "::notice title=Taille de la PR::$(escape "${changed_lines} lignes modifiées : taille validée par le label ${size_label}.")"
	else
		size_note="${changed_lines} lignes modifiées (recommandé : moins de ${max_lines}). Envisager de découper la PR, ou, si c'est normal, faire poser le label \`${size_label}\` par un mainteneur."
		echo "::warning title=Taille de la PR::$(escape "$size_note")"
	fi
fi

# --- Rapport pour le commentaire de la PR ------------------------------
write_report() {
	[ -n "$comment_file" ] || return 0
	# PR conforme : le fichier ne contient que le marqueur (le job de commentaire
	# supprime alors le commentaire existant).
	echo "$marker" > "$comment_file"
	if [ -z "$title_error" ] && [ "${#commit_shas[@]}" -eq 0 ] && [ -z "$size_note" ]; then
		return 0
	fi

	{
		echo "$marker"
		echo "### Conventions de PR"
		echo

		if [ -n "$title_error" ]; then
			echo "❌ **Titre non conforme** (bloquant) : $(md_code "$title")"
			echo
			echo "Format attendu : \`(recette - )?0009700 - 🐛 description\` ou \`(recette - )?#712 - 🐛 description\` — ticket Mantis à 7 chiffres OU numéro d'issue \`#N\`, puis gitmoji."
			echo
		fi

		if [ "${#commit_shas[@]}" -gt 0 ]; then
			echo "⚠️ **${#commit_shas[@]} commit(s) non conforme(s)** — format attendu : \`type(scope): gitmoji description\`"
			echo
			echo "| Commit | Auteur | Message |"
			echo "|---|---|---|"
			local i
			for i in "${!commit_shas[@]}"; do
				if [ "$i" -ge "$max_commit_rows" ]; then
					echo
					echo "… et $((${#commit_shas[@]} - max_commit_rows)) autre(s) commit(s) (voir les annotations du job)."
					break
				fi
				echo "| \`${commit_shas[$i]}\` | $(md_code "${commit_authors[$i]}") | $(md_code "${commit_subjects[$i]}") |"
			done
			echo
		fi

		if [ -n "$size_note" ]; then
			echo "⚠️ **Taille** : ${size_note}"
			echo
		fi

		echo "_Commentaire mis à jour automatiquement par la CI ; il disparaît quand la PR est conforme._"
	} > "$comment_file"
}
write_report

if [ -n "$title_error" ]; then
	exit 1
fi
echo "✅ Conventions de PR respectées (${changed_lines} lignes modifiées, ${#commit_shas[@]} commit(s) à corriger)."
