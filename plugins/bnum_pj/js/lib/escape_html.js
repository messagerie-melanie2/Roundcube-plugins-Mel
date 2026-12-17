/**
 * Échappe une chaîne pour l'insérer dans du HTML (contenu ou valeur d'attribut entre guillemets).
 *
 * `rcmail.display_message()` et l'éditeur de message interprètent du HTML : toute donnée
 * qui ne vient pas d'un libellé (nom de fichier, de dossier, URL) doit passer par cette fonction.
 *
 * @param {string} text - Texte brut
 * @returns {string} Texte échappé
 *
 * @example
 * element.innerHTML = `<b>${escape_html(file_name)}</b>`;
 *
 * @todo A passer en global si le besoin ce manifeste
 */
export function escape_html(text) {
  const element = document.createElement('div');
  element.textContent = text;
  return element.innerHTML.replaceAll('"', '&quot;').replaceAll("'", '&#39;');
}
