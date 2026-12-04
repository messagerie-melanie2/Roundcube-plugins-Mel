import { BnumHtmlIcon } from '../../../../mel_metapage/js/lib/html/JsHtml/CustomAttributes/js_html_base_web_elements.js';
import AHTMLCustomInternalElement from '../../../../mel_metapage/js/lib/html/JsHtml/CustomAttributes/lib/AHTMLCustomInternalElement.js';

/** Icône material symbol par extension ; `description` par défaut. */
const ICONS = Object.freeze({
  image: ['png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'bmp', 'image'],
  folder_zip: ['zip', 'rar', '7z', 'gz', 'tar', 'archive'],
  audio_file: ['mp3', 'wav', 'ogg', 'audio'],
  video_file: ['mp4', 'avi', 'mov', 'mkv', 'video'],
  table_chart: ['xls', 'xlsx', 'ods', 'csv', 'spreadsheet'],
  mail: ['eml', 'msg'],
});
const DEFAULT_ICON = 'description';

/**
 * TODO(design-system) : composant à intégrer dans design-system-bnum (voir RULES.md).
 * Retirer ce fichier de mel_elastic une fois intégré.
 *
 * Icône décorative représentant le type d'un fichier. Volontairement sans contenu :
 * le nom et les actions restent des éléments frères (ex. `a.filename` du core), afin que
 * les scripts qui remontent au parent direct (`li#attachN`) continuent de fonctionner.
 *
 * @structure
 * <bnum-file-icon data-type="pdf"></bnum-file-icon>
 *
 * @attr {string} (optional) data-type - Extension ou type du fichier (ex. `pdf`), sert à choisir l'icône.
 * @attr {string} (optional) data-icon - Force l'icône material symbol.
 *
 * Accessibilité (RGAA) : l'icône est décorative (`aria-hidden`).
 *
 * @extends AHTMLCustomInternalElement
 */
export default class HTMLBnumFileIcon extends AHTMLCustomInternalElement {
  constructor() {
    super();
  }

  /**
   * Construit l'icône.
   *
   * @protected
   */
  _p_main() {
    super._p_main();

    const icon = BnumHtmlIcon.Create({
      icon:
        this.getAttribute('data-icon') ??
        HTMLBnumFileIcon.#_iconFor(this.getAttribute('data-type') ?? ''),
    });

    this.setAttribute('aria-hidden', 'true');
    this.replaceChildren(icon);
  }

  /**
   * @param {string} type - Extension / type
   * @returns {string} Nom de l'icône
   */
  static #_iconFor(type) {
    const key = type.toLowerCase();

    return (
      Object.entries(ICONS).find(([, types]) => types.includes(key))?.[0] ??
      DEFAULT_ICON
    );
  }

  /**
   * Nom de la balise.
   *
   * @type {string}
   * @readonly
   * @static
   */
  static get TAG() {
    return 'bnum-file-icon';
  }
}

HTMLBnumFileIcon.TryDefine(HTMLBnumFileIcon.TAG, HTMLBnumFileIcon);
