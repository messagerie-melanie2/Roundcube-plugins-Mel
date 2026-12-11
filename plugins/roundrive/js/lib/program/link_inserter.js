/**
 * Insertion de liens vers des fichiers du stockage dans le corps du message en rédaction.
 *
 * Les liens sont regroupés dans un bloc « -- Documents partagés : … » créé au besoin,
 * puis complété lors des insertions suivantes.
 */

/** Marqueur de fin du bloc de documents partagés. */
const BLOCK_END_SUFFIX = '//---------------------//';

/** Avertissement sur les droits d'accès du destinataire. */
const RIGHTS_WARNING =
  "/!\\Pour que le destinataire accède au fichier partagé par lien, assurez-vous qu'il dispose des droits nécessaires.";

/**
 * Échappe les caractères spéciaux HTML d'un texte.
 *
 * @param {string} text - Texte brut
 * @returns {string} Texte sûr à insérer dans du HTML
 */
function escape_html(text) {
  const holder = document.createElement('div');
  holder.textContent = text;

  return holder.innerHTML.replaceAll('"', '&quot;');
}

/**
 * Le contenu de l'éditeur contient des entités accentuées que l'on remet en caractères.
 *
 * @param {string} text - Contenu de l'éditeur
 * @returns {string} Contenu décodé
 */
function decode_text(text) {
  const entities = [
    ['&egrave;', 'è'],
    ['&eacute;', 'é'],
    ['&agrave;', 'à'],
  ];

  return entities.reduce((decoded, [entity, char]) => decoded.replaceAll(entity, char), text);
}

/**
 * Insère des liens vers des fichiers du stockage dans l'éditeur de message.
 *
 * @param {Array<{name: string, id: string}>} files - Fichiers à lier
 * @returns {void}
 */
export function insert_links(files) {
  const is_html = !!rcmail.editor.editor;
  const line_break = is_html ? '<br />' : '\n';
  const indicator = `-- ${rcmail.gettext('roundrive.shareddocuments')} :`;
  const block_end = `${line_break}${BLOCK_END_SUFFIX}`;

  let content = decode_text(rcmail.editor.get_content());

  if (!content.includes(indicator)) {
    content = `${indicator}${line_break}${RIGHTS_WARNING}${block_end}${content}`;
  }

  const [before, shared_block] = content.split(indicator);
  const [links_part, after = ''] = shared_block.includes(block_end)
    ? shared_block.split(block_end)
    : [shared_block, ''];

  const links = files
    .map((file) => {
      const url = rcmail.get_task_url(
        `stockage&_params=${encodeURIComponent('/f/' + file.id)}`,
        window.location.origin + window.location.pathname,
      );

      return is_html
        ? `${line_break}<a href="${escape_html(url)}">${escape_html(file.name)}</a>`
        : `${line_break}${url}`;
    })
    .join('');

  rcmail.editor.set_content(
    [before, `${links_part}${links}${block_end}${line_break}${after}`].join(indicator),
  );
}
