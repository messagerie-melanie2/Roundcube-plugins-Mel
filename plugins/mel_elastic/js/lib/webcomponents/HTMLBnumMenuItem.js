import { BnumHtmlIcon } from '../../../../mel_metapage/js/lib/html/JsHtml/CustomAttributes/js_html_base_web_elements.js';
import AHTMLCustomInternalElement from '../../../../mel_metapage/js/lib/html/JsHtml/CustomAttributes/lib/AHTMLCustomInternalElement.js';

/**
 * TODO(design-system) : composant à intégrer dans design-system-bnum (voir RULES.md),
 * avec `bnum-menu-button`. Retirer ce fichier de mel_elastic une fois intégré.
 *
 * Élément de menu, à placer dans un `bnum-menu-button`.
 *
 * @structure
 * <bnum-menu-item data-icon="delete" data-variation="danger" data-command="ma.commande">Texte</bnum-menu-item>
 *
 * @attr {string} (optional) data-icon - Nom de l'icône material symbol.
 * @attr {string} (optional) data-variation - `danger` pour une action destructrice (rouge).
 * @attr {string} (optional) data-description - Sous-texte affiché sous le libellé.
 * @attr {string} (optional) data-tooltip - Infobulle au survol (`title`), aussi lue par les lecteurs d'écran via `aria-describedby`.
 * @attr {string} (optional) data-command - Commande transmise dans l'événement `bnum-menu-select`.
 * @attr {boolean} (optional) aria-disabled - `true` : l'élément reste focusable mais n'est pas activable.
 *
 * @cssvar {inherit} --bnum-menu-item-color - Couleur du texte.
 * @cssvar {inherit} --bnum-menu-item-danger-color - Couleur de la variation `danger`.
 *
 * Accessibilité (RGAA) : `role="menuitem"`, focus géré par le `bnum-menu-button` parent (tabindex roulant).
 *
 * @extends AHTMLCustomInternalElement
 */
export default class HTMLBnumMenuItem extends AHTMLCustomInternalElement {
  constructor() {
    super();
  }

  /**
   * Construit l'icône et le texte de l'élément.
   *
   * @protected
   */
  _p_main() {
    super._p_main();

    this.setAttribute('role', 'menuitem');
    this.setAttribute('tabindex', '-1');

    const text = document.createElement('span');
    text.className = 'bnum-menu-item__text';
    text.append(...this.childNodes);

    const description = this.getAttribute('data-description');
    if (description) {
      const small = document.createElement('small');
      small.className = 'bnum-menu-item__description';
      small.textContent = description;
      text.append(small);
    }

    const tooltip = this.getAttribute('data-tooltip');
    if (tooltip) {
      // `title` seul n'est pas annoncé de façon fiable : le texte est aussi fourni en lecture d'écran
      const description_id = `${this.id || `bnum-menu-item-${Math.random().toString(36).slice(2)}`}-tooltip`;
      const sr_only = document.createElement('span');
      sr_only.id = description_id;
      sr_only.className = 'voice';
      sr_only.textContent = tooltip;
      text.append(sr_only);
      this.title = tooltip;
      this.setAttribute('aria-describedby', description_id);
    }

    this.replaceChildren();

    const icon_name = this.getAttribute('data-icon');
    if (icon_name) {
      const icon = BnumHtmlIcon.Create({ icon: icon_name });
      icon.setAttribute('aria-hidden', 'true');
      this.append(icon);
    }

    this.append(text);
  }

  /**
   * Nom de la balise.
   *
   * @type {string}
   * @readonly
   * @static
   */
  static get TAG() {
    return 'bnum-menu-item';
  }
}

HTMLBnumMenuItem.TryDefine(HTMLBnumMenuItem.TAG, HTMLBnumMenuItem);
