#!/usr/bin/env bash
# Vérifie les règles non négociables du projet (CLAUDE.md) sur les LIGNES
# modifiées uniquement, pour ne pas bloquer sur la dette historique : toucher
# une ligne d'un gros fichier ne fait pas remonter les violations anciennes.
#
# Chaque violation indique : la règle, le fichier:ligne, l'auteur de la ligne
# (git blame), le message et le code fautif. Elle est émise en annotation
# GitHub, puis récapitulée dans un tableau (log + résumé du job).
#
# Code retour : 1 s'il y a au moins une erreur (les avertissements ne bloquent pas).
# Env         : BASE_SHA — voir resolve_base.sh.
set -uo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT

"$here/list_changed_files.sh" '.*' "$tmp" > /dev/null
errors=0
warnings=0
legacy=0 # violations anciennes (lignes non modifiées), ignorées

# Commit de base : voir resolve_base.sh.
base="$("$here/resolve_base.sh")"
recap=() # lignes « niveau|règle|fichier:ligne|auteur|message »

# Échappe une valeur d'annotation GitHub (%, retours à la ligne).
escape() {
	local value="$1"
	value="${value//'%'/'%25'}"
	value="${value//$'\r'/'%0D'}"
	value="${value//$'\n'/'%0A'}"
	printf '%s' "$value"
}

# Auteur de la ligne $2 du fichier $1 ; vide si inconnu.
author_of() {
	git blame --porcelain -L "$2,$2" -- "$1" 2> /dev/null | sed -n 's/^author //p' | head -n 1
}

# Émet une violation.
# $1 = error|warning, $2 = identifiant de règle, $3 = fichier, $4 = ligne, $5 = message.
emit() {
	local level="$1" rule="$2" file="$3" line="$4" message="$5" author source detail
	author="$(author_of "$file" "$line")"
	author="${author:-inconnu}"
	source="$(sed -n "${line}p" "$file" 2> /dev/null | sed 's/^[[:space:]]*//' | cut -c1-120)"

	detail="[${rule}] ${file}:${line} (auteur : ${author}) — ${message}"
	[ -n "$source" ] && detail+=" | code : ${source}"

	echo "::${level} file=${file},line=${line},title=${rule}::$(escape "$detail")"
	recap+=("${level}|${rule}|${file}:${line}|${author}|${message}")
	if [ "$level" = "error" ]; then errors=$((errors + 1)); else warnings=$((warnings + 1)); fi
}

# Vrai si le fichier $1 appartient à un plugin listé dans le fichier
# d'exemptions $2 (un nom de plugin par ligne, « # » = commentaire).
is_exempt() {
	local plugin
	plugin="$(sed -n 's#^plugins/\([^/]*\)/.*#\1#p' <<< "$1")"
	[ -n "$plugin" ] && grep -qxF "$plugin" <(grep -v '^[[:space:]]*#' "$2")
}

# Vrai si le chemin $1 fait partie des fichiers modifiés.
is_changed() {
	tr '\0' '\n' < "$tmp" | grep -qxF "$1"
}

# Numéros des lignes ajoutées/modifiées de $1 depuis le commit de base, un par ligne.
# Un fichier neuf donne toutes ses lignes (hunk « +1,N »).
touched_lines() {
	local start count
	git diff -U0 --no-color --no-ext-diff "$base" HEAD -- "$1" 2> /dev/null \
		| sed -n -E 's/^@@ -[0-9]+(,[0-9]+)? \+([0-9]+)(,([0-9]+))? @@.*/\2 \4/p' \
		| while read -r start count; do
			count="${count:-1}"
			[ "$count" -eq 0 ] || seq "$start" $((start + count - 1))
		done
}

# Applique une regex ERE au contenu des fichiers modifiés, en ne retenant que
# les lignes modifiées par la PR.
# $1 = règle, $2 = regex du chemin, $3 = regex du contenu, $4 = message,
# $5 (optionnel) = fichier listant les plugins exemptés de la règle.
check_pattern() {
	local rule="$1" path_regex="$2" content_regex="$3" message="$4" exemptions="${5:-}" file line
	while IFS= read -r -d '' file; do
		[[ "$file" =~ $path_regex ]] || continue
		[ -n "$exemptions" ] && is_exempt "$file" "$exemptions" && continue
		[[ "$file" == */vendor/* || "$file" == */external/* || "$file" == *.min.js ]] && continue
		local -A touched=()
		while IFS= read -r line; do touched["$line"]=1; done < <(touched_lines "$file")
		while IFS=: read -r line _; do
			[ -n "$line" ] || continue
			if [ -n "${touched[$line]:-}" ]; then
				emit error "$rule" "$file" "$line" "$message"
			else
				legacy=$((legacy + 1))
			fi
		done < <(grep -nE "$content_regex" "$file" 2> /dev/null || true)
	done < "$tmp"
}

# --- PHP ---------------------------------------------------------------
check_pattern 'heritage-bnum_plugin' '\.php$' 'extends[[:space:]]+rcube_plugin\b' \
	"Hériter de bnum_plugin, ou exempter le plugin dans scripts/ci/bnum_plugin_exemptions.txt." \
	"$here/bnum_plugin_exemptions.txt"
check_pattern 'die-exit' '\.php$' '(^|[^_[:alnum:]>:$])(die|exit)[[:space:]]*(\(|;)' \
	"die()/exit() interdits : utiliser send_and_exit() / sendExit() / sendEncodedExit()."
check_pattern 'logs-mel_logs' '\.php$' 'rcube::(console|raise_error)[[:space:]]*\(' \
	"Logger via mel_logs::gi(), pas rcube::console()/raise_error()."
check_pattern 'env-tiret' '\.php$' 'set_env[[:space:]]*\([[:space:]]*['"'"'"][^'"'"'"]*-[^'"'"'"]*['"'"'"]' \
	"Tiret interdit dans un nom de variable rcmail.env : utiliser des underscores."

# Les règles JS (new.target, variable « location », champs privés #_) sont
# appliquées par ESLint (no-restricted-syntax dans .eslintrc.json).

# --- Garde-fous du dépôt -----------------------------------------------
env_regex='(^|/)\.env($|\.)'
max_size=$((5 * 1024 * 1024))
while IFS= read -r -d '' file; do
	[[ "$file" =~ (^|/)config\.inc\.php$ ]] \
		&& emit error "config-versionnee" "$file" 1 "Ne jamais versionner la config réelle : seulement le fichier .dist."
	[[ "$file" =~ (^|/)node_modules/ ]] \
		&& emit error "node_modules" "$file" 1 "node_modules ne doit jamais être versionné (dépendances bundlées au build)."
	[[ "$file" =~ $env_regex ]] \
		&& emit error "fichier-secret" "$file" 1 "Fichier d'environnement : ne jamais le versionner (risque de secrets)."
	size="$(stat -c %s "$file" 2> /dev/null || echo 0)"
	[ "$size" -gt "$max_size" ] \
		&& emit error "fichier-volumineux" "$file" 1 "Fichier de $((size / 1024 / 1024)) Mo (limite : 5 Mo)."
done < "$tmp"

# Un vendor/ modifié doit l'être avec son composer.json ou composer.lock.
declare -A vendor_files=()
while IFS= read -r -d '' file; do
	if [[ "$file" =~ ^plugins/([^/]+)/vendor/ ]]; then
		vendor_files["${BASH_REMATCH[1]}"]="${vendor_files[${BASH_REMATCH[1]}]:-$file}"
	fi
done < "$tmp"
for plugin in "${!vendor_files[@]}"; do
	is_changed "plugins/$plugin/composer.json" || is_changed "plugins/$plugin/composer.lock" \
		|| emit error "vendor-sans-composer" "${vendor_files[$plugin]}" 1 \
			"vendor/ de « $plugin » modifié sans composer.json/composer.lock : modification manuelle de dépendance ?"
done

# Chaque plugin touché doit fournir la langue de référence fr_FR.
while IFS= read -r plugin; do
	[ -d "plugins/$plugin" ] || continue
	[ -f "plugins/$plugin/localization/fr_FR.inc" ] && continue
	first_file="$(tr '\0' '\n' < "$tmp" | grep -m1 "^plugins/$plugin/")"
	emit warning "fr_FR-manquant" "$first_file" 1 \
		"Le plugin « $plugin » n'a pas de localization/fr_FR.inc (langue de référence)."
done < <(tr '\0' '\n' < "$tmp" | sed -n 's#^plugins/\([^/]*\)/.*#\1#p' | sort -u)

# --- Récapitulatif -----------------------------------------------------
if [ "${#recap[@]}" -gt 0 ]; then
	echo
	echo "Récapitulatif (niveau | règle | où | qui | quoi) :"
	printf '  %s\n' "${recap[@]}"

	if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
		{
			echo "### Règles du projet Bnum"
			echo
			echo "| Niveau | Règle | Où | Qui | Quoi |"
			echo "|---|---|---|---|---|"
			for entry in "${recap[@]}"; do
				IFS='|' read -r level rule where who what <<< "$entry"
				echo "| ${level} | \`${rule}\` | \`${where}\` | ${who} | ${what} |"
			done
		} >> "$GITHUB_STEP_SUMMARY"
	fi
fi

if [ "$errors" -gt 0 ]; then
	echo "❌ ${errors} erreur(s) et ${warnings} avertissement(s) sur les règles du projet (${legacy} violation(s) ancienne(s) ignorée(s))."
	exit 1
fi
echo "✅ Règles du projet respectées sur les lignes modifiées (${warnings} avertissement(s), ${legacy} violation(s) ancienne(s) ignorée(s))."
