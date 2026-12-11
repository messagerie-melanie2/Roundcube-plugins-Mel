/**
 * Correspondance extension de fichier → icône Material Symbols.
 */

/** Icône des extensions inconnues. */
const DEFAULT_ICON = 'draft';

/** Icônes par groupe d'extensions. */
const ICONS_BY_EXTENSIONS = Object.freeze({
  picture_as_pdf: ['pdf'],
  image: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'],
  folder_zip: ['zip', '7z', 'tar', 'gz'],
  article: ['txt', 'md'],
  description: ['doc', 'docx', 'odt', 'rtf'],
  table_chart: ['xls', 'xlsx', 'ods', 'csv'],
  slideshow: ['ppt', 'pptx', 'odp'],
  audio_file: ['mp3', 'wav', 'ogg'],
  video_file: ['mp4', 'mkv', 'avi', 'webm'],
  code: ['html', 'css', 'js', 'json', 'xml'],
  draw: ['drawio'],
  key: ['cer', 'certsigningrequest', 'pem'],
});

/**
 * Extrait l'extension d'un nom de fichier, en minuscules.
 *
 * @param {string} filename - Nom du fichier
 * @returns {string} Extension sans point, chaîne vide s'il n'y en a pas
 *
 * @example
 * get_extension('Rapport.PDF'); // 'pdf'
 */
export function get_extension(filename) {
  const index = filename.lastIndexOf('.');

  return index > 0 ? filename.slice(index + 1).toLowerCase() : '';
}

/**
 * Retourne l'icône Material Symbols correspondant à un fichier.
 *
 * @param {string} filename - Nom du fichier
 * @returns {string} Nom de l'icône
 *
 * @example
 * get_file_icon('photo.png'); // 'image'
 */
export function get_file_icon(filename) {
  const extension = get_extension(filename);

  for (const [icon, extensions] of Object.entries(ICONS_BY_EXTENSIONS)) {
    if (extensions.includes(extension)) return icon;
  }

  return DEFAULT_ICON;
}
