/**
 * Pièces jointes du brouillon affichées dans le corps HTML (images collées dans l'éditeur).
 *
 * Roundcube les stocke comme des pièces jointes, mais le corps les référence par
 * `_file=rcmfile<id>`. Les envoyer dans le stockage puis les retirer du brouillon
 * laisserait des images cassées dans le message envoyé : elles doivent rester dans le brouillon.
 */

/** Référence à une pièce jointe du brouillon dans une URL d'image (« &amp; » ou « & » avant, un autre séparateur après). */
const ATTACHMENT_REFERENCE = /_file=rcmfile([A-Za-z0-9_-]+)/g;

/**
 * Identifiants des pièces jointes du brouillon référencées par le corps HTML.
 *
 * @param {string} html - Contenu HTML de l'éditeur
 * @returns {Array<string>} Identifiants (sans le préfixe `rcmfile`), sans doublon
 *
 * @example
 * collect_inline_attachment_ids('<img src="?_action=display-attachment&_file=rcmfile123">'); // ['123']
 */
export function collect_inline_attachment_ids(html) {
  if (typeof html !== 'string' || html === '') return [];

  return [
    ...new Set(
      Array.from(html.matchAll(ATTACHMENT_REFERENCE), (match) => match[1]),
    ),
  ];
}
