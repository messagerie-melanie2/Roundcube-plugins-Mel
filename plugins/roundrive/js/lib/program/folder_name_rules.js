/**
 * Règles de nommage des dossiers, partagées par les modales de stockage.
 *
 * La validation définitive (droits, collision concurrente) reste côté serveur.
 */

/** Caractères interdits dans un nom de dossier : / \ : * ? " < > | */
const FORBIDDEN_CHARS = /[\\/:*?"<>|]/;

/** Séparateur de chemin de l'API de fichiers. */
export const PATH_SEPARATOR = '/';

/** Codes de validation d'un nom de dossier. */
export const NameError = Object.freeze({
  EMPTY: 'empty',
  INVALID_CHAR: 'invalid_char',
  DUPLICATE: 'duplicate',
});

/**
 * Valide un nom de dossier à créer.
 *
 * @param {string} name - Nom saisi
 * @param {Array<string>} sibling_names - Noms des dossiers déjà présents dans le parent
 * @returns {?string} Code {@link NameError}, `null` si le nom est valide
 *
 * @example
 * validate_folder_name('Factures', ['factures']); // 'duplicate'
 */
export function validate_folder_name(name, sibling_names) {
  const trimmed = name.trim();

  if (trimmed === '') return NameError.EMPTY;
  if (FORBIDDEN_CHARS.test(trimmed)) return NameError.INVALID_CHAR;

  const lowered = trimmed.toLowerCase();
  if (sibling_names.some((sibling) => sibling.toLowerCase() === lowered)) {
    return NameError.DUPLICATE;
  }

  return null;
}

/**
 * Assemble un dossier parent et un nom en chemin.
 *
 * @param {string} parent_path - Chemin du parent
 * @param {string} name - Nom du dossier
 * @returns {string} Chemin complet
 */
export function join_path(parent_path, name) {
  return parent_path + PATH_SEPARATOR + name;
}

/** Séparateur d'affichage des chemins (« Mes fichiers › Documents »). */
const DISPLAY_SEPARATOR = ' › ';

/**
 * Met un chemin en forme pour l'affichage.
 *
 * @param {string} path - Chemin complet (segments séparés par « / »)
 * @returns {string} Chemin lisible
 *
 * @example
 * format_path('Mes fichiers/Documents'); // 'Mes fichiers › Documents'
 */
export function format_path(path) {
  return path.split(PATH_SEPARATOR).join(DISPLAY_SEPARATOR);
}

/**
 * Nom d'un dossier à partir de son chemin.
 *
 * @param {string} path - Chemin complet
 * @returns {string} Dernier segment du chemin
 */
export function get_folder_name(path) {
  return path.slice(path.lastIndexOf(PATH_SEPARATOR) + 1);
}
