#!/usr/bin/env bash
# Vérifie les règles non négociables du projet (CLAUDE.md) sur les fichiers
# modifiés uniquement, pour ne pas bloquer sur la dette historique.
#
# Sortie : annotations GitHub (::error file=...). Code retour 1 si violation.
# Env    : BASE_SHA — commit de base (voir list_changed_files.sh).
set -uo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT

"$here/list_changed_files.sh" '.*' "$tmp" > /dev/null
errors=0

# Signale une violation. $1 = fichier, $2 = ligne, $3 = message.
report() {
	echo "::error file=$1,line=$2::$3"
	errors=$((errors + 1))
}

# Vrai si le fichier $1 appartient à un plugin listé dans le fichier
# d'exemptions $2 (un nom de plugin par ligne, « # » = commentaire).
is_exempt() {
	local plugin
	plugin="$(sed -n 's#^plugins/\([^/]*\)/.*#\1#p' <<< "$1")"
	[ -n "$plugin" ] && grep -qxF "$plugin" <(grep -v '^[[:space:]]*#' "$2")
}

# Applique une regex ERE à tous les fichiers modifiés dont le chemin
# correspond à $1 ; $2 = regex du contenu, $3 = message,
# $4 (optionnel) = fichier listant les plugins exemptés de la règle.
check_pattern() {
	local path_regex="$1" content_regex="$2" message="$3" exemptions="${4:-}" file line
	while IFS= read -r -d '' file; do
		[[ "$file" =~ $path_regex ]] || continue
		[ -n "$exemptions" ] && is_exempt "$file" "$exemptions" && continue
		[[ "$file" == */vendor/* || "$file" == */external/* || "$file" == *.min.js ]] && continue
		while IFS=: read -r line _; do
			[ -n "$line" ] && report "$file" "$line" "$message"
		done < <(grep -nE "$content_regex" "$file" 2>/dev/null || true)
	done < "$tmp"
}

# --- PHP ---------------------------------------------------------------
check_pattern '\.php$' 'extends[[:space:]]+rcube_plugin\b' \
	"Hériter de bnum_plugin (ou exempter le plugin dans scripts/ci/bnum_plugin_exemptions.txt)." \
	"$here/bnum_plugin_exemptions.txt"
check_pattern '\.php$' '(^|[^_[:alnum:]>:$])(die|exit)[[:space:]]*(\(|;)' \
	"die()/exit() interdits : utiliser send_and_exit() / sendExit() / sendEncodedExit()."
check_pattern '\.php$' 'rcube::(console|raise_error)[[:space:]]*\(' \
	"Logger via mel_logs::gi(), pas rcube::console()/raise_error()."
check_pattern '\.php$' 'set_env[[:space:]]*\([[:space:]]*['"'"'"][^'"'"'"]*-[^'"'"'"]*['"'"'"]' \
	"Tiret interdit dans un nom de variable rcmail.env : utiliser des underscores."

# --- JS ----------------------------------------------------------------
check_pattern '\.js$' 'this\.constructor\.name' \
	"Utiliser new.target === NomDeClasse (this.constructor.name est cassé par la minification)."
check_pattern '\.js$' '(let|const|var)[[:space:]]+location\b' \
	"Ne jamais nommer une variable 'location' (résolution vers window.location)."

# --- Dépôt -------------------------------------------------------------
while IFS= read -r -d '' file; do
	[[ "$file" =~ (^|/)config\.inc\.php$ ]] \
		&& report "$file" 1 "Ne jamais versionner la config réelle : seulement le fichier .dist."
done < "$tmp"

# Chaque plugin touché doit fournir la langue de référence fr_FR.
while IFS= read -r plugin; do
	[ -d "plugins/$plugin" ] || continue
	[ -f "plugins/$plugin/localization/fr_FR.inc" ] \
		|| echo "::warning file=plugins/$plugin::Plugin sans localization/fr_FR.inc (langue de référence)."
done < <(tr '\0' '\n' < "$tmp" | sed -n 's#^plugins/\([^/]*\)/.*#\1#p' | sort -u)

if [ "$errors" -gt 0 ]; then
	echo "❌ ${errors} violation(s) des règles du projet."
	exit 1
fi
echo "✅ Règles du projet respectées sur les fichiers modifiés."
